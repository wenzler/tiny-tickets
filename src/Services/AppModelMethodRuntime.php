<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Contracts\ApprovalRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Model\PolicyObligation;
use TinyTickets\Model\RouteDefinition;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ResourceOwnership;
use TinyTickets\Transformers\GroupTransformer;

/**
 * Generic AppModel method dispatcher: route resolution, EvaluationContext/
 * policy/role-slot/obligation enforcement, query pushdown, input validation,
 * field redaction/facets, version/read-only/idempotency checks, generic CRUD/
 * query handlers, custom handlers, approval/audit/event/notification hooks and
 * versioned invalidation signals.
 */
final class AppModelMethodRuntime
{
    private const GENERIC = ['list', 'count', 'read', 'detail', 'get', 'create', 'update', 'delete', 'export', 'bulk'];

    /** @var callable|null */
    private readonly mixed $assignmentProvider;
    /** @var callable|null */
    private readonly mixed $roleSlotAssignmentsProvider;

    public function __construct(
        private readonly AppModelRegistry $models,
        private readonly AppModelRecordStore $records,
        private readonly AppModelQueryCompiler $queryCompiler,
        private readonly AppModelInputValidator $inputValidator,
        private readonly EvaluationContextService $contexts,
        private readonly PolicyEvaluationService $policy,
        private readonly CapabilityAssignmentService $assignments,
        private readonly AuthService $auth,
        private readonly FieldAccessService $fieldAccess,
        private readonly InvalidationSignalService $invalidations,
        private readonly AppModelIdempotencyService $idempotency,
        private readonly AppModelMethodHandlerRegistry $handlers,
        private readonly ?DomainEventPipeline $events = null,
        private readonly ?DomainAuditService $audit = null,
        private readonly ?ApprovalService $approvalService = null,
        private readonly ?ApprovalRepositoryInterface $approvalRepo = null,
        private readonly ?WorkflowParentService $workflowParents = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly bool $readOnly = false,
        ?callable $assignmentProvider = null,
        ?callable $roleSlotAssignmentsProvider = null,
        private readonly ?WorkspacePluginService $plugins = null,
        private readonly ?AccessCacheService $cache = null,
    ) {
        $this->assignmentProvider = $assignmentProvider;
        $this->roleSlotAssignmentsProvider = $roleSlotAssignmentsProvider;
    }

    public function dispatchMethod(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, Request $request, array $routeParams = []): Response
    {
        $ctx = $this->auth->requireContext();
        $this->assertAppEnabled($ctx, $model->appId);
        $objectId = isset($routeParams['id']) && is_scalar($routeParams['id']) ? trim((string) $routeParams['id']) : null;
        $operation = strtolower(trim($method->operation));
        $handler = $method->handler;
        $generic = null;
        $custom = null;
        if (is_callable($handler)) {
            $custom = $handler;
        } elseif (is_string($handler) && preg_match('/^generic:([a-z_]+)$/', trim($handler), $m) === 1) {
            $generic = strtolower($m[1]);
        } elseif (is_string($handler) && $this->handlers->has($handler)) {
            $custom = $this->handlers->get($handler);
        } elseif (in_array($operation, self::GENERIC, true)) {
            $generic = $operation;
        } else {
            throw new \RuntimeException('No handler registered for AppModel method ' . $object->id . '.' . $method->operation . ' (' . (is_string($handler) ? $handler : 'callable') . ').');
        }
        if ($generic !== null) {
            return match ($generic) {
                'list' => $this->handleList($model, $object, $method, $ctx, $request, false),
                'export' => $this->handleList($model, $object, $method, $ctx, $request, true),
                'count' => $this->handleCount($model, $object, $method, $ctx, $request),
                'read', 'detail', 'get' => $this->handleRead($model, $object, $method, $ctx, $request, $objectId),
                'create' => $this->handleCreate($model, $object, $method, $ctx, $request),
                'update' => $this->handleUpdate($model, $object, $method, $ctx, $request, $objectId),
                'delete' => $this->handleDelete($model, $object, $method, $ctx, $request, $objectId),
                'bulk' => $this->handleBulk($model, $object, $method, $ctx, $request),
                default => throw new \RuntimeException('Unsupported generic AppModel handler: ' . $generic),
            };
        }
        return $this->handleCustom($model, $object, $method, $ctx, $request, $routeParams, $objectId, $custom);
    }

    /** @param array<string,mixed> $entry explicit route entry from AppModelRouteCompiler */
    public function dispatchExplicit(array $entry, Request $request, array $routeParams = []): Response
    {
        /** @var RouteDefinition $definition */
        $definition = $entry['definition'];
        /** @var AppModelDefinition $model */
        $model = $entry['model'];
        $handler = $definition->handler;
        $callable = is_callable($handler) ? $handler : $this->handlers->get((string) $handler);
        if ($callable === null) {
            throw new \RuntimeException('No handler registered for explicit AppModel route ' . $definition->id . '.');
        }
        $ctx = null;
        if ($definition->classification !== 'public') {
            $ctx = $this->auth->requireContext();
            $this->assertAppEnabled($ctx, $model->appId);
        }
        if ($definition->classification === 'provider') {
            if (!$ctx->isAppToken()) {
                throw new HttpException(403, 'app_token_required', 'A delegated app token is required for this provider route.');
            }
            if (empty($definition->metadata['delegatedAnyProvider']) && $ctx->appProvider !== $model->appId) {
                throw new HttpException(403, 'app_token_audience', 'This delegated app token is not valid for this provider route.', [
                    'provider' => $ctx->appProvider,
                    'requiredProvider' => $model->appId,
                ]);
            }
            $actorless = (bool) ($definition->metadata['actorless'] ?? false);
            if (!$actorless && $ctx->isActorless()) {
                throw new HttpException(403, 'actorless_forbidden', 'This provider route requires a delegated actor context.');
            }
        }
        $result = $callable($routeParams, $request, $ctx, $definition, $model);
        if ($result instanceof Response) {
            return $result;
        }
        return Response::json(['data' => $result]);
    }

