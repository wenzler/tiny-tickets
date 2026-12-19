<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ReleaseController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TicketFilterDTO;

/** Release grouping, deployment windows, go/no-go checks and outcome tracking. */
final class ReleaseModule implements ModuleInterface
{
    public function id(): string
    {
        return 'releases';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ReleaseController($app->releaseService, $app->auth);
        $router->get('/api/releases', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/releases', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/releases/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/releases/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/releases/{id}/ready', fn (Request $r, array $p) => $controller->ready($r, $p));
        $router->post('/api/releases/{id}/start', fn (Request $r, array $p) => $controller->start($r, $p));
        $router->post('/api/releases/{id}/outcome', fn (Request $r, array $p) => $controller->outcome($r, $p));
        $router->post('/api/releases/{id}/cancel', fn (Request $r, array $p) => $controller->cancel($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$ctx->can('app:tiny_tickets:changes.viewAll') && !$ctx->can('app:tiny_tickets:changes.manage')) {
            return $meta;
        }
        $tenantId = $ctx->tenant->id;
        $tenantWide = $ctx->tenantCan('app:tiny_tickets:changes.viewAll') || $ctx->tenantCan('app:tiny_tickets:changes.manage');
        $permissions = ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'];
        $assetsById = [];
        foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        $groupAllowed = static function (string $groupId) use ($ctx, $permissions, $tenantWide): bool {
            if ($tenantWide) {
                return true;
            }
            foreach ($permissions as $permission) {
                if ($ctx->can($permission) && $ctx->allowsScoped($permission, 'queue', [$groupId])) {
                    return true;
                }
            }
            return false;
        };
        $scopeCovers = static function (array $assetIds, ?string $supportGroupId = null, bool $requireGroup = false) use ($ctx, $permissions, $tenantWide, $assetsById, $groupAllowed): bool {
            if ($tenantWide) {
                return true;
            }
            if ($assetIds === []) {
                return $supportGroupId !== null && $supportGroupId !== '' && $groupAllowed($supportGroupId);
            }
            foreach ($permissions as $permission) {
                if (!$ctx->can($permission)) {
                    continue;
                }
                $allCovered = true;
                foreach ($assetIds as $assetId) {
                    $covered = $ctx->allowsScoped($permission, 'ci', [$assetId]);
                    $asset = $assetsById[$assetId] ?? null;
                    if (!$covered && $asset !== null && $asset->supportGroupId !== null) {
                        $covered = $ctx->allowsScoped($permission, 'queue', [$asset->supportGroupId]);
                    }
                    if (!$covered) {
                        $allCovered = false;
                        break;
                    }
                }
                if (!$allCovered) {
                    continue;
                }
                if ($requireGroup && $supportGroupId !== null && $supportGroupId !== '' && !$ctx->allowsScoped($permission, 'queue', [$supportGroupId])) {
                    continue;
                }
                return true;
            }
            return false;
        };

        // Release owners: active users who hold a change-management role (no emails exposed).
        $owners = [];
        foreach ($app->usersRepo->forTenant($tenantId) as $user) {
            if (!$user->active && $user->id !== $ctx->user->id) {
                continue;
            }
            $rolePermissions = $app->itsm->permissionsForRoles($user->roles);
            $canOwn = $user->id === $ctx->user->id
                || in_array('*', $rolePermissions, true)
                || array_intersect(['app:tiny_tickets:changes.manage', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.approve'], $rolePermissions) !== [];
            if (!$canOwn) {
                continue;
            }
            $owners[] = ['id' => $user->id, 'label' => $user->name . ($user->active ? '' : ' (inactive)'), 'name' => $user->name, 'active' => $user->active];
        }
        usort($owners, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['releaseOwners'] = $owners;

        $groups = [];
        foreach ($app->groupsRepo->forTenant($tenantId) as $group) {
            if (!$groupAllowed($group->id)) {
                continue;
            }
            $groups[] = ['id' => $group->id, 'label' => $group->name . ($group->active ? '' : ' (inactive)'), 'name' => $group->name, 'active' => $group->active];
        }
        usort($groups, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['releaseSupportGroups'] = $groups;

        $changes = [];
        foreach ($app->changesRepo->forTenant($tenantId) as $change) {
            if (!$scopeCovers($change->assetIds)) {
                continue;
            }
            $changes[] = [
                'id' => $change->id,
                'label' => sprintf('%s · %s (%s)', $change->reference, $change->title, $app->itsm->changeStatusLabel($change->status)),
                'reference' => $change->reference,
                'title' => $change->title,
                'status' => $change->status,
                'statusLabel' => $app->itsm->changeStatusLabel($change->status),
            ];
        }
        $meta['releaseChanges'] = $changes;

        $windows = [];
        foreach ($app->calendarWindowService->allForTenant($tenantId, true) as $window) {
            if ($window->type !== 'maintenance') {
                continue;
            }
            $allowed = $window->assetIds === [] ? $tenantWide : $scopeCovers($window->assetIds);
            if (!$allowed) {
                continue;
            }
            $windows[] = [
                'id' => $window->id,
                'label' => sprintf(
                    '%s · %s → %s UTC',
                    $window->name,
                    str_replace('T', ' ', substr($window->start, 0, 16)),
                    substr($window->end, 11, 5)
                ),
                'name' => $window->name,
                'start' => $window->start,
                'end' => $window->end,
            ];
        }
        $meta['releaseMaintenanceWindows'] = $windows;

        $incidents = [];
        foreach ($app->ticketsRepo->search(new TicketFilterDTO(tenantId: $tenantId, scope: 'all'), 0, 500)->items as $ticket) {
            $allowed = $tenantWide
                ? true
                : (($ticket->assetIds !== [] && $scopeCovers($ticket->assetIds)) || ($ticket->groupId !== null && $groupAllowed($ticket->groupId)));
            if (!$allowed) {
                continue;
            }
            $incidents[] = [
                'id' => $ticket->id,
                'label' => sprintf('%s · %s (%s)', $ticket->number, $ticket->title, $app->itsm->statusLabel($ticket->status)),
                'number' => $ticket->number,
                'title' => $ticket->title,
                'status' => $ticket->status,
            ];
        }
        $meta['releaseIncidents'] = $incidents;
        $meta['releaseVerificationResults'] = [
            ['id' => 'verified', 'label' => 'Verified / passed'],
            ['id' => 'failed', 'label' => 'Verification failed'],
            ['id' => 'not_verified', 'label' => 'Not verified yet'],
        ];
        $meta['releaseOutcomes'] = [
            ['id' => 'deployed', 'label' => 'Deployed successfully'],
            ['id' => 'rolled_back', 'label' => 'Rolled back'],
            ['id' => 'failed', 'label' => 'Failed and rolled back'],
        ];
        return $meta;
    }
}
