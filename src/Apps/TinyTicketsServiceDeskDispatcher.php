<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\SlaPolicyService;
use TinyTickets\Support\Input;
use TinyTickets\Transformers\RoutingRuleTransformer;

/** AppModel handler bindings for the Tiny Tickets service-desk port (#148). */
final class TinyTicketsServiceDeskDispatcher
{
    public function __construct(private readonly App $app)
    {
    }

    public function dispatchMethod(string $kind, Request $request, array $params): Response
    {
        $app = $this->app;
        $id = (string) ($params['id'] ?? '');
        $data = static fn (mixed $value, int $status = 200): Response => Response::json(['data' => $value], $status);
        $ctx = static fn () => $app->auth->requireContext();

        return match ($kind) {
            // Incidents and major-incident command.
            'ticket.browse' => Response::json($app->ticketService->list($ctx(), $request->query)),
            'ticket.dashboard' => $data($app->ticketService->dashboard($ctx())),
            'ticket.read' => $data($app->ticketService->show($ctx(), $id)),
            'ticket.create' => $data($app->ticketService->create($ctx(), $request->json()), 201),
            'ticket.update' => $data($app->ticketService->update($ctx(), $id, $request->json())),
            'ticket.comment' => $data($app->ticketService->addComment($ctx(), $id, $request->json()), 201),
            'major.panel' => $data($app->majorIncidentService->panel($ctx(), $id)),
            'major.declare' => $data($app->majorIncidentService->declare($ctx(), $id, $request->json())),
            'major.undeclare' => $data($app->majorIncidentService->undeclare($ctx(), $id)),
            'major.update' => $data($app->majorIncidentService->updateCommand($ctx(), $id, $request->json())),
            'major.add_update' => $data($app->majorIncidentService->addUpdate($ctx(), $id, $request->json()), 201),
            'major.link_child' => $data($app->majorIncidentService->linkChild($ctx(), $id, $request->json()), 201),
            'major.unlink_child' => $data($app->majorIncidentService->unlinkChild($ctx(), $id, (string) ($params['childId'] ?? ''))),

            // Shared tasks and approval chains.
            'task.list' => $data($app->taskService->list($ctx(), $request->query)),
            'task.show' => $data($app->taskService->show($ctx(), $id)),
            'task.create' => $data($app->taskService->create($ctx(), $request->json()), 201),
            'task.update' => $data($app->taskService->update($ctx(), $id, $request->json())),
            'task.complete' => $data($app->taskService->complete($ctx(), $id)),
            'task.delete' => $data($app->taskService->delete($ctx(), $id)),
            'approval.list' => $data($app->approvalService->list($ctx(), $request->query)),
            'approval.show' => $data($app->approvalService->show($ctx(), $id)),
            'approval.create' => $data($app->approvalService->create($ctx(), $request->json()), 201),
            'approval.decide' => $data($app->approvalService->decide($ctx(), $id, $request->json())),
            'approval.cancel' => $data($app->approvalService->cancel($ctx(), $id, $request->json())),

            // Service catalogue and requests.
            'catalog.list' => $data((function () use ($app, $request, $ctx): array {
                $c = $ctx();
                $manage = $request->queryString('manage', '') === '1';
                $context = [
                    'requesterLocation' => $request->queryString('location', '') ?? '',
                    'customerOrganisationId' => $request->queryString('organisationId', '') ?? '',
                    'contractId' => $request->queryString('contractId', '') ?? '',
                    'assetIds' => $request->queryString('ciId', '') !== '' ? [$request->queryString('ciId', '')] : [],
                ];
                if ($manage) {
                    if ($app->serviceCatalogService->canManage($c)) {
                        return ['items' => $app->serviceCatalogService->listAll($c), 'permissions' => ['canManage' => true, 'canManageOwn' => $app->serviceCatalogService->canManageOwn($c)], 'access' => ['read' => true, 'manage' => true, 'manage_own' => $app->serviceCatalogService->canManageOwn($c)]];
                    }
                    if ($app->serviceCatalogService->canManageOwn($c)) {
                        return ['items' => $app->serviceCatalogService->listOwned($c), 'permissions' => ['canManage' => false, 'canManageOwn' => true], 'access' => ['read' => true, 'manage' => false, 'manage_own' => true]];
                    }
                }
                return [
                    'items' => $app->serviceCatalogService->listForRequester($c, $manage ? $context : $context),
                    'permissions' => ['canManage' => $app->serviceCatalogService->canManage($c)],
                ];
            })()),
            'catalog.show' => (function () use ($app, $ctx, $id): Response {
                $c = $ctx();
                $item = $app->serviceCatalogService->find($c->tenant->id, $id);
                if ($item === null) {
                    return Response::json(['error' => ['code' => 'service_catalog_item_not_found', 'message' => 'Catalogue item not found.', 'details' => []]], 404);
                }
                return Response::json(['data' => $item->toArray()]);
            })(),
            'catalog.create' => $data($app->serviceCatalogService->create($ctx(), $request->json())->toArray(), 201),
            'catalog.update' => $data($app->serviceCatalogService->update($ctx(), $id, $request->json())->toArray()),
            'catalog.deactivate' => $data($app->serviceCatalogService->deactivate($ctx(), $id)->toArray()),
            'service_request.list' => $data($app->serviceRequestService->overview($ctx(), $request->query)),
            'service_request.show' => $data($app->serviceRequestService->show($ctx(), $id)),
            'service_request.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $created = $app->serviceRequestService->create($c, $request->json());
                return $data($app->serviceRequestService->show($c, $created->id), 201);
            })(),
            'service_request.action' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $updated = $app->serviceRequestService->action($c, $id, $request->json());
                return $data($app->serviceRequestService->show($c, $updated->id));
            })(),

            // Support queues and routing rules.
            'support_queue.list' => $data($app->supportQueueService->list($ctx())),
            'support_queue.update' => $data($app->supportQueueService->update($ctx(), $id, $request->json())),
            'routing_rule.list' => (function () use ($app, $ctx, $request): Response {
                unset($request);
                $c = $ctx();
                $allowed = $app->authorization->can($c, 'data_admin_resource', 'manage', \TinyTickets\Services\CorePolicies::dataAdminResourceObject($c->tenant->id, [
                    'id' => 'routing_rules', 'managePermissions' => ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'],
                ]));
                if (!$allowed) {
                    throw HttpException::forbidden('You do not have permission to manage routing rules.');
                }
                $groups = [];
                foreach ($app->groupsRepo->forTenant($c->tenant->id) as $group) {
                    $groups[$group->id] = $group;
                }
                $transformer = new RoutingRuleTransformer($app->itsm);
                $rows = array_map(static fn ($rule): array => $transformer->toApi($rule, $groups), $app->routingRuleService->list($c));
                return Response::json(['total' => count($rows), 'rows' => $rows]);
            })(),
            'routing_rule.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $this->requireRoutingManager($ctx());
                $groups = [];
                foreach ($app->groupsRepo->forTenant($c->tenant->id) as $group) { $groups[$group->id] = $group; }
                $rule = $app->routingRuleService->create($c, $request->json());
                return $data((new RoutingRuleTransformer($app->itsm))->toApi($rule, $groups), 201);
            })(),
            'routing_rule.test' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $this->requireRoutingManager($ctx());
                return $data($app->routingRuleService->test($c, $request->json()));
            })(),
            'routing_rule.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $this->requireRoutingManager($ctx());
                $groups = [];
                foreach ($app->groupsRepo->forTenant($c->tenant->id) as $group) { $groups[$group->id] = $group; }
                $rule = $app->routingRuleService->update($c, $id, $request->json());
                return $data((new RoutingRuleTransformer($app->itsm))->toApi($rule, $groups));
            })(),
            'routing_rule.delete' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $this->requireRoutingManager($ctx());
                $app->routingRuleService->delete($c, $id);
                return $data(['deleted' => true, 'id' => $id]);
            })(),

            // SLA levels, calendars, policy and alerts.
            'sla_level.list' => $data(['levels' => $app->slaLevelService->listFor($ctx())]),
            'sla_level.update' => $data($app->slaLevelService->update($ctx(), $id, $request->json())->toArray()),
            'sla_calendar.list' => $data(['items' => $app->slaCalendarService->listApi($ctx(), ($request->queryString('activeOnly', '') ?? '') === '1')]),
            'sla_calendar.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $calendar = $app->slaCalendarService->create($c, $request->json());
                return $data($app->slaCalendarService->toApi($calendar, $c->tenant->id), 201);
            })(),
            'sla_calendar.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $calendar = $app->slaCalendarService->update($c, $id, $request->json());
                return $data($app->slaCalendarService->toApi($calendar, $c->tenant->id));
            })(),
            'sla_calendar.delete' => (function () use ($app, $ctx, $id, $data): Response {
                $app->slaCalendarService->delete($ctx(), $id);
                return $data(['deleted' => true]);
            })(),
            'sla_policy.read' => $data($app->slaPolicyService->api($ctx())),
            'sla_policy.update' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $app->slaPolicyService->update($c, $request->json());
                return $data($app->slaPolicyService->api($c));
            })(),
            'sla_alert.list' => $data($app->slaAlertService->listApi($ctx(), $request->query)),

            // Service profiles and operations dashboard.
            'service_profile.list' => $data($app->serviceProfileService->listServices($ctx())),
            'service_profile.read' => $data($app->serviceProfileService->profile($ctx(), $id)),
            'operations.dashboard' => $data($app->serviceProfileService->operationsDashboard($ctx())),

            // Knowledge articles, feedback, versions and suggestions.
            'knowledge.list' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $params = [];
                foreach (['search', 'status', 'category', 'audience', 'tag', 'assetId', 'reviewStatus', 'mine'] as $key) {
                    $value = $request->queryString($key, '');
                    if ($value !== null && $value !== '') { $params[$key] = $value; }
                }
                return $data($app->knowledgeService->overview($c, $params));
            })(),
            'knowledge.show' => $data($app->knowledgeService->show($ctx(), $id)),
            'knowledge.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $article = $app->knowledgeService->create($c, $request->json());
                return $data($app->knowledgeService->show($c, $article->id), 201);
            })(),
            'knowledge.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $article = $app->knowledgeService->update($c, $id, $request->json());
                return $data($app->knowledgeService->show($c, $article->id));
            })(),
            'knowledge.action' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $article = $app->knowledgeService->action($c, $id, $request->json());
                return $data($app->knowledgeService->show($c, $article->id));
            })(),
            'knowledge.versions' => $data($app->knowledgeService->versions($ctx(), $id)),
            'knowledge.restore_version' => (function () use ($app, $ctx, $id, $params, $data): Response {
                $c = $ctx();
                $article = $app->knowledgeService->restoreVersion($c, $id, (int) ($params['version'] ?? 0));
                return $data($app->knowledgeService->show($c, $article->id));
            })(),
            'knowledge.feedback_get' => $data($app->knowledgeService->feedbackSummaryForArticle($ctx(), $id)),
            'knowledge.feedback_post' => $data($app->knowledgeService->submitFeedback($ctx(), $id, $request->json()), 201),
            'knowledge.suggestions' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $params = [];
                foreach (['query', 'title', 'description', 'category', 'subcategory', 'ticketId', 'limit'] as $key) {
                    $value = $request->queryString($key, '');
                    if ($value !== null && $value !== '') { $params[$key] = $value; }
                }
                $assetIds = $request->queryString('assetIds', '');
                if ($assetIds !== null && $assetIds !== '') { $params['assetIds'] = array_values(array_filter(array_map('trim', explode(',', $assetIds)))); }
                $tags = $request->queryString('tags', '');
                if ($tags !== null && $tags !== '') { $params['tags'] = array_values(array_filter(array_map('trim', explode(',', $tags)))); }
                return $data($app->knowledgeService->suggestions($c, $params));
            })(),

            // Saved cross-entity views.
            'view.list' => $data($app->viewService->overview($ctx())),
            'view.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $view = $app->viewService->create($c, $request->json());
                return $data($app->viewService->viewApi($c, $view), 201);
            })(),
            'view.show' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                foreach ($app->viewService->accessible($c) as $view) {
                    if ($view->id === $id) { return $data($app->viewService->viewApi($c, $view)); }
                }
                return $data(null, 404);
            })(),
            'view.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $view = $app->viewService->update($c, $id, $request->json());
                return $data($app->viewService->viewApi($c, $view));
            })(),
            'view.delete' => (function () use ($app, $ctx, $id, $data): Response {
                $app->viewService->delete($ctx(), $id);
                return $data(['deleted' => true]);
            })(),
            'view.results' => $data($app->viewService->run($ctx(), $id)),
            'view.set_default' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $default = Input::bool($request->json()['default'] ?? true, true);
                $app->viewService->setDefault($c, $id, $default);
                return $data($app->viewService->overview($c));
            })(),

            // Shared attachments (multipart upload and protected download).
            'attachment.list' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                return $data($app->attachmentService->list($c, $request->queryString('entityType', '') ?? '', $request->queryString('entityId', '') ?? ''));
            })(),
            'attachment.upload' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $file = $request->file('file');
                if ($file === null) {
                    throw HttpException::validation(['file' => 'Choose a file to upload.']);
                }
                $attachment = $app->attachmentService->upload($c, $request->formValue('entityType'), $request->formValue('entityId'), $file, $request->formValue('description'));
                return $data([
                    'id' => $attachment->id, 'entityType' => $attachment->entityType, 'entityId' => $attachment->entityId,
                    'filename' => $attachment->filename, 'mime' => $attachment->mime, 'extension' => $attachment->extension,
                    'sizeBytes' => $attachment->sizeBytes, 'description' => $attachment->description,
                    'uploadedById' => $attachment->uploadedById, 'uploadedByName' => $attachment->uploadedByName, 'uploadedAt' => $attachment->uploadedAt,
                    'scanStatus' => $attachment->scanStatus, 'scanError' => $attachment->scanError, 'canDelete' => true,
                    'access' => ['read' => true, 'delete' => true],
                ], 201);
            })(),
            'attachment.download' => (function () use ($app, $ctx, $id): Response {
                $payload = $app->attachmentService->download($ctx(), $id);
                $filename = $payload['filename'];
                $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'attachment';
                $ascii = str_replace(['\\', '"'], ['_', "'"], $ascii);
                return new Response(200, [
                    'Content-Type' => $payload['contentType'],
                    'Content-Length' => (string) $payload['sizeBytes'],
                    'Content-Disposition' => sprintf("attachment; filename=\"%s\"; filename*=UTF-8''%s", $ascii, rawurlencode($filename)),
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Frame-Options' => 'DENY',
                    'Referrer-Policy' => 'no-referrer',
                    'Content-Security-Policy' => "default-src 'none'; sandbox",
                    'Cross-Origin-Resource-Policy' => 'same-origin',
                ], $payload['bytes']);
            })(),
            'attachment.delete' => (function () use ($app, $ctx, $id, $data): Response {
                $app->attachmentService->delete($ctx(), $id);
                return $data(['deleted' => true]);
            })(),
            'attachment.audit' => $data($app->attachmentAudit->list($ctx(), $request->query)),
            default => throw new \RuntimeException('Unknown Tiny Tickets service-desk AppModel handler: ' . $kind),
        };
    }

    public function dispatchExplicit(string $id, Request $request, array $params): Response
    {
        $token = (string) ($params['token'] ?? '');
        return match ($id) {
            'knowledge_feedback_view' => Response::json(['data' => $this->app->knowledgeService->publicFeedbackView($token)]),
            'knowledge_feedback_submit' => Response::json(['data' => $this->app->knowledgeService->submitPublicFeedback($token, $request->json())], 201),
            default => throw new \RuntimeException('Unknown Tiny Tickets public AppModel route: ' . $id),
        };
    }

    private function requireRoutingManager(\TinyTickets\Dto\AuthContextDTO $ctx): \TinyTickets\Dto\AuthContextDTO
    {
        $allowed = $this->app->authorization->can($ctx, 'data_admin_resource', 'manage', \TinyTickets\Services\CorePolicies::dataAdminResourceObject($ctx->tenant->id, [
            'id' => 'routing_rules', 'managePermissions' => ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'],
        ]));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage routing rules.');
        }
        return $ctx;
    }
}