    private function handleList(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request, bool $export): Response
    {
        $query = $request->query;
        $scopeContext = array_merge($this->requestContext($request), $this->queryCompiler->scopeContext($object, $method, $query));
        $context = $this->resolveContext($model, $object, $method, $ctx, null, null, array_keys($query), $query, [], $scopeContext);
        $decision = $this->authorize($context, $method);
        $rows = $this->records->rows($ctx->tenant->id, $model, $object);
        $result = $this->queryCompiler->apply($object, $method, $context, $decision, $query, $rows, $export);
        $redacted = array_map(fn (array $row): array => $this->redactRow($row, $ctx, $method, $decision, $object), $result['items']);
        $meta = $this->responseMeta($context, $decision);
        $this->emitHooks($model, $object, $method, $ctx, $context, $decision, $export ? 'export' : 'list', null, null, []);
        if ($export) {
            return Response::json(['rows' => $redacted, 'total' => $result['total'], 'meta' => $meta]);
        }
        return Response::json([
            'rows' => $redacted,
            'total' => $result['total'],
            'limit' => $result['limit'],
            'offset' => $result['offset'],
            'sort' => $result['sort'],
            'order' => $result['order'],
            'filters' => $result['filters'],
            'scope' => $result['query']['scope'],
            'meta' => $meta,
        ]);
    }

