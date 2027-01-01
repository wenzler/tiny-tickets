<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Support\Input;
use TinyTickets\Transformers\AssetTransformer;
use TinyTickets\Controllers\CategoryController;
use TinyTickets\Controllers\NotificationSettingsController;
use TinyTickets\Controllers\TinyTicketsPortalController;

/** AppModel handler bindings for Tiny Tickets ITSM/CMDB/customer/reporting (#149). */
final class TinyTicketsItsmDispatcher
{
    private const KINDS = [
        'asset.list' => true, 'asset.create' => true, 'asset.show' => true, 'asset.update' => true,
        'asset.decommission' => true, 'asset.reactivate' => true,
        'change.overview' => true, 'change.calendar' => true, 'change.create' => true, 'change.show' => true,
        'change.update' => true, 'change.submit' => true, 'change.approve' => true, 'change.reject' => true,
        'change.start' => true, 'change.complete' => true, 'change.cancel' => true,
        'change_template.list' => true, 'change_template.create' => true, 'change_template.update' => true, 'change_template.deactivate' => true,
        'change_calendar_window.list' => true, 'change_calendar_window.create' => true, 'change_calendar_window.update' => true, 'change_calendar_window.delete' => true,
        'release.overview' => true, 'release.create' => true, 'release.show' => true, 'release.update' => true,
        'release.ready' => true, 'release.start' => true, 'release.outcome' => true, 'release.cancel' => true,
        'problem.overview' => true, 'problem.create' => true, 'problem.show' => true, 'problem.update' => true, 'problem.transition' => true,
        'feedback.list' => true,
        'pir.list' => true, 'pir.create' => true, 'pir.show' => true, 'pir.update' => true,
        'improvement_action.list' => true, 'improvement_action.create' => true, 'improvement_action.update' => true, 'improvement_action.delete' => true,
        'vulnerability.list' => true, 'vulnerability.import' => true,
        'customer_organisation.list' => true, 'customer_organisation.create' => true, 'customer_organisation.update' => true,
        'customer_contact.list' => true, 'customer_contact.create' => true, 'customer_contact.update' => true,
        'customer_site.list' => true, 'customer_site.create' => true, 'customer_site.update' => true,
        'contract.list' => true, 'contract.create' => true, 'contract.update' => true,
        'report.service_owner' => true, 'report.definitions' => true, 'report.kpis' => true, 'report.export' => true,
        'report_subscription.list' => true, 'report_subscription.create' => true, 'report_subscription.show' => true,
        'report_subscription.update' => true, 'report_subscription.delete' => true, 'report_subscription.run' => true,
        'report_subscription.runs' => true,
        'category.browse' => true, 'category.create' => true, 'category.update' => true, 'category.deactivate' => true,
        'notification_settings.show' => true, 'notification_settings.update' => true,
    ];

    private const ROUTES = [
        'feedback_view' => true, 'feedback_submit' => true,
        'portal_overview' => true, 'portal_categories' => true, 'portal_cis' => true, 'portal_catalogue' => true,
        'portal_catalogue_show' => true, 'portal_requests' => true, 'portal_create_request' => true,
        'portal_show_request' => true, 'portal_action_request' => true, 'portal_message_request' => true,
        'portal_incidents' => true, 'portal_show_incident' => true, 'portal_reply_incident' => true,
        'portal_feedback' => true, 'portal_approvals' => true, 'portal_decide_approval' => true,
        'portal_help' => true, 'portal_help_show' => true,
    ];

    public function __construct(private readonly App $app)
    {
    }

