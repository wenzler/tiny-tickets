<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use Throwable;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Model\EvaluationContext;

/**
 * Resolves a validated EvaluationContext from standard + app providers.
 * Providers are called once per resolution, may not override actor/tenant/
 * scope authority, and all returned typed attributes/relations are validated;
 * failures fail closed and audit snapshots persist identifiers/fingerprint only.
 */
final class EvaluationContextService
{
    private const APP_SECTIONS = ['attributes', 'relations', 'object', 'workflow', 'environment', 'metadata'];
    private const CORE_SECTIONS = ['actor', 'teams', 'app', 'object', 'operation', 'workflow', 'environment', 'scope', 'attributes', 'relations', 'metadata'];
    private const PROTECTED_OBJECT_KEYS = ['tenant_id', 'tenantId', 'type', 'id', 'owner_id', 'owner_team_id', 'shared_team_ids', 'scope', 'state', 'version'];
    private const PROTECTED_WORKFLOW_KEYS = ['approval_id', 'step_id', 'state', 'role_slot_id', 'requester_id', 'approver_id', 'four_eyes_required', 'self_approval', 'delegated_from', 'delegated_to'];
    private const PROTECTED_ENVIRONMENT_KEYS = ['read_only', 'now', 'timezone', 'app_enabled', 'app_id', 'workspace_id', 'workspace_type'];

    public function __construct(
        private readonly ContextProviderRegistry $providers,
        private readonly AttributeRegistry $attributes,
        private readonly ?DomainAuditService $audit = null,
        private readonly ?AppModelRegistry $models = null,
    ) {
    }