    private function handleCount(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request): Response
    {
        $query = $request->query;
        $scopeContext = array_merge($this->requestContext($request), $this->queryCompiler->scopeContext($object, $method, $query));
        $context = $this->resolveContext($model, $object, $method, $ctx, null, null, array_keys($query), $query, [], $scopeContext);
        $decision = $this->authorize($context, $method);
        $rows = $this->records->rows($ctx->tenant->id, $model, $object);
        $result = $this->queryCompiler->apply($object, $method, $context, $decision, $query, $rows, false);
        $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'count', null, null, []);
        return Response::json(['total' => $result['total'], 'meta' => $this->responseMeta($context, $decision)]);
    }

    private function handleRead(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request, ?string $objectId): Response
    {
        $row = $this->requireRow($ctx, $model, $object, $objectId);
        $context = $this->resolveContext($model, $object, $method, $ctx, $row, $row, [], [], [], $this->requestContext($request));
        $decision = $this->authorize($context, $method);
        $data = $this->redactRow($row, $ctx, $method, $decision, $object);
        $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'read', (string) $row['id'], isset($row['version']) ? (int) $row['version'] : null, []);
        return Response::json(['data' => $data, 'meta' => $this->responseMeta($context, $decision)]);
    }

    private function handleCreate(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request): Response
    {
        $this->assertWritable();
        $raw = $request->json();
        $newId = Ids::new('rec');
        $draft = array_merge($this->defaultOwnership($object, $ctx), $raw, ['id' => $newId, 'tenantId' => $ctx->tenant->id, 'version' => 1]);
        $context = $this->resolveContext($model, $object, $method, $ctx, null, $draft, array_keys($raw), $raw, [], $this->requestContext($request));
        $decision = $this->authorize($context, $method);
        $approvalResponse = $this->approvalHook($model, $object, $method, $ctx, $context, $decision, null);
        if ($approvalResponse !== null) {
            return $approvalResponse;
        }
        return $this->withIdempotency($model, $object, $method, $request, $raw, function () use ($model, $object, $method, $ctx, $request, $raw, $newId, $context, $decision): Response {
            $data = $this->inputValidator->validate($object, $method, $ctx, $raw, true);
            $now = Dates::now();
            $record = array_merge($this->defaultOwnership($object, $ctx), $data, [
                'id' => $newId,
                'tenantId' => $ctx->tenant->id,
                'version' => 1,
                'createdAt' => $now,
                'updatedAt' => $now,
                'createdById' => $ctx->actorId(),
            ]);
            $saved = $this->records->save($ctx->tenant->id, $model, $object, $record);
            $this->invalidateMutation($model, $object, $method, $ctx, $context, (string) $newId, 1, array_keys($data));
            $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'create', (string) $newId, 1, array_keys($data));
            $this->notifyHooks($model, $object, $method, $ctx, (string) $newId);
            return Response::json(['data' => $this->redactRow($saved, $ctx, $method, $decision, $object), 'meta' => $this->responseMeta($context, $decision)], 201);
        });
    }

    private function handleUpdate(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request, ?string $objectId): Response
    {
        $this->assertWritable();
        $row = $this->requireRow($ctx, $model, $object, $objectId);
        $raw = $request->json();
        $existingApproval = $this->latestApproval($ctx->tenant->id, $object, (string) $row['id']);
        $workflow = $this->workflowForApproval($existingApproval);
        $context = $this->resolveContext($model, $object, $method, $ctx, $row, $row, array_keys($raw), $raw, [], $this->requestContext($request), $workflow);
        $decision = $this->authorize($context, $method);
        $approvalResponse = $this->approvalHook($model, $object, $method, $ctx, $context, $decision, $row);
        if ($approvalResponse !== null) {
            return $approvalResponse;
        }
        return $this->withIdempotency($model, $object, $method, $request, $raw, function () use ($model, $object, $method, $ctx, $row, $raw, $context, $decision): Response {
            $this->checkVersion($row, $raw);
            $data = $this->inputValidator->validate($object, $method, $ctx, $raw, false);
            $nextVersion = (int) ($row['version'] ?? 1) + 1;
            $merged = array_merge($row, $data, [
                'id' => (string) $row['id'],
                'tenantId' => $ctx->tenant->id,
                'version' => $nextVersion,
                'updatedAt' => Dates::now(),
                'updatedById' => $ctx->actorId(),
            ]);
            $saved = $this->records->save($ctx->tenant->id, $model, $object, $merged);
            $changed = array_keys($data);
            $this->invalidateMutation($model, $object, $method, $ctx, $context, (string) $row['id'], $nextVersion, $changed);
            $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'update', (string) $row['id'], $nextVersion, $changed);
            $this->notifyHooks($model, $object, $method, $ctx, (string) $row['id']);
            return Response::json(['data' => $this->redactRow($saved, $ctx, $method, $decision, $object), 'meta' => $this->responseMeta($context, $decision)]);
        });
    }

    private function handleDelete(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request, ?string $objectId): Response
    {
        $this->assertWritable();
        $row = $this->requireRow($ctx, $model, $object, $objectId);
        $raw = $request->json();
        $existingApproval = $this->latestApproval($ctx->tenant->id, $object, (string) $row['id']);
        $workflow = $this->workflowForApproval($existingApproval);
        $context = $this->resolveContext($model, $object, $method, $ctx, $row, $row, array_keys($raw), $raw, [], $this->requestContext($request), $workflow);
        $decision = $this->authorize($context, $method);
        $approvalResponse = $this->approvalHook($model, $object, $method, $ctx, $context, $decision, $row);
        if ($approvalResponse !== null) {
            return $approvalResponse;
        }
        return $this->withIdempotency($model, $object, $method, $request, $raw, function () use ($model, $object, $method, $ctx, $row, $raw, $context, $decision): Response {
            $this->checkVersion($row, $raw);
            $deleted = $this->records->delete($ctx->tenant->id, $model, $object, (string) $row['id']);
            if (!$deleted) {
                throw HttpException::notFound('Record not found.', 'appmodel_record_not_found');
            }
            $this->invalidateMutation($model, $object, $method, $ctx, $context, (string) $row['id'], (int) ($row['version'] ?? 1) + 1, []);
            $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'delete', (string) $row['id'], null, []);
            $this->notifyHooks($model, $object, $method, $ctx, (string) $row['id']);
            return Response::json(['data' => ['deleted' => true, 'id' => (string) $row['id']], 'meta' => $this->responseMeta($context, $decision)]);
        });
    }

    private function handleBulk(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request): Response
    {
        $this->assertWritable();
        $input = $request->json();
        $ids = is_array($input['ids'] ?? null) ? array_values(array_unique(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $input['ids']), static fn (string $v): bool => $v !== ''))) : [];
        $action = strtolower(trim((string) ($input['action'] ?? 'delete')));
        $errors = [];
        if ($ids === []) {
            $errors['ids'] = 'Provide at least one record id.';
        } elseif (count($ids) > 100) {
            $errors['ids'] = 'A maximum of 100 records per bulk request is supported.';
        }
        if (!in_array($action, ['update', 'delete'], true)) {
            $errors['action'] = 'Bulk action must be update or delete.';
        }
        if ($action === 'update' && (!is_array($input['data'] ?? null) || $input['data'] === [])) {
            $errors['data'] = 'Provide update data for bulk update.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $results = [];
        foreach ($ids as $id) {
            $row = $this->records->find($ctx->tenant->id, $model, $object, $id);
            if ($row === null) {
                $results[] = ['id' => $id, 'status' => 404, 'allowed' => false, 'reason' => 'not_found'];
                continue;
            }
            $payload = $action === 'update' ? (array) $input['data'] : [];
            $context = $this->resolveContext($model, $object, $method, $ctx, $row, $row, array_keys($payload), $payload, [], $this->requestContext($request));
            try {
                $decision = $this->authorize($context, $method);
            } catch (HttpException $e) {
                $results[] = ['id' => $id, 'status' => $e->status, 'allowed' => false, 'reason' => (string) ($e->details['reason'] ?? $e->errorCode)];
                continue;
            }
            if ($action === 'delete') {
                $this->records->delete($ctx->tenant->id, $model, $object, $id);
                $this->invalidateMutation($model, $object, $method, $ctx, $context, $id, (int) ($row['version'] ?? 1) + 1, []);
                $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'bulk_delete', $id, null, []);
                $results[] = ['id' => $id, 'status' => 200, 'allowed' => true, 'deleted' => true];
                continue;
            }
            $data = $this->inputValidator->validate($object, $method, $ctx, $payload, false);
            $nextVersion = (int) ($row['version'] ?? 1) + 1;
            $saved = $this->records->save($ctx->tenant->id, $model, $object, array_merge($row, $data, ['version' => $nextVersion, 'updatedAt' => Dates::now()]));
            $this->invalidateMutation($model, $object, $method, $ctx, $context, $id, $nextVersion, array_keys($data));
            $this->emitHooks($model, $object, $method, $ctx, $context, $decision, 'bulk_update', $id, $nextVersion, array_keys($data));
            $results[] = ['id' => $id, 'status' => 200, 'allowed' => true, 'data' => $this->redactRow($saved, $ctx, $method, $decision, $object)];
        }
        return Response::json(['data' => ['results' => $results], 'meta' => ['obligations' => []]]);
    }

    private function handleCustom(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, Request $request, array $routeParams, ?string $objectId, callable $handler): Response
    {
        $isMutation = $this->isMethodMutating($method);
        if ($isMutation) {
            $this->assertWritable();
        }
        $row = null;
        $externalTarget = ($method->metadata['target'] ?? null) === 'provider';
        if ($objectId !== null && $objectId !== '' && !$externalTarget) {
            $row = $this->requireRow($ctx, $model, $object, $objectId);
        }
        $input = in_array($method->httpMethod, ['GET', 'DELETE'], true) && $request->rawBody === '' ? [] : $request->json();
        $approval = $row !== null ? $this->latestApproval($ctx->tenant->id, $object, (string) $row['id']) : null;
        $workflow = $this->workflowForApproval($approval);
        $context = $this->resolveContext($model, $object, $method, $ctx, $row, $row ?? $input, array_keys($input), $input, [], $this->requestContext($request), $workflow);
        $decision = $this->authorize($context, $method);
        $approvalResponse = $this->approvalHook($model, $object, $method, $ctx, $context, $decision, $row);
        if ($approvalResponse !== null) {
            return $approvalResponse;
        }
        $execute = function () use ($handler, $routeParams, $request, $context, $decision): Response {
            $result = $handler($routeParams, $request, $context, $decision);
            if ($result instanceof Response) {
                return $result;
            }
            return Response::json(['data' => $result, 'meta' => $this->responseMeta($context, $decision)]);
        };
        $response = $isMutation
            ? $this->withIdempotency($model, $object, $method, $request, $input, $execute)
            : $execute();
        if ($isMutation && $response->status < 400) {
            $id = $objectId ?? (string) ($response->data['data']['id'] ?? '');
            $this->invalidateMutation($model, $object, $method, $ctx, $context, $id, isset($response->data['data']['version']) ? (int) $response->data['data']['version'] : null, array_keys($input));
            $this->emitHooks($model, $object, $method, $ctx, $context, $decision, $method->operation, $id, null, array_keys($input));
            $this->notifyHooks($model, $object, $method, $ctx, $id);
        } else {
            $this->emitHooks($model, $object, $method, $ctx, $context, $decision, $method->operation, $objectId, null, []);
        }
        return $response;
    }

    private function resolveContext(
        AppModelDefinition $model,
        ObjectDefinition $object,
        MethodDefinition $method,
        AuthContextDTO $ctx,
        ?array $row,
        ?array $target,
        array $fields,
        array $input,
        array $query,
        array $scopeContext,
        ?array $workflow = null,
        bool $persistAudit = true,
    ): EvaluationContext {
        $workspaceId = isset($scopeContext['workspaceId']) && is_scalar($scopeContext['workspaceId']) && trim((string) $scopeContext['workspaceId']) !== ''
            ? trim((string) $scopeContext['workspaceId'])
            : (is_array($row) && isset($row['workspaceId']) && is_scalar($row['workspaceId']) ? (string) $row['workspaceId'] : null);
        $workspaceType = isset($scopeContext['workspaceType']) && is_scalar($scopeContext['workspaceType']) && trim((string) $scopeContext['workspaceType']) !== ''
            ? trim((string) $scopeContext['workspaceType'])
            : (is_string($method->metadata['workspaceType'] ?? null) ? (string) $method->metadata['workspaceType'] : (is_string($model->metadata['workspaceType'] ?? null) ? (string) $model->metadata['workspaceType'] : null));
        $activeTeamId = isset($scopeContext['activeTeamId']) && is_scalar($scopeContext['activeTeamId']) && trim((string) $scopeContext['activeTeamId']) !== ''
            ? trim((string) $scopeContext['activeTeamId'])
            : null;
        $requestDto = new EvaluationContextRequestDTO(
            auth: $ctx,
            operation: $method->operation,
            capability: $method->capability,
            appId: $model->appId,
            workspaceId: $workspaceId,
            workspaceType: $workspaceType,
            activeTeamId: $activeTeamId,
            objectType: $object->id,
            objectId: is_array($target) && isset($target['id']) && is_scalar($target['id']) ? (string) $target['id'] : null,
            object: $target,
            workflow: $workflow ?? [],
            environment: [],
            input: $input,
            query: $query,
            fields: $fields,
            objectPath: [],
            context: $scopeContext,
            httpMethod: $method->httpMethod,
        );
        return $this->contexts->resolve($requestDto, $persistAudit);
    }

    /**
     * Shared decision path used by endpoint dispatch and effective-access projection.
     *
     * @param array<string,mixed> $scopeContext
     * @return array{context:EvaluationContext,decision:PolicyDecisionResult}
     */
    public function evaluateMethodDecision(
        AppModelDefinition $model,
        ObjectDefinition $object,
        MethodDefinition $method,
        AuthContextDTO $ctx,
        ?array $row = null,
        ?array $target = null,
        array $fields = [],
        array $input = [],
        array $query = [],
        array $scopeContext = [],
        ?array $workflow = null,
        bool $persistAudit = true,
    ): array {
        $context = $this->resolveContext($model, $object, $method, $ctx, $row, $target, $fields, $input, $query, $scopeContext, $workflow, $persistAudit);
        $decision = $this->decisionFor($context, $method);
        if (!$this->appEnabled($ctx, $model->appId)) {
            $decision = new PolicyDecisionResult(
                false,
                'plugin_disabled',
                $decision->obligations,
                $decision->dependencies,
                $decision->policyVersion,
                $decision->rolePackVersion,
                $decision->contextFingerprint,
                $decision->metadata,
                $decision->explanation,
            );
        } elseif ($this->readOnly && $this->isMethodMutating($method) && $decision->allowed) {
            $decision = new PolicyDecisionResult(
                false,
                'read_only',
                $decision->obligations,
                $decision->dependencies,
                $decision->policyVersion,
                $decision->rolePackVersion,
                $decision->contextFingerprint,
                $decision->metadata,
                $decision->explanation,
            );
        }
        return ['context' => $context, 'decision' => $decision];
    }

    private function decisionFor(EvaluationContext $context, MethodDefinition $method): PolicyDecisionResult
    {
        $assignments = $this->assignmentsFor($context);
        $options = [
            'conditions' => $this->isQueryOperation($method) ? [] : $method->conditions,
            'obligations' => $method->obligations,
        ];
        $decisionRight = $method->metadata['decision_right'] ?? $method->metadata['decisionRight'] ?? null;
        if (is_string($decisionRight) && trim($decisionRight) !== '') {
            $options['decision_right'] = trim($decisionRight);
            if (isset($method->metadata['slot_id']) && is_string($method->metadata['slot_id'])) {
                $options['slot_id'] = $method->metadata['slot_id'];
            }
            $options['role_slot_assignments'] = $this->roleSlotAssignmentsFor($context, $method);
        }
        $appId = is_string($context->app['app_id'] ?? null) ? $context->app['app_id'] : null;
        $objectType = $context->objectType();
        $model = $appId !== null ? $this->models->get($appId) : null;
        $object = $model !== null && $objectType !== null ? ($model->objects[$objectType] ?? null) : null;
        if ($this->cache !== null && $model !== null && $object !== null
            && $this->roleSlotAssignmentsProvider === null) {
            $assignmentRows = [];
            foreach ($assignments as $assignment) {
                $assignmentRows[] = is_object($assignment) && method_exists($assignment, 'toArray') ? $assignment->toArray() : (is_array($assignment) ? $assignment : []);
            }
            $key = hash('sha256', (string) json_encode($this->canonicalize([
                'appId' => $model->appId,
                'modelVersion' => $model->modelVersion,
                'objectType' => $object->id,
                'operation' => $method->operation,
                'capability' => $method->capability,
                'httpMethod' => $method->httpMethod,
                'path' => $method->path,
                'context' => $context->cacheFingerprint(),
                'assignments' => $assignmentRows,
                'options' => array_diff_key($options, ['role_slot_assignments' => true]),
            ]), JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
            $dependencies = $this->cache->decisionDependencies($model, $object, $method, $context, $assignments);
            $expiresAt = $this->decisionExpiresAt($assignments);
            $entry = $this->cache->remember(
                $context->tenantId,
                'method_decision',
                $key,
                array_values(array_unique($dependencies)),
                fn (): array => $this->policy->evaluate($context, $method->capability, $assignments, $options)->toArray(),
                $expiresAt,
            );
            $value = $entry['value'];
            return $value instanceof PolicyDecisionResult ? $value : PolicyDecisionResult::fromArray(is_array($value) ? $value : []);
        }
        return $this->policy->evaluate($context, $method->capability, $assignments, $options);
    }

    /** @param array<int,mixed> $assignments */
    private function decisionExpiresAt(array $assignments): ?int
    {
        if ($this->cache === null) {
            return null;
        }
        $earliest = null;
        foreach ($assignments as $assignment) {
            $validUntil = null;
            if (is_object($assignment) && isset($assignment->validUntil) && is_string($assignment->validUntil)) {
                $validUntil = $assignment->validUntil;
            } elseif (is_array($assignment) && isset($assignment['validUntil']) && is_string($assignment['validUntil'])) {
                $validUntil = $assignment['validUntil'];
            }
            if ($validUntil === null || trim($validUntil) === '') {
                continue;
            }
            $timestamp = strtotime($validUntil);
            if ($timestamp !== false && $timestamp > 0 && ($earliest === null || $timestamp < $earliest)) {
                $earliest = $timestamp;
            }
        }
        $defaultCap = $this->cache->now() + $this->cache->defaultTtlSeconds();
        if ($earliest === null) {
            return null;
        }
        return min($earliest, $defaultCap);
    }

    private function authorize(EvaluationContext $context, MethodDefinition $method): PolicyDecisionResult
    {
        $decision = $this->decisionFor($context, $method);
        if (!$decision->allowed) {
            throw new HttpException(403, 'forbidden', 'You do not have permission to perform this action.', [
                'reason' => $decision->reason,
                'stage' => $decision->explanation['stage'] ?? null,
            ]);
        }
        return $decision;
    }

    /** @return array<int,\TinyTickets\Dto\CapabilityAssignmentDTO|array<string,mixed>> */
    public function assignmentsForContext(EvaluationContext $context): array
    {
        return $this->assignmentsFor($context);
    }

    public function isMethodMutating(MethodDefinition $method): bool
    {
        if (array_key_exists('mutating', $method->metadata)) {
            return (bool) $method->metadata['mutating'];
        }
        $handler = is_string($method->handler) ? strtolower(trim($method->handler)) : '';
        if (str_starts_with($handler, 'generic:')) {
            return !in_array(substr($handler, 8), ['list', 'count', 'read', 'detail', 'get', 'export'], true);
        }
        return !in_array(strtolower(trim($method->operation)), ['list', 'count', 'read', 'detail', 'get', 'export'], true);
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function appEnabled(AuthContextDTO $ctx, string $appId): bool
    {
        if ($this->plugins === null) {
            return true;
        }
        $catalog = $this->plugins->catalog();
        if (!isset($catalog[$appId])) {
            return true;
        }
        return $this->plugins->isEnabled($ctx->tenant->id, $appId);
    }

    private function assertAppEnabled(AuthContextDTO $ctx, string $appId): void
    {
        if (!$this->appEnabled($ctx, $appId)) {
            throw new HttpException(403, 'plugin_disabled', 'This app is disabled for the current tenant.', ['appId' => $appId]);
        }
    }

    /** @return array<string,mixed> */
    private function requestContext(Request $request): array
    {
        $out = [];
        foreach (['scopeType', 'scopeId', 'workspaceId', 'workspaceType', 'activeTeamId'] as $key) {
            if (isset($request->query[$key]) && is_scalar($request->query[$key]) && trim((string) $request->query[$key]) !== '') {
                $out[$key] = trim((string) $request->query[$key]);
            }
        }
        foreach (['x-active-team-id' => 'activeTeamId', 'x-workspace-id' => 'workspaceId', 'x-workspace-type' => 'workspaceType'] as $header => $key) {
            if (!isset($out[$key])) {
                $value = $request->header($header);
                if (is_string($value) && trim($value) !== '') {
                    $out[$key] = trim($value);
                }
            }
        }
        return $out;
    }

    /**
     * Shared field read/write/redaction contract for runtime responses and projection.
     *
     * @return array<string,mixed>
     */
    public function methodFieldContract(ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, PolicyDecisionResult $decision): array
    {
        $redact = [];
        if (is_array($method->output['redact'] ?? null)) {
            foreach ($method->output['redact'] as $field) {
                if (is_string($field) && $field !== '') {
                    $redact[] = $field;
                }
            }
        }
        $deniedWrite = [];
        foreach ($decision->obligations as $obligation) {
            if (!$obligation instanceof PolicyObligation) {
                continue;
            }
            if ($obligation->type === 'redact_fields') {
                foreach ($obligation->fields as $field) {
                    $redact[] = $field;
                }
            } elseif ($obligation->type === 'deny_write_fields') {
                foreach ($obligation->fields as $field) {
                    $deniedWrite[] = $field;
                }
            }
        }
        foreach ($this->fieldAccess->facets() as $facetId => $definition) {
            $fields = is_array($definition['fields'] ?? null) ? $definition['fields'] : [];
            if (!$this->fieldAccess->canRead($ctx, (string) $facetId)) {
                foreach ($fields as $field) {
                    if (is_string($field)) {
                        $redact[] = $field;
                    }
                }
            }
            if (!$this->fieldAccess->canWrite($ctx, (string) $facetId)) {
                foreach ($fields as $field) {
                    if (is_string($field)) {
                        $deniedWrite[] = $field;
                    }
                }
            }
        }
        $redact = array_values(array_unique(array_filter($redact, static fn (string $f): bool => isset($object->fields[$f]))));
        $deniedWrite = array_values(array_unique(array_filter($deniedWrite, static fn (string $f): bool => isset($object->fields[$f]))));
        $projected = is_array($method->output['fields'] ?? null)
            ? array_values(array_unique(array_filter(array_map('strval', $method->output['fields']), static fn (string $f): bool => isset($object->fields[$f]))))
            : [];
        $writableAllowed = [];
        if ($this->isMethodMutating($method) && !$this->readOnly) {
            $declaredInput = is_array($method->input['fields'] ?? null)
                ? array_values(array_filter(array_map('strval', $method->input['fields']), static fn (string $f): bool => $f !== ''))
                : [];
            if ($declaredInput !== []) {
                foreach ($declaredInput as $field) {
                    if (isset($object->fields[$field])) {
                        $writableAllowed[] = $field;
                    }
                }
            } else {
                foreach (array_keys($object->fields) as $field) {
                    if (!in_array($field, ['id', 'tenantId', 'version', 'createdAt', 'updatedAt'], true)) {
                        $writableAllowed[] = $field;
                    }
                }
            }
        }
        $fields = [];
        $readableFields = [];
        $writableFields = [];
        foreach ($object->fields as $name => $fieldDef) {
            $redacted = in_array($name, $redact, true);
            $isProjected = $projected === [] || in_array($name, $projected, true);
            $readable = !$redacted && $isProjected;
            $writable = in_array($name, $writableAllowed, true) && !in_array($name, $deniedWrite, true);
            $fields[$name] = [
                'name' => $name,
                'type' => $fieldDef->type,
                'source' => $fieldDef->source,
                'readable' => $readable,
                'writable' => $writable,
                'redacted' => $redacted,
                'projected' => $isProjected,
                'deniedWrite' => in_array($name, $deniedWrite, true),
            ];
            if ($readable) {
                $readableFields[] = $name;
            }
            if ($writable) {
                $writableFields[] = $name;
            }
        }
        sort($redact, SORT_STRING);
        sort($deniedWrite, SORT_STRING);
        return [
            'fields' => $fields,
            'readableFields' => $readableFields,
            'writableFields' => $writableFields,
            'redactedFields' => $redact,
            'deniedWriteFields' => $deniedWrite,
            'projectedFields' => $projected,
            'approvalRequired' => !empty($method->approval['required']),
            'readOnly' => $this->readOnly,
        ];
    }

    private function isQueryOperation(MethodDefinition $method): bool
    {
        $operation = strtolower(trim($method->operation));
        $handler = is_string($method->handler) ? strtolower(trim($method->handler)) : '';
        return in_array($operation, ['list', 'count', 'export'], true) || in_array($handler, ['generic:list', 'generic:count', 'generic:export'], true);
    }

    /** @return array<int,\TinyTickets\Dto\CapabilityAssignmentDTO|array<string,mixed>> */
    private function assignmentsFor(EvaluationContext $context): array
    {
        if ($this->assignmentProvider !== null) {
            $result = ($this->assignmentProvider)($context);
            if (is_array($result)) {
                return $result;
            }
        }
        return $this->assignments->assignmentsForPrincipal($context->actorId(), $context->tenantId);
    }

    /** @return array<int,\TinyTickets\Dto\RoleSlotAssignmentDTO|array<string,mixed>> */
    private function roleSlotAssignmentsFor(EvaluationContext $context, MethodDefinition $method): array
    {
        if ($this->roleSlotAssignmentsProvider !== null) {
            $result = ($this->roleSlotAssignmentsProvider)($context, $method);
            if (is_array($result)) {
                return $result;
            }
        }
        $raw = $method->metadata['role_slot_assignments'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only. Records cannot be changed.');
        }
    }

    /** @return array<string,mixed> */
    private function requireRow(AuthContextDTO $ctx, AppModelDefinition $model, ObjectDefinition $object, ?string $objectId): array
    {
        if ($objectId === null || trim($objectId) === '') {
            throw HttpException::validation(['id' => 'A record id is required.']);
        }
        $row = $this->records->find($ctx->tenant->id, $model, $object, trim($objectId));
        if ($row === null) {
            throw HttpException::notFound('Record not found.', 'appmodel_record_not_found');
        }
        return $row;
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $input */
    private function checkVersion(array $row, array $input): void
    {
        $expected = $input['version'] ?? $input['expectedVersion'] ?? null;
        if ($expected === null || $expected === '' || !isset($row['version'])) {
            return;
        }
        if (is_numeric($expected) && (int) $expected !== (int) $row['version']) {
            throw new HttpException(409, 'version_conflict', 'This record was changed by someone else. Reload it and try again.', [
                'currentVersion' => (int) $row['version'],
            ]);
        }
    }

    /** @return array<string,mixed> */
    private function defaultOwnership(ObjectDefinition $object, AuthContextDTO $ctx): array
    {
        $out = [];
        if (isset($object->fields['ownerId']) && $ctx->actorId() !== null) {
            $out['ownerId'] = $ctx->actorId();
        }
        return $out;
    }

    /** @param array<string,mixed> $row */
    private function redactRow(array $row, AuthContextDTO $ctx, MethodDefinition $method, PolicyDecisionResult $decision, ObjectDefinition $object): array
    {
        $redact = [];
        if (is_array($method->output['redact'] ?? null)) {
            foreach ($method->output['redact'] as $field) {
                if (is_string($field) && $field !== '') {
                    $redact[] = $field;
                }
            }
        }
        foreach ($decision->obligations as $obligation) {
            if ($obligation instanceof PolicyObligation && $obligation->type === 'redact_fields') {
                foreach ($obligation->fields as $field) {
                    $redact[] = $field;
                }
            }
        }
        foreach ($this->fieldAccess->facets() as $facetId => $definition) {
            if ($this->fieldAccess->canRead($ctx, (string) $facetId)) {
                continue;
            }
            foreach (is_array($definition['fields'] ?? null) ? $definition['fields'] : [] as $field) {
                if (is_string($field)) {
                    $redact[] = $field;
                }
            }
        }
        $redact = array_values(array_unique($redact));
        $redactedFields = [];
        foreach ($redact as $field) {
            if (array_key_exists($field, $row)) {
                unset($row[$field]);
                $redactedFields[] = $field;
            }
        }
        $outputFields = is_array($method->output['fields'] ?? null) ? array_values(array_filter(array_map('strval', $method->output['fields']))) : [];
        if ($outputFields !== []) {
            $projected = [];
            foreach ($outputFields as $field) {
                if (array_key_exists($field, $row)) {
                    $projected[$field] = $row[$field];
                }
            }
            $row = $projected;
        }
        if ($redactedFields !== []) {
            sort($redactedFields, SORT_STRING);
            $row['redactedFields'] = $redactedFields;
        }
        return $row;
    }

    /** @return array<string,mixed> */
    private function responseMeta(EvaluationContext $context, PolicyDecisionResult $decision): array
    {
        return [
            'obligations' => array_values(array_unique(array_map(static fn (PolicyObligation $o): string => $o->type, $decision->obligations))),
            'contextFingerprint' => $context->fingerprint(),
        ];
    }

    /** @param array<string,mixed> $input */
    private function withIdempotency(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, Request $request, array $input, callable $execute): Response
    {
        $key = trim((string) ($request->header('idempotency-key') ?? $request->header('x-idempotency-key') ?? ''));
        if ($key === '') {
            return $execute();
        }
        $tenantId = $this->auth->requireContext()->tenant->id;
        $scope = $model->appId . ':' . $object->id . ':' . $method->operation;
        $hashPayload = ['method' => $method->httpMethod, 'path' => $method->path, 'query' => $request->query, 'body' => $this->canonicalize($input)];
        $hash = hash('sha256', (string) json_encode($hashPayload, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
        $hit = $this->idempotency->lookup($tenantId, $scope, $key, $hash);
        if ($hit !== null) {
            return Response::json($hit['body'], $hit['status'])->withHeader('X-Idempotent-Replay', 'true');
        }
        $response = $execute();
        if ($response->status >= 200 && $response->status < 300) {
            $this->idempotency->remember($tenantId, $scope, $key, $hash, ['status' => $response->status, 'body' => $response->data]);
        }
        return $response;
    }

    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $v): mixed => $this->canonicalize($v), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = $this->canonicalize($item);
        }
        return $out;
    }

    /** @param array<string,mixed> $input */
    private function emitHooks(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, EvaluationContext $context, PolicyDecisionResult $decision, string $action, ?string $objectId, ?int $version, array $changedFields): void
    {
        $hasAuditObligation = false;
        foreach ($decision->obligations as $obligation) {
            if ($obligation instanceof PolicyObligation && $obligation->type === 'audit') {
                $hasAuditObligation = true;
                break;
            }
        }
        if ($this->audit !== null && ($method->audit !== null || $hasAuditObligation)) {
            $this->audit->record($ctx->tenant->id, [
                'type' => 'appmodel_audit',
                'event' => $method->audit ?? 'appmodel.audit',
                'appId' => $model->appId,
                'objectType' => $object->id,
                'objectId' => $objectId,
                'operation' => $method->operation,
                'action' => $action,
                'capability' => $method->capability,
                'actorId' => $ctx->actorId(),
                'version' => $version,
                'changedFields' => $changedFields,
                'obligations' => array_map(static fn (PolicyObligation $o): string => $o->type, $decision->obligations),
                'contextFingerprint' => $context->fingerprint(),
            ], $method->audit !== null ? 'appmodel:' . $object->id . ':' . $action . ':' . (string) $objectId . ':' . (string) $version : null);
        }
        if ($this->events !== null && $method->domainEvent !== null) {
            $this->events->publish($ctx, $model->appId, $method->domainEvent, [
                'objectType' => $object->id,
                'objectId' => $objectId,
                'operation' => $method->operation,
                'action' => $action,
                'version' => $version,
                'changedFields' => $changedFields,
            ], null, null, ['contextFingerprint' => $context->fingerprint()]);
        }
    }

    private function notifyHooks(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, string $objectId): void
    {
        if ($this->userNotifications === null || $this->users === null) {
            return;
        }
        $definitions = is_array($method->metadata['notifications'] ?? null) ? $method->metadata['notifications'] : [];
        foreach ($definitions as $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $type = trim((string) ($definition['type'] ?? ''));
            if ($type === '') {
                continue;
            }
            $userIds = [];
            foreach (is_array($definition['userIds'] ?? null) ? $definition['userIds'] : [] as $id) {
                if (is_scalar($id) && trim((string) $id) !== '') {
                    $userIds[] = trim((string) $id);
                }
            }
            if (isset($definition['role']) && is_string($definition['role']) && trim($definition['role']) !== '') {
                $role = trim($definition['role']);
                foreach ($this->users->forTenant($ctx->tenant->id) as $candidate) {
                    if ($candidate->active && $candidate->hasRole($role)) {
                        $userIds[] = $candidate->id;
                    }
                }
            }
            $this->userNotifications->notifyMany($ctx->tenant->id, array_values(array_unique($userIds)), [
                'type' => $type,
                'appId' => $model->appId,
                'entityType' => $object->id,
                'entityId' => $objectId,
                'reference' => $objectId,
                'actorId' => $ctx->actorId(),
                'actorName' => $ctx->actorName(),
                'params' => is_array($definition['params'] ?? null) ? $definition['params'] : [],
                'actionHref' => is_string($definition['actionHref'] ?? null) ? $definition['actionHref'] : '',
                'dedupeKey' => is_string($definition['dedupeKey'] ?? null) ? $definition['dedupeKey'] : null,
            ]);
        }
    }

    private function invalidateMutation(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, EvaluationContext $context, string $objectId, ?int $version, array $changedFields): void
    {
        $keys = [
            'object:' . $object->id . ':' . $objectId,
            'object_state:' . $object->id . ':' . $objectId,
            'ownership:' . $object->id . ':' . $objectId,
            'acl:' . $object->id . ':' . $objectId,
            'query:' . $object->id,
            'method:' . $object->id . ':' . $method->operation,
            'principal:' . $ctx->actorId(),
            'context:' . $object->id . ':' . $context->fingerprint(),
        ];
        if ($ctx->user !== null) {
            foreach ($ctx->user->groupIds as $groupId) {
                $keys[] = 'team:' . $groupId;
            }
        }
        foreach ($method->dependencies as $dependency) {
            $keys[] = $dependency->type . ':' . $dependency->key;
        }
        $this->invalidations->bump($ctx->tenant->id, $keys, 'appmodel.' . $method->operation, [
            'appId' => $model->appId,
            'objectType' => $object->id,
            'objectId' => $objectId,
            'version' => $version,
            'changedFields' => $changedFields,
        ]);
    }

    /** @return ApprovalDTO|null */
    private function latestApproval(string $tenantId, ObjectDefinition $object, string $objectId): ?ApprovalDTO
    {
        if ($this->approvalRepo === null) {
            return null;
        }
        $parentType = 'appmodel:' . $object->id;
        $rows = $this->approvalRepo->forParent($tenantId, $parentType, $objectId);
        if ($rows === []) {
            return null;
        }
        usort($rows, static fn (ApprovalDTO $a, ApprovalDTO $b): int => strcmp((string) $b->updatedAt, (string) $a->updatedAt));
        foreach ($rows as $row) {
            if ($row->status === 'approved') {
                return $row;
            }
        }
        foreach ($rows as $row) {
            if ($row->status === 'pending') {
                return $row;
            }
        }
        return $rows[0];
    }

    /** @return array<string,mixed> */
    private function workflowForApproval(?ApprovalDTO $approval): array
    {
        if ($approval === null) {
            return [];
        }
        return [
            'approval_id' => $approval->id,
            'state' => $approval->status,
            'requester_id' => $approval->requestedById,
            'four_eyes_required' => $approval->preventSelfApproval,
            'self_approval' => $approval->requestedById === ($this->auth->currentContext()?->actorId() ?? ''),
        ];
    }

    /** @param array<string,mixed> $row */
    private function approvalHook(AppModelDefinition $model, ObjectDefinition $object, MethodDefinition $method, AuthContextDTO $ctx, EvaluationContext $context, PolicyDecisionResult $decision, ?array $row): ?Response
    {
        $approval = $method->approval;
        if ($approval === [] || empty($approval['required'])) {
            return null;
        }
        if ($row === null) {
            throw HttpException::conflict('Approval-gated AppModel operations require an existing object record.', 'approval_parent_required');
        }
        if ($this->approvalRepo === null || $this->approvalService === null || $this->workflowParents === null) {
            throw new \RuntimeException('Approval hook dependencies are unavailable for AppModel method ' . $method->operation . '.');
        }
        $parentType = 'appmodel:' . $object->id;
        $parentId = (string) $row['id'];
        if (!$this->workflowParents->hasTypeResolver($parentType)) {
            $store = $this->records;
            $this->workflowParents->registerTypeResolver($parentType, static function (AuthContextDTO $c, string $id) use ($store, $model, $object): array {
                $record = $store->find($c->tenant->id, $model, $object, $id);
                if ($record === null) {
                    throw HttpException::notFound('Parent record not found.', 'appmodel_record_not_found');
                }
                return [
                    'reference' => (string) ($record['id'] ?? $id),
                    'title' => (string) ($record['name'] ?? $record['title'] ?? $record['id'] ?? $id),
                    'createdById' => isset($record['createdById']) && is_string($record['createdById']) ? $record['createdById'] : null,
                ];
            });
        }
        $existing = $this->latestApproval($ctx->tenant->id, $object, $parentId);
        if ($existing !== null && $existing->status === 'approved') {
            return null;
        }
        if ($existing !== null && $existing->status === 'pending') {
            return Response::json([
                'data' => ['approvalRequired' => true, 'approvalId' => $existing->id, 'status' => 'pending', 'approval' => $existing->toArray()],
                'meta' => $this->responseMeta($context, $decision) + ['approvalRequired' => true],
            ], 202);
        }
        $stepsInput = is_array($approval['steps'] ?? null) ? $approval['steps'] : [];
        if ($stepsInput === [] && isset($approval['approverId']) && is_string($approval['approverId'])) {
            $stepsInput = [['approverType' => (string) ($approval['approverType'] ?? 'user'), 'approverId' => $approval['approverId'], 'name' => (string) ($approval['stepName'] ?? 'Approval')]];
        }
        if ($stepsInput === []) {
            throw new \RuntimeException('Approval hook for ' . $method->operation . ' requires steps or approverId metadata.');
        }
        $created = $this->approvalService->create($ctx, [
            'parentType' => $parentType,
            'parentId' => $parentId,
            'chainName' => (string) ($approval['chainName'] ?? ('AppModel ' . $method->operation . ' approval')),
            'title' => (string) ($approval['title'] ?? ($object->label . ' ' . $method->operation . ' approval')),
            'mode' => (string) ($approval['mode'] ?? 'single'),
            'steps' => $stepsInput,
        ], true);
        $approvalView = is_array($created['approval'] ?? null) ? $created['approval'] : [];
        return Response::json([
            'data' => ['approvalRequired' => true, 'approvalId' => $approvalView['id'] ?? null, 'status' => $approvalView['status'] ?? 'pending', 'approval' => $approvalView],
            'meta' => $this->responseMeta($context, $decision) + ['approvalRequired' => true],
        ], 202);
    }
}
