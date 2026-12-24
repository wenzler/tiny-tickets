<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\ReportingController;
use TinyTickets\Controllers\ReportSubscriptionController;
use TinyTickets\Controllers\ServiceProfileController;
use TinyTickets\Controllers\SlaCalendarController;
use TinyTickets\Controllers\SlaLevelController;
use TinyTickets\Controllers\SlaPolicyController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\AssetPolicies;
use TinyTickets\Services\SlaPolicyService;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** Service level management matrix, business calendars, policy and reporting. */
final class SlaModule implements ModuleInterface, DataAdminContributorInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'slm';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $levels = new SlaLevelController($app->slaLevelService, $app->auth);
        $calendars = new SlaCalendarController($app->slaCalendarService, $app->auth);
        $policy = new SlaPolicyController($app->slaPolicyService, $app->slaAlertService, $app->auth);
        $reports = new ReportingController($app->reportingService, $app->auth);
        $reportSubs = new ReportSubscriptionController($app->reportSubscriptions, $app->auth);
        $profiles = new ServiceProfileController($app->serviceProfileService, $app->auth);
        $router->get('/api/sla-levels', fn (Request $r, array $p = []) => $levels->index($r));
        $router->patch('/api/sla-levels/{id}', fn (Request $r, array $p) => $levels->update($r, $p));
        $router->get('/api/sla-calendars', fn (Request $r, array $p = []) => $calendars->index($r));
        $router->post('/api/sla-calendars', fn (Request $r, array $p = []) => $calendars->create($r));
        $router->patch('/api/sla-calendars/{id}', fn (Request $r, array $p) => $calendars->update($r, $p));
        $router->delete('/api/sla-calendars/{id}', fn (Request $r, array $p) => $calendars->delete($r, $p));
        $router->get('/api/sla-policy', fn (Request $r, array $p = []) => $policy->show($r));
        $router->patch('/api/sla-policy', fn (Request $r, array $p = []) => $policy->update($r));
        $router->get('/api/sla-alerts', fn (Request $r, array $p = []) => $policy->alerts($r));
        $router->get('/api/reports/service-owner', fn (Request $r, array $p = []) => $reports->serviceOwner($r));
        $router->get('/api/reports/definitions', fn (Request $r, array $p = []) => $reports->definitions($r));
        $router->get('/api/reports/kpis', fn (Request $r, array $p = []) => $reports->kpis($r));
        $router->get('/api/reports/kpis/export', fn (Request $r, array $p = []) => $reports->export($r));
        $router->get('/api/reports/subscriptions', fn (Request $r, array $p = []) => $reportSubs->index($r));
        $router->post('/api/reports/subscriptions', fn (Request $r, array $p = []) => $reportSubs->create($r));
        $router->get('/api/reports/subscriptions/{id}', fn (Request $r, array $p) => $reportSubs->show($r, $p));
        $router->patch('/api/reports/subscriptions/{id}', fn (Request $r, array $p) => $reportSubs->update($r, $p));
        $router->delete('/api/reports/subscriptions/{id}', fn (Request $r, array $p) => $reportSubs->delete($r, $p));
        $router->post('/api/reports/subscriptions/{id}/run', fn (Request $r, array $p) => $reportSubs->run($r, $p));
        $router->get('/api/reports/runs', fn (Request $r, array $p = []) => $reportSubs->runs($r));
        $router->get('/api/services', fn (Request $r, array $p = []) => $profiles->index($r));
        $router->get('/api/services/{id}/profile', fn (Request $r, array $p) => $profiles->show($r, $p));
        $router->get('/api/operations/dashboard', fn (Request $r, array $p = []) => $profiles->operations($r));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:reports.view', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:tickets.viewAll'])) {
            return $meta;
        }
        $tenantId = $ctx->tenant->id;
        $canManage = $ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
        $meta['slaSupportGroups'] = [];
        $meta['slaAssets'] = [];
        $meta['slaContracts'] = [];
        if ($canManage) {
        $groups = [];
        foreach ($app->groupsRepo->forTenant($tenantId) as $group) {
            $groups[] = ['id' => $group->id, 'label' => $group->name . ($group->active ? '' : ' (inactive)'), 'name' => $group->name, 'active' => $group->active];
        }
        usort($groups, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['slaSupportGroups'] = $groups;

        $assets = [];
        foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
            $object = AssetPolicies::assetObject($asset);
            if (!$app->authorization->isVisible($ctx, 'asset', $object, 'admin_reference')) {
                continue;
            }
            $assets[] = [
                'id' => $asset->id,
                'label' => $asset->ciNumber . ' - ' . $asset->name,
                'name' => $asset->name,
                'active' => !$asset->isDecommissioned(),
                'access' => $app->authorization->accessMap($ctx, 'asset', $object, AssetPolicies::ACCESS_OPERATIONS),
            ];
        }
        usort($assets, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['slaAssets'] = $assets;

        $contracts = [];
        foreach ($app->contractsRepo->forTenant($tenantId) as $contract) {
            $contracts[] = ['id' => $contract->id, 'label' => $contract->reference . ' - ' . $contract->name, 'name' => $contract->name];
        }
        usort($contracts, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['slaContracts'] = $contracts;
        }
        if ($ctx->can('app:tiny_tickets:reports.view')) {
            $reportOrgs = [];
            foreach ($app->customerOrganisationsRepo->forTenant($tenantId) as $org) {
                if ($app->authorization->isVisible($ctx, 'customer_organisation', \TinyTickets\Services\CustomerPolicies::organisationObject($org), 'read')) {
                    $reportOrgs[] = ['id' => $org->id, 'name' => $org->name, 'code' => $org->code];
                }
            }
            usort($reportOrgs, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $meta['reportCustomerOrganisations'] = $reportOrgs;
            $reportContracts = [];
            foreach ($app->contractsRepo->forTenant($tenantId) as $contract) {
                if ($app->authorization->isVisible($ctx, 'contract', \TinyTickets\Services\CustomerPolicies::contractObject($contract), 'read')) {
                    $reportContracts[] = ['id' => $contract->id, 'name' => $contract->name, 'reference' => $contract->reference, 'organisationId' => $contract->organisationId];
                }
            }
            usort($reportContracts, static fn (array $a, array $b): int => strnatcasecmp($a['reference'] . ' ' . $a['name'], $b['reference'] . ' ' . $b['name']));
            $meta['reportContracts'] = $reportContracts;
            $meta['reportServices'] = $meta['reportServices'] ?? [];
            foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
                if ($asset->type !== 'service') {
                    continue;
                }
                $meta['reportServices'][] = ['id' => $asset->id, 'name' => $asset->name, 'ciNumber' => $asset->ciNumber];
            }
            usort($meta['reportServices'], static fn (array $a, array $b): int => strnatcasecmp($a['ciNumber'] . ' ' . $a['name'], $b['ciNumber'] . ' ' . $b['name']));
        }
        $meta['slaPriorities'] = array_map(static fn (array $p): array => ['id' => (string) $p['id'], 'label' => (string) ($p['label'] ?? $p['id'])], $app->itsm->priorities());
        $meta['slaChangeTypes'] = array_map(static fn (array $t): array => ['id' => (string) $t['id'], 'label' => (string) ($t['label'] ?? $t['id'])], $app->itsm->changeTypes());
        $meta['slaRequestStatuses'] = array_map(
            static fn (string $status): array => ['id' => $status, 'label' => ucfirst(str_replace('_', ' ', $status))],
            SlaPolicyService::REQUEST_STATUSES
        );
        return $meta;
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [
                [
                    'id' => 'sla_levels',
                    'label' => 'SLA levels',
                    'description' => 'Response/resolution targets, criticality/environment mapping and availability targets.',
                    'group' => 'Tiny Tickets',
                    'area' => 'sla_levels',
                    'actions' => [
                        'list' => ['method' => 'GET', 'path' => '/api/sla-levels'],
                        'update' => ['method' => 'PATCH', 'path' => '/api/sla-levels/{id}'],
                    ],
                    'route' => '/data?tab=sla',
                    'approval' => true,
                ],
                [
                    'id' => 'sla_calendars',
                    'label' => 'SLA calendars',
                    'description' => 'Business calendars, working hours and holiday exceptions used by SLA calculations.',
                    'group' => 'Tiny Tickets',
                    'area' => 'sla_calendars',
                    'actions' => [
                        'list' => ['method' => 'GET', 'path' => '/api/sla-calendars'],
                        'create' => ['method' => 'POST', 'path' => '/api/sla-calendars'],
                        'update' => ['method' => 'PATCH', 'path' => '/api/sla-calendars/{id}'],
                        'deactivate' => ['method' => 'DELETE', 'path' => '/api/sla-calendars/{id}'],
                    ],
                    'route' => '/sla',
                    'approval' => false,
                    'auditOnly' => true,
                ],
                [
                    'id' => 'sla_policy',
                    'label' => 'SLA policy',
                    'description' => 'Tenant SLA pause/alerts and near-breach policy configuration.',
                    'group' => 'Tiny Tickets',
                    'area' => 'sla_policy',
                    'actions' => [
                        'list' => ['method' => 'GET', 'path' => '/api/sla-policy'],
                        'update' => ['method' => 'PATCH', 'path' => '/api/sla-policy'],
                    ],
                    'route' => '/sla',
                    'approval' => false,
                    'auditOnly' => true,
                ],
            ],
        ];
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\ReportPolicies::reportPolicy();
    }
}