    public static function handles(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    public static function handlesRoute(string $id): bool
    {
        return isset(self::ROUTES[$id]);
    }

    public function dispatchMethod(string $kind, Request $request, array $params): Response
    {
        $app = $this->app;
        $id = (string) ($params['id'] ?? '');
        $data = static fn (mixed $value, int $status = 200): Response => Response::json(['data' => $value], $status);
        $ctx = static fn () => $app->auth->requireContext();

        return match ($kind) {
            // Configuration items / CMDB and DCIM.
            'asset.list' => (function () use ($app, $ctx): Response {
                $c = $ctx();
                $rows = array_map(fn (AssetDTO $asset): array => $this->assetTransformer()->toApi($asset, $c, $this->assetRefs($c)), $app->assetService->list($c));
                return Response::json(['total' => count($rows), 'rows' => $rows]);
            })(),
            'asset.show' => (function () use ($app, $ctx, $id): Response {
                $c = $ctx();
                $asset = $app->assetService->get($c, $id);
                $payload = $this->assetTransformer()->toApi($asset, $c, $this->assetRefs($c));
                $linked = $app->ticketService->list($c, [
                    'assetId' => $asset->id, 'limit' => 50, 'offset' => 0, 'sort' => 'updatedAt', 'order' => 'desc',
                ]);
                $payload['linkedIncidents'] = $linked['rows'];
                $payload['linkedTotal'] = $linked['total'];
                return Response::json(['data' => $payload]);
            })(),
            'asset.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $asset = $app->assetService->create($c, $request->json());
                return $data($this->assetTransformer()->toApi($asset, $c, $this->assetRefs($c)), 201);
            })(),
            'asset.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $asset = $app->assetService->update($c, $id, $request->json());
                return $data($this->assetTransformer()->toApi($asset, $c, $this->assetRefs($c)));
            })(),
            'asset.decommission' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $asset = $app->assetService->decommission($c, $id, $request->json());
                return $data($this->assetTransformer()->toApi($asset, $c, $this->assetRefs($c)));
            })(),
            'asset.reactivate' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                $asset = $app->assetService->reactivate($c, $id);
                return $data($this->assetTransformer()->toApi($asset, $c, $this->assetRefs($c)));
            })(),

            // Changes, templates and calendar windows.
            'change.overview' => $data($app->changeService->overview($ctx(), $request->query)),
            'change.calendar' => $data($app->changeService->calendar($ctx(), $request->queryString('from', '') ?? '', $request->queryString('to', '') ?? '')),
            'change.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $change = $app->changeService->create($c, $request->json());
                return $data($app->changeService->show($c, $change->id), 201);
            })(),
            'change.show' => $data($app->changeService->show($ctx(), $id)),
            'change.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->update($c, $id, $request->json());
                return $data($app->changeService->show($c, $change->id));
            })(),
            'change.submit' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->submit($c, $id);
                return $data($app->changeService->show($c, $change->id));
            })(),
            'change.approve' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->approve($c, $id, $request->json());
                return $data($app->changeService->show($c, $change->id));
            })(),
            'change.reject' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->reject($c, $id, $request->json());
                return $data($app->changeService->show($c, $change->id));
            })(),
            'change.start' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->start($c, $id);
                return $data($app->changeService->show($c, $change->id));
            })(),
            'change.complete' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->complete($c, $id, $request->json());
                return $data($app->changeService->show($c, $change->id));
            })(),
            'change.cancel' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $change = $app->changeService->cancel($c, $id, $request->json());
                return $data($app->changeService->show($c, $change->id));
            })(),

            'change_template.list' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $includeInactive = ($request->queryString('includeInactive', '') ?? '') === '1';
                return $data($app->changeTemplateService->listApi($c, $includeInactive));
            })(),
            'change_template.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $template = $app->changeTemplateService->create($c, $request->json());
                return $data($app->changeTemplateService->toApi($template), 201);
            })(),
            'change_template.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $template = $app->changeTemplateService->update($c, $id, $request->json());
                return $data($app->changeTemplateService->toApi($template));
            })(),
            'change_template.deactivate' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                $template = $app->changeTemplateService->deactivate($c, $id);
                return $data($app->changeTemplateService->toApi($template));
            })(),

            'change_calendar_window.list' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $activeOnly = ($request->queryString('activeOnly', '') ?? '') === '1';
                return $data($app->calendarWindowService->listApi($c, $activeOnly));
            })(),
            'change_calendar_window.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $window = $app->calendarWindowService->create($c, $request->json());
                return $data($app->calendarWindowService->toApi($window), 201);
            })(),
            'change_calendar_window.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $window = $app->calendarWindowService->update($c, $id, $request->json());
                return $data($app->calendarWindowService->toApi($window));
            })(),
            'change_calendar_window.delete' => (function () use ($app, $ctx, $id, $data): Response {
                $app->calendarWindowService->delete($ctx(), $id);
                return $data(['deleted' => true]);
            })(),

            // Releases.
            'release.overview' => $data($app->releaseService->overview($ctx(), $request->query)),
            'release.show' => $data($app->releaseService->show($ctx(), $id)),
            'release.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $release = $app->releaseService->create($c, $request->json());
                return $data($app->releaseService->show($c, $release->id), 201);
            })(),
            'release.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $release = $app->releaseService->update($c, $id, $request->json());
                return $data($app->releaseService->show($c, $release->id));
            })(),
            'release.ready' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                $release = $app->releaseService->markReady($c, $id);
                return $data($app->releaseService->show($c, $release->id));
            })(),
            'release.start' => (function () use ($app, $ctx, $id, $data): Response {
                $c = $ctx();
                $release = $app->releaseService->start($c, $id);
                return $data($app->releaseService->show($c, $release->id));
            })(),
            'release.outcome' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $release = $app->releaseService->recordOutcome($c, $id, $request->json());
                return $data($app->releaseService->show($c, $release->id));
            })(),
            'release.cancel' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $release = $app->releaseService->cancel($c, $id, $request->json());
                return $data($app->releaseService->show($c, $release->id));
            })(),

            // Problems.
            'problem.overview' => $data($app->problemService->overview($ctx(), $request->query)),
            'problem.show' => $data($app->problemService->show($ctx(), $id)),
            'problem.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $problem = $app->problemService->create($c, $request->json());
                return $data($app->problemService->show($c, $problem->id), 201);
            })(),
            'problem.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $problem = $app->problemService->update($c, $id, $request->json());
                return $data($app->problemService->show($c, $problem->id));
            })(),
            'problem.transition' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $problem = $app->problemService->transition($c, $id, $request->json());
                return $data($app->problemService->show($c, $problem->id));
            })(),

            // Feedback, PIRs and improvement actions.
            'feedback.list' => $data($app->feedbackService->staffOverview($ctx(), $request->query)),
            'pir.list' => $data($app->pirService->listApi($ctx())),
            'pir.show' => $data($app->pirService->showApi($ctx(), $id)),
            'pir.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $pir = $app->pirService->create($c, $request->json());
                return $data($app->pirService->showApi($c, $pir->id), 201);
            })(),
            'pir.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $pir = $app->pirService->update($c, $id, $request->json());
                return $data($app->pirService->showApi($c, $pir->id));
            })(),
            'improvement_action.list' => $data($app->improvementActionService->overview($ctx(), $request->query)),
            'improvement_action.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $action = $app->improvementActionService->create($c, $request->json());
                return $data($app->improvementActionService->toApi($action, [], $c), 201);
            })(),
            'improvement_action.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $action = $app->improvementActionService->update($c, $id, $request->json());
                return $data($app->improvementActionService->toApi($action, [], $c));
            })(),
            'improvement_action.delete' => (function () use ($app, $ctx, $id, $data): Response {
                $app->improvementActionService->delete($ctx(), $id);
                return $data(['deleted' => true]);
            })(),

            // Vulnerabilities.
            'vulnerability.list' => (function () use ($app, $ctx, $request): Response {
                $c = $ctx();
                $cves = $app->vulnerabilityService->forTenant($c);
                $findings = $app->vulnerabilityService->findingsForTenant($c->tenant->id);
                $severity = strtolower(trim($request->queryString('severity', '') ?? ''));
                if ($severity !== '') {
                    $findings = array_values(array_filter($findings, static fn (array $f): bool => $f['severity'] === $severity));
                }
                return Response::json(['data' => [
                    'summary' => $app->vulnerabilityService->summarize($findings),
                    'findings' => $findings,
                    'cves' => array_map(static fn ($v): array => $v->toArray(), $cves),
                ]]);
            })(),
            'vulnerability.import' => (function () use ($app, $ctx, $request): Response {
                $c = $ctx();
                if (!$c->isMasterAdmin() && !$c->can('app:tiny_tickets:vulnerabilities.manage')) {
                    throw HttpException::forbidden('You do not have permission to import vulnerability data.');
                }
                $body = $request->json();
                $provider = strtolower(trim(Input::str($body, 'provider', '') ?? ''));
                if ($provider !== '') {
                    $providers = ['nist_nvd' => new \TinyTickets\Security\NistNvdProvider()];
                    if (!isset($providers[$provider])) {
                        throw HttpException::validation(['provider' => 'Unknown vulnerability provider. Use nist_nvd or post generic vulnerability objects.']);
                    }
                    $payload = $body['payload'] ?? $body['data'] ?? [];
                    return Response::json(['data' => $app->vulnerabilityService->importWithProvider($c->tenant->id, $providers[$provider], $payload)]);
                }
                $items = $body['vulnerabilities'] ?? $body['items'] ?? $body;
                if (!is_array($items)) {
                    throw HttpException::validation(['vulnerabilities' => 'Provide generic vulnerability objects or a provider payload.']);
                }
                return Response::json(['data' => $app->vulnerabilityService->importVulnerabilities($c->tenant->id, $items)]);
            })(),

            // Customers, contacts, sites and contracts.
            'customer_organisation.list' => $data($app->customerService->organisationsApi($ctx())),
            'customer_organisation.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $org = $app->customerService->createOrganisation($c, $request->json());
                return $data($org->toArray() + ['access' => $app->customerService->organisationAccess($c, $org)], 201);
            })(),
            'customer_organisation.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $org = $app->customerService->updateOrganisation($c, $id, $request->json());
                return $data($org->toArray() + ['access' => $app->customerService->organisationAccess($c, $org)]);
            })(),
            'customer_contact.list' => $data($app->customerService->contactsApi($ctx())),
            'customer_contact.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $contact = $app->customerService->createContact($c, $request->json());
                return $data($contact->toArray() + ['access' => $app->customerService->contactAccess($c, $contact)], 201);
            })(),
            'customer_contact.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $contact = $app->customerService->updateContact($c, $id, $request->json());
                return $data($contact->toArray() + ['access' => $app->customerService->contactAccess($c, $contact)]);
            })(),
            'customer_site.list' => $data($app->customerService->sitesApi($ctx())),
            'customer_site.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $site = $app->customerService->createSite($c, $request->json());
                return $data($site->toArray() + ['access' => $app->customerService->siteAccess($c, $site)], 201);
            })(),
            'customer_site.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $site = $app->customerService->updateSite($c, $id, $request->json());
                return $data($site->toArray() + ['access' => $app->customerService->siteAccess($c, $site)]);
            })(),
            'contract.list' => $data($app->customerService->contractsApi($ctx())),
            'contract.create' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $contract = $app->customerService->createContract($c, $request->json());
                return $data($contract->toArray() + ['access' => $app->customerService->contractAccess($c, $contract)], 201);
            })(),
            'contract.update' => (function () use ($app, $ctx, $request, $id, $data): Response {
                $c = $ctx();
                $contract = $app->customerService->updateContract($c, $id, $request->json());
                return $data($contract->toArray() + ['access' => $app->customerService->contractAccess($c, $contract)]);
            })(),

            // Reports and report subscriptions.
            'report.service_owner' => (function () use ($app, $ctx, $request, $data): Response {
                $c = $ctx();
                $serviceId = $request->queryString('serviceId', '') ?? '';
                return $data($app->reportingService->serviceOwnerReport($c, $serviceId !== '' ? $serviceId : null));
            })(),
            'report.definitions' => $data($app->reportingService->definitionsFor($ctx())),
            'report.kpis' => (function () use ($app, $ctx, $request): Response {
                $c = $ctx();
                $params = is_array($request->query) ? $request->query : [];
                if (strtolower((string) ($params['format'] ?? '')) === 'csv') {
                    return $this->csvResponse($app->reportingService->kpiCsv($c, $params));
                }
                return Response::json(['data' => $app->reportingService->kpiReport($c, $params)]);
            })(),
            'report.export' => (function () use ($app, $ctx, $request): Response {
                $c = $ctx();
                $params = is_array($request->query) ? $request->query : [];
                $format = strtolower(trim((string) ($params['format'] ?? 'csv')));
                if (!in_array($format, ['csv', ''], true)) {
                    throw HttpException::validation(['format' => 'Only CSV export is supported.']);
                }
                return $this->csvResponse($app->reportingService->kpiCsv($c, $params));
            })(),
            'report_subscription.list' => (function () use ($app, $ctx, $data): Response {
                $rows = $app->reportSubscriptions->list($ctx());
                return $data(['items' => $rows, 'total' => count($rows)]);
            })(),
            'report_subscription.show' => $data($app->reportSubscriptions->show($ctx(), $id)),
            'report_subscription.create' => $data($app->reportSubscriptions->create($ctx(), $request->json()), 201),
            'report_subscription.update' => $data($app->reportSubscriptions->update($ctx(), $id, $request->json())),
            'report_subscription.delete' => $data($app->reportSubscriptions->delete($ctx(), $id)),
            'report_subscription.run' => $data($app->reportSubscriptions->enqueueNow($ctx(), $id), 202),
            'report_subscription.runs' => $data($app->reportSubscriptions->listRuns($ctx(), $request->query)),

            // Categories and app-level notification bindings.
            'category.browse' => (new CategoryController($app->categoryService, $app->auth))->index($request),
            'category.create' => (new CategoryController($app->categoryService, $app->auth))->create($request),
            'category.update' => (new CategoryController($app->categoryService, $app->auth))->update($request, $params),
            'category.deactivate' => (new CategoryController($app->categoryService, $app->auth))->deactivate($request, $params),
            'notification_settings.show' => (new NotificationSettingsController($app->notificationSettingsService, $app->auth))->show($request),
            'notification_settings.update' => (new NotificationSettingsController($app->notificationSettingsService, $app->auth))->update($request),

            default => throw new \RuntimeException('Unknown Tiny Tickets ITSM AppModel handler: ' . $kind),
        };
    }

    public function dispatchExplicit(string $id, Request $request, array $params): Response
    {
        $token = (string) ($params['token'] ?? '');
        if (str_starts_with($id, 'portal_')) {
            $portal = new TinyTicketsPortalController($this->app->providerOperationController);
            return match ($id) {
                'portal_overview' => $portal->overview($request),
                'portal_categories' => $portal->categories($request),
                'portal_cis' => $portal->ciReferences($request),
                'portal_catalogue' => $portal->catalogue($request),
                'portal_catalogue_show' => $portal->catalogueShow($request, $params),
                'portal_requests' => $portal->requests($request),
                'portal_create_request' => $portal->createRequest($request),
                'portal_show_request' => $portal->showRequest($request, $params),
                'portal_action_request' => $portal->actionRequest($request, $params),
                'portal_message_request' => $portal->messageRequest($request, $params),
                'portal_incidents' => $portal->incidents($request),
                'portal_show_incident' => $portal->showIncident($request, $params),
                'portal_reply_incident' => $portal->replyIncident($request, $params),
                'portal_feedback' => $portal->feedback($request),
                'portal_approvals' => $portal->approvals($request),
                'portal_decide_approval' => $portal->decideApproval($request, $params),
                'portal_help' => $portal->help($request),
                'portal_help_show' => $portal->helpShow($request, $params),
                default => throw new \RuntimeException('Unknown Tiny Tickets portal route: ' . $id),
            };
        }
        return match ($id) {
            'feedback_view' => Response::json(['data' => $this->app->feedbackService->publicView($token)]),
            'feedback_submit' => Response::json(['data' => $this->app->feedbackService->submit($token, $request->json())]),
            default => throw new \RuntimeException('Unknown Tiny Tickets ITSM public AppModel route: ' . $id),
        };
    }

    private function assetTransformer(): AssetTransformer
    {
        return new AssetTransformer($this->app->itsm, $this->app->dataListService, $this->app->authorization);
    }

    /** @return array{usersById:array<string,mixed>,groupsById:array<string,mixed>,linkStats:array<string,array{total:int,open:int}>} */
    private function assetRefs(\TinyTickets\Dto\AuthContextDTO $ctx): array
    {
        $usersById = [];
        foreach ($this->app->usersRepo->forTenant($ctx->tenant->id) as $user) {
            $usersById[$user->id] = $user;
        }
        $groupsById = [];
        foreach ($this->app->groupsRepo->forTenant($ctx->tenant->id) as $group) {
            $groupsById[$group->id] = $group;
        }
        return [
            'usersById' => $usersById,
            'groupsById' => $groupsById,
            'linkStats' => $this->app->assetService->stats($ctx),
        ];
    }

    /** @param array{filename:string,content:string,contentType:string} $csv */
    private function csvResponse(array $csv): Response
    {
        return new Response(200, [
            'Content-Type' => $csv['contentType'],
            'Content-Disposition' => 'attachment; filename="' . $csv['filename'] . '"',
            'Cache-Control' => 'no-store',
        ], $csv['content']);
    }
}
