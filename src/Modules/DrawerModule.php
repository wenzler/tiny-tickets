<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Controllers\DrawerConnectorController;
use TinyTickets\Controllers\DrawerController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Services\DrawerPolicies;
use TinyTickets\Services\WorkspacePluginService;

/** Doc Drawer documentation workspace plugin: drawers, pages, files and revisions. */
final class DrawerModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'drawer';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new DrawerController($app->drawerService, $app->auth, $app->workspacePlugins);
        $connectorController = new DrawerConnectorController($app->drawerConnectors, $app->auth, $app->workspacePlugins);
        $router->get('/api/drawer/connectors', fn (Request $r, array $p = []) => $connectorController->list($r));
        $router->get('/api/drawer/connectors/options', fn (Request $r, array $p = []) => $connectorController->options($r));
        $router->get('/api/drawer/connectors/audit', fn (Request $r, array $p = []) => $connectorController->audit($r));
        $router->post('/api/drawer/connectors', fn (Request $r, array $p = []) => $connectorController->create($r));
        $router->get('/api/drawer/connectors/{id}', fn (Request $r, array $p = []) => $connectorController->show($r, $p));
        $router->patch('/api/drawer/connectors/{id}', fn (Request $r, array $p = []) => $connectorController->update($r, $p));
        $router->delete('/api/drawer/connectors/{id}', fn (Request $r, array $p = []) => $connectorController->delete($r, $p));
        $router->post('/api/drawer/connectors/{id}/test', fn (Request $r, array $p = []) => $connectorController->test($r, $p));
        $router->post('/api/drawer/nodes/{id}/connectors/{connectorId}/invoke', fn (Request $r, array $p = []) => $connectorController->invokeForNode($r, $p));
        $router->get('/api/drawer/templates', fn (Request $r, array $p = []) => $controller->listTemplates($r));
        $router->post('/api/drawer/templates', fn (Request $r, array $p = []) => $controller->createTemplate($r));
        $router->patch('/api/drawer/templates/{id}', fn (Request $r, array $p) => $controller->updateTemplate($r, $p));
        $router->delete('/api/drawer/templates/{id}', fn (Request $r, array $p) => $controller->deleteTemplate($r, $p));
        $router->get('/api/drawer/drawers', fn (Request $r, array $p = []) => $controller->listDrawers($r));
        $router->post('/api/drawer/drawers', fn (Request $r, array $p = []) => $controller->createDrawer($r));
        $router->get('/api/drawer/drawers/{id}', fn (Request $r, array $p) => $controller->showDrawer($r, $p));
        $router->patch('/api/drawer/drawers/{id}', fn (Request $r, array $p) => $controller->updateDrawer($r, $p));
        $router->post('/api/drawer/drawers/{id}/archive', fn (Request $r, array $p) => $controller->archiveDrawer($r, $p));
        $router->post('/api/drawer/drawers/{id}/restore', fn (Request $r, array $p) => $controller->restoreDrawer($r, $p));
        $router->patch('/api/drawer/drawers/{id}/access', fn (Request $r, array $p) => $controller->updateAccess($r, $p));
        $router->post('/api/drawer/drawers/{id}/nodes', fn (Request $r, array $p) => $controller->createNode($r, $p));
        $router->post('/api/drawer/drawers/{id}/files', fn (Request $r, array $p) => $controller->uploadFile($r, $p));
        $router->post('/api/drawer/drawers/{id}/images', fn (Request $r, array $p) => $controller->uploadImage($r, $p));
        $router->get('/api/drawer/nodes/{id}', fn (Request $r, array $p) => $controller->showNode($r, $p));
        $router->patch('/api/drawer/nodes/{id}', fn (Request $r, array $p) => $controller->updateNode($r, $p));
        $router->get('/api/drawer/nodes/{id}/access', fn (Request $r, array $p) => $controller->nodeAccess($r, $p));
        $router->patch('/api/drawer/nodes/{id}/access', fn (Request $r, array $p) => $controller->updateNodeAccess($r, $p));
        $router->delete('/api/drawer/nodes/{id}', fn (Request $r, array $p) => $controller->deleteNode($r, $p));
        $router->post('/api/drawer/nodes/{id}/archive', fn (Request $r, array $p) => $controller->archiveNode($r, $p));
        $router->post('/api/drawer/nodes/{id}/restore', fn (Request $r, array $p) => $controller->restoreNode($r, $p));
        $router->post('/api/drawer/nodes/{id}/revisions', fn (Request $r, array $p) => $controller->savePage($r, $p));
        $router->post('/api/drawer/nodes/{id}/workflow', fn (Request $r, array $p) => $controller->workflow($r, $p));
        $router->get('/api/drawer/nodes/{id}/revisions', fn (Request $r, array $p) => $controller->listRevisions($r, $p));
        $router->get('/api/drawer/nodes/{id}/revisions/{revId}', fn (Request $r, array $p) => $controller->showRevision($r, $p));
        $router->get('/api/drawer/nodes/{id}/comments', fn (Request $r, array $p) => $controller->listComments($r, $p));
        $router->post('/api/drawer/nodes/{id}/comments', fn (Request $r, array $p) => $controller->createComment($r, $p));
        $router->post('/api/drawer/comments/{id}/resolve', fn (Request $r, array $p) => $controller->resolveComment($r, $p));
        $router->post('/api/drawer/comments/{id}/reopen', fn (Request $r, array $p) => $controller->reopenComment($r, $p));
        $router->delete('/api/drawer/comments/{id}', fn (Request $r, array $p) => $controller->deleteComment($r, $p));
        $router->post('/api/drawer/nodes/{id}/files', fn (Request $r, array $p) => $controller->uploadFileVersion($r, $p));
        $router->get('/api/drawer/nodes/{id}/manifests', fn (Request $r, array $p) => $controller->listManifests($r, $p));
        $router->post('/api/drawer/nodes/{id}/manifests', fn (Request $r, array $p) => $controller->createManifest($r, $p));
        $router->get('/api/drawer/manifests/{id}', fn (Request $r, array $p) => $controller->showManifest($r, $p));
        $router->post('/api/drawer/manifests/{id}/pdf', fn (Request $r, array $p) => $controller->attachManifestPdf($r, $p));
        $router->get('/api/drawer/manifests/{id}/pdf', fn (Request $r, array $p) => $controller->manifestPdf($r, $p));
        $router->get('/api/drawer/manifests/{id}/bundle', fn (Request $r, array $p) => $controller->manifestBundle($r, $p));
        $router->post('/api/drawer/manifests/{id}/signatures', fn (Request $r, array $p) => $controller->addManifestSignature($r, $p));
        $router->post('/api/drawer/manifests/{id}/signatures/{sigId}/revoke', fn (Request $r, array $p) => $controller->revokeManifestSignature($r, $p));
        $router->post('/api/drawer/manifests/{id}/revoke', fn (Request $r, array $p) => $controller->revokeManifest($r, $p));
        $router->get('/api/drawer/manifests/{id}/verify', fn (Request $r, array $p) => $controller->verifyManifest($r, $p));
        $router->get('/api/drawer/files/{id}/content', fn (Request $r, array $p) => $controller->fileContent($r, $p));
        $router->get('/api/drawer/files/{id}/diagram', fn (Request $r, array $p) => $controller->drawerDiagram($r, $p));
        $router->get('/api/drawer/drawers/{id}/diagrams', fn (Request $r, array $p) => $controller->listDiagrams($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$app->workspacePlugins->isEnabled($ctx->tenant->id, WorkspacePluginService::DOC_DRAWER)) {
            return $meta;
        }
        $drawers = [];
        $canManageDrawers = $app->drawerAccess->canManageDrawers($ctx);
        $canManageAny = $canManageDrawers;
        $canEditAny = $app->drawerAccess->canEditAnyDrawer($ctx);
        foreach ($app->drawersRepo->drawersForTenant($ctx->tenant->id) as $drawer) {
            if (!$app->drawerAccess->canView($ctx, $drawer)) {
                continue;
            }
            if ($app->drawerAccess->canEdit($ctx, $drawer->id) || $app->drawerAccess->canManage($ctx, $drawer->id)) {
                $canEditAny = true;
            }
            if ($app->drawerAccess->canManage($ctx, $drawer->id)) {
                $canManageAny = true;
            }
            $drawers[] = [
                'id' => $drawer->id,
                'label' => $drawer->key . ' - ' . $drawer->name,
                'key' => $drawer->key,
                'name' => $drawer->name,
                'visibility' => $drawer->visibility,
                'teamId' => $drawer->teamId,
                'teamName' => $drawer->teamId !== null ? $app->groupsRepo->find($ctx->tenant->id, $drawer->teamId)?->name : null,
                'isOwner' => $app->drawerAccess->isOwner($ctx, $drawer),
                'isMember' => $app->drawerAccess->isMember($ctx, $drawer),
                'accessMap' => $app->drawerAccess->drawerAccessMap($ctx, $drawer),
            ];
        }
        $meta['drawers'] = $drawers;
        $meta['drawerPermissions'] = [
            'canManage' => $canManageDrawers,
            'canManageAnyDrawer' => $canManageAny,
            'canEdit' => $canEditAny,
            'accessMap' => [
                'manage_drawers' => $canManageDrawers,
                'edit_any' => $canEditAny,
            ],
        ];
        if ($canEditAny) {
            $meta['drawerTemplates'] = $app->drawerService->allTemplates($ctx->tenant->id, false);
            $meta['drawerLimits'] = $app->drawerService->limits();
        }
        // Tenant user/group directories and ACL role options are only exposed
        // to actors who can actually manage drawer access, not every tenant user.
        if ($canManageAny) {
            $meta['drawerVisibilities'] = [
                ['id' => 'tenant', 'label' => 'Tenant-wide read (all users in this tenant)'],
                ['id' => 'restricted', 'label' => 'Restricted (drawer roles only)'],
            ];
            $drawerPolicy = $app->authorizationPolicies->objectType('drawer');
            $roleGrants = is_array($drawerPolicy['roleGrants'] ?? null) ? $drawerPolicy['roleGrants'] : DrawerPolicies::roleOperationGrants();
            $meta['drawerRoles'] = array_map(static function (string $role) use ($roleGrants): array {
                return [
                    'id' => $role,
                    'label' => DrawerPolicies::roleLabel($role),
                    'operations' => array_values(is_array($roleGrants[$role] ?? null) ? $roleGrants[$role] : []),
                ];
            }, array_keys($roleGrants));
            $drawerUsers = [];
            foreach ($app->usersRepo->forTenant($ctx->tenant->id) as $user) {
                if ($user->active) {
                    $drawerUsers[] = ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
                }
            }
            usort($drawerUsers, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $meta['drawerUsers'] = $drawerUsers;
            $drawerGroups = [];
            foreach ($app->groupsRepo->forTenant($ctx->tenant->id) as $group) {
                if ($group->active) {
                    $drawerGroups[] = ['id' => $group->id, 'name' => $group->name, 'code' => $group->code];
                }
            }
            usort($drawerGroups, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $meta['drawerGroups'] = $drawerGroups;
            $meta['drawerTeams'] = array_map(static fn (array $group): array => [
                'id' => $group['id'],
                'label' => $group['name'] . ' (' . $group['code'] . ')',
                'name' => $group['name'],
                'code' => $group['code'],
            ], $drawerGroups);
        }
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return DrawerPolicies::drawerPolicy();
    }
}
