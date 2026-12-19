<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ReportingController;
use TinyTickets\Controllers\ServiceProfileController;
use TinyTickets\Controllers\SlaCalendarController;
use TinyTickets\Controllers\SlaLevelController;
use TinyTickets\Controllers\SlaPolicyController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\SlaPolicyService;

/** Service level management matrix, business calendars, policy and reporting. */
final class SlaModule implements ModuleInterface
{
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
            $assets[] = ['id' => $asset->id, 'label' => $asset->ciNumber . ' · ' . $asset->name, 'name' => $asset->name, 'active' => !$asset->isDecommissioned()];
        }
        usort($assets, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['slaAssets'] = $assets;

        $contracts = [];
        foreach ($app->contractsRepo->forTenant($tenantId) as $contract) {
            $contracts[] = ['id' => $contract->id, 'label' => $contract->reference . ' · ' . $contract->name, 'name' => $contract->name];
        }
        usort($contracts, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['slaContracts'] = $contracts;
        }
        $meta['slaPriorities'] = array_map(static fn (array $p): array => ['id' => (string) $p['id'], 'label' => (string) ($p['label'] ?? $p['id'])], $app->itsm->priorities());
        $meta['slaChangeTypes'] = array_map(static fn (array $t): array => ['id' => (string) $t['id'], 'label' => (string) ($t['label'] ?? $t['id'])], $app->itsm->changeTypes());
        $meta['slaRequestStatuses'] = array_map(
            static fn (string $status): array => ['id' => $status, 'label' => ucfirst(str_replace('_', ' ', $status))],
            SlaPolicyService::REQUEST_STATUSES
        );
        return $meta;
    }
}