    public function resolve(EvaluationContextRequestDTO $request, bool $persistAudit = true): EvaluationContext
    {
        $auth = $request->auth;
        $tenantId = $auth->tenant->id;
        if (trim($tenantId) === '') {
            throw new RuntimeException('EvaluationContext requires an active tenant.');
        }
        $scope = [];
        foreach ([
            'scopeType' => ['scopeType', 'scope_type'],
            'scopeId' => ['scopeId', 'scope_id'],
        ] as $target => $aliases) {
            foreach ($aliases as $key) {
                if (isset($request->context[$key]) && is_scalar($request->context[$key]) && trim((string) $request->context[$key]) !== '') {
                    $scope[$target === 'scopeType' ? 'type' : 'id'] = trim((string) $request->context[$key]);
                    break;
                }
            }
        }
        $base = [
            'tenantId' => $tenantId,
            'actor' => [],
            'teams' => [],
            'app' => [],
            'object' => [],
            'operation' => [
                'name' => $request->operationName(),
                'capability' => is_string($request->capability) && trim($request->capability) !== '' ? trim($request->capability) : null,
                'http_method' => is_string($request->httpMethod) && trim($request->httpMethod) !== '' ? strtoupper(trim($request->httpMethod)) : null,
                'fields' => array_values(array_unique(array_map('strval', $request->fields))),
                'query' => $request->query,
                'input' => $request->input,
            ],
            'workflow' => [],
            'environment' => [],
            'scope' => $scope,
            'attributes' => [],
            'relations' => [],
            'metadata' => [],
        ];
        $providerIds = [];
        foreach ($this->providers->all() as $id => $provider) {
            try {
                $contribution = $provider->provide($request, $auth, $base);
            } catch (Throwable $e) {
                throw new RuntimeException('EvaluationContext provider ' . $id . ' failed: ' . $e->getMessage(), 0, $e);
            }
            if (!is_array($contribution)) {
                throw new RuntimeException('EvaluationContext provider ' . $id . ' must return an array.');
            }
            $providerIds[] = $id;
            $appId = strtolower(trim($provider->appId()));
            $allowedSections = $appId === 'core' ? self::CORE_SECTIONS : self::APP_SECTIONS;
            foreach ($contribution as $section => $value) {
                if (!is_string($section) || !in_array($section, $allowedSections, true)) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' attempted to supply protected section ' . (string) $section . '.');
                }
                if (in_array($section, ['tenantId', 'tenant_id'], true)) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' attempted to override tenant.');
                }
                if ($appId !== 'core' && in_array($section, ['object', 'workflow', 'environment'], true) && !is_array($value)) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid ' . $section . ' context.');
                }
            }
            if (isset($contribution['attributes'])) {
                if (!is_array($contribution['attributes'])) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid attributes.');
                }
                $declared = array_fill_keys($provider->attributes(), true);
                foreach ($contribution['attributes'] as $attributeId => $value) {
                    if (!is_string($attributeId) || !isset($declared[$attributeId])) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' returned undeclared attribute ' . (string) $attributeId . '.');
                    }
                    if (!$this->attributes->has($attributeId)) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' returned unregistered attribute ' . $attributeId . '.');
                    }
                    if ($appId !== 'core' && !str_starts_with($attributeId, 'app:' . $appId . ':')) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot supply non-app attribute ' . $attributeId . '.');
                    }
                    if ($appId === 'core' && str_starts_with($attributeId, 'app:')) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot supply app attribute ' . $attributeId . '.');
                    }
                    if (!$this->attributes->validateValue($attributeId, $value)) {
                        throw new RuntimeException('EvaluationContext attribute ' . $attributeId . ' has invalid typed value from provider ' . $id . '.');
                    }
                    if (array_key_exists($attributeId, $base['attributes'])) {
                        throw new RuntimeException('EvaluationContext attribute ' . $attributeId . ' was supplied by multiple providers.');
                    }
                    $base['attributes'][$attributeId] = $value;
                }
            }
            if (isset($contribution['relations'])) {
                if (!is_array($contribution['relations'])) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid relations.');
                }
                $declared = array_fill_keys($provider->relations(), true);
                foreach ($contribution['relations'] as $relationId => $value) {
                    if (!is_string($relationId) || !isset($declared[$relationId])) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' returned undeclared relation ' . (string) $relationId . '.');
                    }
                    if ($appId !== 'core' && !str_starts_with($relationId, 'app:' . $appId . ':')) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot supply non-app relation ' . $relationId . '.');
                    }
                    if ($appId === 'core' && !str_starts_with($relationId, 'core.rel.')) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot supply non-core relation ' . $relationId . '.');
                    }
                    $list = [];
                    foreach (is_array($value) ? $value : [$value] as $item) {
                        if (is_scalar($item) && trim((string) $item) !== '') {
                            $list[] = trim((string) $item);
                        }
                    }
                    $list = array_values(array_unique($list));
                    if (array_key_exists($relationId, $base['relations'])) {
                        throw new RuntimeException('EvaluationContext relation ' . $relationId . ' was supplied by multiple providers.');
                    }
                    $base['relations'][$relationId] = $list;
                }
            }
            if (isset($contribution['metadata'])) {
                if (!is_array($contribution['metadata'])) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid metadata.');
                }
                $base['metadata'][$id] = $contribution['metadata'];
            }
            foreach (['actor', 'teams', 'app', 'object', 'operation', 'workflow', 'environment', 'scope'] as $section) {
                if (!array_key_exists($section, $contribution)) {
                    continue;
                }
                if (!is_array($contribution[$section])) {
                    throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid ' . $section . ' section.');
                }
                if ($appId !== 'core' && $section === 'object') {
                    foreach ($contribution['object'] as $key => $unused) {
                        if (is_string($key) && in_array($key, self::PROTECTED_OBJECT_KEYS, true)) {
                            throw new RuntimeException('EvaluationContext provider ' . $id . ' attempted to override protected object key ' . $key . '.');
                        }
                    }
                }
                if ($appId !== 'core' && $section === 'workflow') {
                    foreach ($contribution['workflow'] as $key => $unused) {
                        if (is_string($key) && in_array($key, self::PROTECTED_WORKFLOW_KEYS, true)) {
                            throw new RuntimeException('EvaluationContext provider ' . $id . ' attempted to override protected workflow key ' . $key . '.');
                        }
                    }
                }
                if ($appId !== 'core' && $section === 'environment') {
                    foreach ($contribution['environment'] as $key => $unused) {
                        if (is_string($key) && in_array($key, self::PROTECTED_ENVIRONMENT_KEYS, true)) {
                            throw new RuntimeException('EvaluationContext provider ' . $id . ' attempted to override protected environment key ' . $key . '.');
                        }
                    }
                }
                if ($section === 'scope') {
                    foreach ($contribution['scope'] as $key => $value) {
                        if (!is_string($key)) {
                            throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid scope key.');
                        }
                        if (in_array($key, ['type', 'id'], true)) {
                            if ($appId !== 'core') {
                                throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot override scope authority.');
                            }
                            if (is_scalar($value) && trim((string) $value) !== '') {
                                $base['scope'][$key] = trim((string) $value);
                            }
                            continue;
                        }
                        if (array_is_list($value)) {
                            $base['scope'][$key] = array_values(array_unique(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $value))));
                        } elseif ($appId === 'core') {
                            $base['scope'][$key] = $value;
                        } else {
                            throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot supply scope authority.');
                        }
                    }
                    continue;
                }
                foreach ($contribution[$section] as $key => $value) {
                    if (!is_string($key) || $key === '') {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' returned invalid key in ' . $section . '.');
                    }
                    if ($section === 'actor' && $appId !== 'core') {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' cannot supply actor context.');
                    }
                    if (in_array($section, ['actor', 'teams', 'app', 'object', 'operation', 'workflow', 'environment'], true)
                        && array_key_exists($key, $base[$section])
                        && $base[$section][$key] !== null && $base[$section][$key] !== [] && $base[$section][$key] !== $value) {
                        throw new RuntimeException('EvaluationContext provider ' . $id . ' attempted to override ' . $section . '.' . $key . ' that was already set.');
                    }
                    $base[$section][$key] = $value;
                }
            }
        }
        if (!isset($base['actor']['id']) || !isset($base['actor']['kind'])) {
            throw new RuntimeException('EvaluationContext requires a standard actor/principal provider.');
        }
        // Apply declared stored attributes for the current AppModel target so
        // conditions/hooks see typed field values without per-app providers.
        if (is_array($request->object) && $request->objectType !== null) {
            foreach ($this->attributes->definitions() as $attributeId => $definition) {
                if ($definition->source !== 'stored' || str_starts_with($attributeId, 'core.attr.') || isset($base['attributes'][$attributeId])) {
                    continue;
                }
                if ($definition->object === null || $definition->object !== $request->objectType) {
                    continue;
                }
                $field = isset($definition->metadata['field']) && is_string($definition->metadata['field']) && trim($definition->metadata['field']) !== ''
                    ? trim($definition->metadata['field'])
                    : (str_contains($attributeId, '.') ? substr($attributeId, strrpos($attributeId, '.') + 1) : $attributeId);
                if ($field === '' || !array_key_exists($field, $request->object)) {
                    continue;
                }
                $value = $request->object[$field];
                if ($value === null || !$this->attributes->validateValue($attributeId, $value)) {
                    continue;
                }
                $base['attributes'][$attributeId] = $value;
            }
        }
        $actor = $base['actor'];
        $actor['id'] = trim((string) $actor['id']);
        $actor['kind'] = strtolower(trim((string) $actor['kind']));
        if ($actor['id'] === '' || !in_array($actor['kind'], EvaluationContext::ACTOR_KINDS, true)) {
            throw new RuntimeException('EvaluationContext actor context is invalid.');
        }
        $context = new EvaluationContext(
            tenantId: $tenantId,
            actor: $actor,
            teams: $base['teams'],
            app: $base['app'],
            object: $base['object'],
            operation: $base['operation'],
            workflow: $base['workflow'],
            environment: $base['environment'],
            scope: $base['scope'],
            attributes: $base['attributes'],
            relations: $base['relations'],
            providerIds: array_values(array_unique($providerIds)),
            metadata: $base['metadata'],
        );
        if ($persistAudit && $this->audit !== null) {
            $snapshot = $context->auditSnapshot();
            $this->audit->record($tenantId, [
                'type' => 'evaluation_context',
                'event' => 'evaluation_context.resolved',
                'appId' => $context->app['app_id'] ?? null,
                'operation' => $context->operationName(),
                'capability' => $context->capability(),
                'fingerprint' => $snapshot['fingerprint'],
                'snapshot' => $snapshot,
            ]);
        }
        return $context;
    }
}
