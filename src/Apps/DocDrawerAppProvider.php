<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Contracts\CapabilityAssignmentContributorInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Services\Context\DrawerContextProvider;
use TinyTickets\Services\DrawerPolicies;
use TinyTickets\Archive\DocDrawerArchiveProvider;
use TinyTickets\Data\Json\JsonDrawerRepository;
use TinyTickets\Governance\Audit\DrawerConnectorAuditSource;
use TinyTickets\Governance\Evidence\DrawerManifestEvidenceProvider;
use TinyTickets\Privacy\DocDrawerPrivacyProvider;
use TinyTickets\Services\DrawerAccessService;
use TinyTickets\Services\DrawerArchiveService;
use TinyTickets\Services\DrawerBuiltinConnectorService;
use TinyTickets\Services\DrawerConnectorService;
use TinyTickets\Services\DrawerService;
use TinyTickets\Support\DrawerStorage;

/** Doc Drawer documentation app runtime ownership. */
final class DocDrawerAppProvider extends AbstractAppRuntimeProvider implements \TinyTickets\Contracts\AppModelContributorInterface, AppMetaContributorInterface, CapabilityAssignmentContributorInterface
{
    private ?App $app = null;
    private ?DrawerContextProvider $contextProvider = null;

    public function appId(): string
    {
        return 'doc_drawer';
    }

    public function storageFilePrefixes(): array
    {
        return ['drawer_'];
    }

    public function documents(): array
    {
        return [
            'drawer_drawers.json' => $this->doc('drawer_drawers.json', ['table' => 'drawer_drawers', 'archiveType' => 'drawer_drawers', 'columns' => ['key' => 'key', 'name' => 'name', 'visibility' => 'visibility']]),
            'drawer_nodes.json' => $this->doc('drawer_nodes.json', ['table' => 'drawer_nodes', 'columns' => ['drawer_id' => 'drawerId', 'parent_id' => 'parentId', 'type' => 'type', 'title' => 'title', 'restricted' => 'restricted']]),
            'drawer_revisions.json' => $this->doc('drawer_revisions.json', ['table' => 'drawer_revisions', 'columns' => ['drawer_id' => 'drawerId', 'node_id' => 'nodeId', 'revision_number' => 'revisionNumber', 'hash' => 'hash', 'created_at' => 'createdAt']]),
            'drawer_files.json' => $this->doc('drawer_files.json', ['table' => 'drawer_files', 'columns' => ['drawer_id' => 'drawerId', 'node_id' => 'nodeId', 'filename' => 'filename', 'mime' => 'mime', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']]),
            'drawer_templates.json' => $this->doc('drawer_templates.json'),
            'drawer_comments.json' => $this->doc('drawer_comments.json'),
            'drawer_manifests.json' => $this->doc('drawer_manifests.json'),
            'drawer_connectors.json' => $this->doc('drawer_connectors.json'),
            'drawer_connector_audit.json' => $this->doc('drawer_connector_audit.json'),
            'drawer_connector_usage.json' => $this->doc('drawer_connector_usage.json'),
        ];
    }

    public function archiveTypePrefixes(): array
    {
        return ['drawer_'];
    }

    public function frameworkMigration(): array
    {
        return [
            'ownershipDocuments' => [[
                'file' => 'drawer_drawers.json',
                'appId' => 'doc_drawer',
                'scope' => 'tenant',
                'collection' => 'items',
                'fields' => [
                    'ownerTeamId' => ['from' => ['ownerTeamId', 'teamId'], 'kind' => 'team', 'default' => null],
                    'sharedWith' => ['from' => ['sharedWith'], 'kind' => 'shares', 'default' => []],
                ],
            ]],
        ];
    }
    public function modules(): array
    {
        return [];
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function appModel(): array
    {
        return DocDrawerAppModel::definition(
            fn (string $objectId, string $operation, string $kind): mixed => $this->methodBinding($objectId, $operation, $kind)
        );
    }

    public function capabilityAssignments(EvaluationContext $context): array
    {
        if ($this->app === null || $context->actorKind() !== 'user') {
            return [];
        }
        $user = $this->app->usersRepo->findById($context->actorId());
        if ($user === null) {
            return [];
        }
        $out = [];
        foreach ($this->app->drawerAccess->capabilityAssignmentsForUser($context->tenantId, $user) as $row) {
            $roleId = (string) $row['roleId'];
            $row['rolePackVersion'] = $this->app->rolePackRegistry->versionForRole($roleId);
            $out[] = $row;
        }
        return $out;
    }

    public function registerRepositories(App $app): void
    {
        $this->app = $app;
        $app->drawersRepo = new JsonDrawerRepository($app->store);
        $app->drawerStorage = new DrawerStorage($app->store, $app->sharedBlobRoot ?? null);
        $app->appContracts->register('doc_drawer.references', new \TinyTickets\Services\DrawerReferenceAdapter($app->drawersRepo));
    }

    public function registerSupportServices(App $app): void
    {
        $this->app = $app;
        $app->drawerArchiveService = new DrawerArchiveService($app->store, $app->drawersRepo, $app->drawerStorage);
    }

    public function registerServices(App $app): void
    {
        $this->app = $app;
        $app->drawerAccess = new DrawerAccessService($app->drawersRepo, $app->usersRepo, $app->itsm, $app->approvalPolicyService, $app->authorization);
        $transport = $app->config('drawer_connector_transport');
        $security = $app->config('drawer_connector_security');
        $connectorConfig = new \TinyTickets\Services\DrawerConnectorService(
            $app->store,
            $app->itsm,
            $app->usersRepo,
            $app->drawersRepo,
            $app->drawerAccess,
            $transport instanceof \TinyTickets\Contracts\HttpTransportInterface ? $transport : null,
            is_array($security) ? $security : null,
            new DrawerBuiltinConnectorService(new \TinyTickets\Services\LocalScopeCrepeProviderClient($app->scopeCrepeProviderApi))
        );
        $app->drawerConnectors = $connectorConfig;
        $app->drawerService = new DrawerService($app->drawersRepo, $app->drawerStorage, $app->usersRepo, $app->itsm, $app->drawerAccess, $app->groupsRepo, $app->store, $app->drawerConnectors, $app->drawerArchiveService, $app->appEvents);
        $app->appContracts->register('doc_drawer.governance_evidence', new \TinyTickets\Services\DrawerEvidenceAdapter($app->drawerService));
        $this->contextProvider = new DrawerContextProvider($app->drawerAccess, $app->drawersRepo, $app->teamHierarchy);
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$app->workspacePlugins->isEnabled($ctx->tenant->id, \TinyTickets\Services\WorkspacePluginService::DOC_DRAWER)) {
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
        if ($canManageAny) {
            $meta['drawerVisibilities'] = [
                ['id' => 'tenant', 'label' => 'Tenant-wide read (all users in this tenant)'],
                ['id' => 'restricted', 'label' => 'Restricted (drawer roles only)'],
            ];
            $roleGrants = $app->drawerAccess->roleGrants();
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

    private function methodBinding(string $objectId, string $operation, string $kind): mixed
    {
        if ($this->app === null) {
            return 'doc_drawer.method.' . $kind;
        }
        return function (array $params, Request $request, EvaluationContext $context, PolicyDecisionResult $decision) use ($objectId, $operation, $kind): Response {
            $model = $this->app->appModels->get('doc_drawer');
            $object = $model?->objects[$objectId] ?? null;
            $method = $object?->methods[$operation] ?? null;
            if ($object !== null && $method !== null && $method->query !== null) {
                $this->app->appModelQueryCompiler->compileQuery($object, $method, $context, $request->query);
            }
            $ctx = $this->app->auth->requireContext();
            return $this->dispatchMethodKind($kind, $ctx, $request, $params);
        };
    }

    private function dispatchMethodKind(string $kind, AuthContextDTO $ctx, Request $request, array $params): Response
    {
        $app = $this->app;
        $id = (string) ($params['id'] ?? '');
        $input = $request->json();
        $query = $request->query;
        $data = static fn (mixed $value, int $status = 200): Response => Response::json(['data' => $value], $status);
        $uploadFile = static function (Request $request, string $missing): array {
            $file = $request->file('file');
            if ($file === null) {
                throw HttpException::validation(['file' => $missing]);
            }
            return $file;
        };
        return match ($kind) {
            'drawer.list' => $data($app->drawerService->listDrawers($ctx)),
            'drawer.create' => $data($app->drawerService->createDrawer($ctx, $input), 201),
            'drawer.read' => $data($app->drawerService->showDrawer($ctx, $id)),
            'drawer.update' => $data($app->drawerService->updateDrawer($ctx, $id, $input)),
            'drawer.archive' => $data($app->drawerService->archiveDrawer($ctx, $id)),
            'drawer.restore' => $data($app->drawerService->restoreDrawer($ctx, $id)),
            'drawer.update_access' => $data($app->drawerService->updateAccess($ctx, $id, $input)),
            'drawer.create_node' => $data($app->drawerService->createNode($ctx, $id, $input), 201),
            'drawer.upload_file' => $data($app->drawerService->uploadFileNode($ctx, $id, $uploadFile($request, 'Choose a file to upload.'), [
                'parentId' => $request->formValue('parentId'),
                'title' => $request->formValue('title'),
                'restricted' => $request->formValue('restricted') === '1',
            ]), 201),
            'drawer.upload_image' => (static function () use ($app, $ctx, $id, $request, $uploadFile, $data): Response {
                $result = $app->drawerService->uploadImage($ctx, $id, $uploadFile($request, 'Choose an image to upload.'), ['nodeId' => $request->formValue('nodeId')]);
                $result['contentUrl'] = rtrim($request->basePath, '/') . '/api/drawer/files/' . rawurlencode((string) $result['file']['id']) . '/content';
                return $data($result, 201);
            })(),
            'drawer.diagrams' => $data($app->drawerService->listDrawerDiagrams($ctx, $id)),
            'template.list' => $data($app->drawerService->listTemplates($ctx)),
            'template.create' => $data($app->drawerService->createTemplate($ctx, $input), 201),
            'template.update' => $data($app->drawerService->updateTemplate($ctx, $id, $input)),
            'template.delete' => $data($app->drawerService->deleteTemplate($ctx, $id)),
            'node.read' => $data($app->drawerService->showNode($ctx, $id)),
            'node.update' => $data($app->drawerService->updateNode($ctx, $id, $input)),
            'node.access' => $data($app->drawerService->nodeAccessView($ctx, $id)),
            'node.update_access' => $data($app->drawerService->updateNodeAccess($ctx, $id, $input)),
            'node.delete' => $data(['deleted' => $app->drawerService->deleteNode($ctx, $id)]),
            'node.archive' => $data($app->drawerService->setNodeArchived($ctx, $id, true)),
            'node.restore' => $data($app->drawerService->setNodeArchived($ctx, $id, false)),
            'node.save_revision' => $data($app->drawerService->savePage($ctx, $id, $input), 201),
            'node.workflow' => $data($app->drawerService->workflow($ctx, $id, $input)),
            'node.upload_version' => $data($app->drawerService->uploadFileVersion($ctx, $id, $uploadFile($request, 'Choose a file version to upload.')), 201),
            'revision.list' => $data($app->drawerService->listRevisions($ctx, $id)),
            'revision.read' => $data($app->drawerService->showRevision($ctx, $id, (string) ($params['revId'] ?? ''))),
            'comment.list' => $data($app->drawerService->listComments($ctx, $id)),
            'comment.create' => $data($app->drawerService->createComment($ctx, $id, $input), 201),
            'comment.resolve' => $data($app->drawerService->setCommentResolved($ctx, $id, true)),
            'comment.reopen' => $data($app->drawerService->setCommentResolved($ctx, $id, false)),
            'comment.delete' => $data($app->drawerService->deleteComment($ctx, $id)),
            'manifest.list' => $data($app->drawerService->listManifests($ctx, $id)),
            'manifest.create' => $data($app->drawerService->createManifest($ctx, $id, $input), 201),
            'manifest.read' => $data($app->drawerService->showManifest($ctx, $id)),
            'manifest.attach_pdf' => $data($app->drawerService->attachManifestPdf($ctx, $id, $input)),
            'download.manifest_pdf' => $this->manifestPdfResponse($request, $app->drawerService->manifestPdf($ctx, $id)),
            'download.manifest_bundle' => $this->manifestBundleResponse($app->drawerService->manifestBundle($ctx, $id), $id),
            'manifest.add_signature' => $data($app->drawerService->addManifestSignature($ctx, $id, $input), 201),
            'manifest.revoke_signature' => $data($app->drawerService->revokeManifestSignature($ctx, $id, (string) ($params['sigId'] ?? ''), $input)),
            'manifest.revoke' => $data($app->drawerService->revokeManifest($ctx, $id, $input)),
            'manifest.verify' => $data($app->drawerService->verifyManifest($ctx, $id)),
            'download.content' => $this->fileContentResponse($request, $app->drawerService->fileContent($ctx, $id)),
            'file.diagram' => $data($app->drawerService->drawerDiagram($ctx, $id)),
            'connector.list' => $data($app->drawerConnectors->listConnectors($ctx, ($request->queryString('includeInactive', '1') ?? '1') !== '0')),
            'connector.options' => $data($app->drawerConnectors->connectorOptions($ctx)),
            'connector.audit' => $data($app->drawerConnectors->listAudit($ctx, $query)),
            'connector.create' => $data($app->drawerConnectors->createConnector($ctx, $input), 201),
            'connector.read' => $data($app->drawerConnectors->showConnector($ctx, $id)),
            'connector.update' => $data($app->drawerConnectors->updateConnector($ctx, $id, $input)),
            'connector.delete' => $data($app->drawerConnectors->deleteConnector($ctx, $id)),
            'connector.test' => $data($app->drawerConnectors->testConnector($ctx, $id, $input)),
            'connector.invoke' => $data($app->drawerConnectors->invokeForNode($ctx, $id, (string) ($params['connectorId'] ?? ''), $input)),
            default => throw new \RuntimeException('Unknown Doc Drawer AppModel handler: ' . $kind),
        };
    }

    /** @param array{file: \TinyTickets\Dto\DrawerFileDTO, bytes: string} $payload */
    private function fileContentResponse(Request $request, array $payload): Response
    {
        $file = $payload['file'];
        $bytes = $payload['bytes'];
        $filename = $file->filename;
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'file';
        $ascii = str_replace(['\\', '"'], ['_', "'"], $ascii);
        $download = ($request->queryString('download', '') ?? '') !== '';
        $disposition = sprintf("%s; filename=\"%s\"; filename*=UTF-8''%s", $download ? 'attachment' : 'inline', $ascii, rawurlencode($filename));
        return new Response(200, [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->sizeBytes,
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'private, max-age=3600',
        ], $bytes);
    }

    /** @param array<string,mixed> $payload */
    private function manifestPdfResponse(Request $request, array $payload): Response
    {
        $filename = (string) $payload['filename'];
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'snapshot.pdf';
        $ascii = str_replace(['\\', '"'], ['_', "'"], $ascii);
        $download = ($request->queryString('download', '') ?? '') !== '';
        $disposition = sprintf("%s; filename=\"%s\"; filename*=UTF-8''%s", $download ? 'attachment' : 'inline', $ascii, rawurlencode($filename));
        return new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) $payload['sizeBytes'],
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
        ], $payload['bytes']);
    }

    /** @param array<string,mixed> $bundle */
    private function manifestBundleResponse(array $bundle, string $id): Response
    {
        $bytes = (string) json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $filename = 'drawer-manifest-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $id) . '.json';
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $bytes);
    }

    public function archiveProviders(App $app): array
    {
        return [new DocDrawerArchiveProvider($app->drawerArchiveService, $app->store)];
    }

    public function privacyProviders(App $app): array
    {
        return [new DocDrawerPrivacyProvider($app->drawersRepo, $app->drawerStorage, $app->store)];
    }

    public function registerGovernance(App $app): void
    {
        $app->governanceAuditSources->register(new DrawerConnectorAuditSource($app->drawerConnectors));
        $app->governanceEvidenceProviders->register(new DrawerManifestEvidenceProvider($app->drawerService, $app->drawersRepo, $app->drawerAccess));
    }

    public function exportTransferBlueprint(App $app, string $tenantId): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'drawerTemplates' => $app->drawerService->exportTemplatesForTenant($tenantId),
        ], []);
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): \TinyTickets\Services\AppTransferExport
    {
        $warnings = [];
        $drawerDrawers = [];
        $drawerNodes = [];
        $drawerRevisions = [];
        $drawerFiles = [];
        $drawerBlobs = [];
        foreach ($app->drawersRepo->drawersForTenant($tenantId) as $drawer) {
            $drawerDrawers[] = $drawer->toArray();
            foreach ($app->drawersRepo->nodesForDrawer($tenantId, $drawer->id) as $node) {
                $drawerNodes[] = $node->toArray();
                foreach ($app->drawersRepo->revisionsForNode($tenantId, $node->id) as $revision) {
                    $drawerRevisions[] = $revision->toArray();
                }
            }
            foreach ($app->drawersRepo->filesForDrawer($tenantId, $drawer->id) as $file) {
                $drawerFiles[] = $file->toArray();
                if (!isset($drawerBlobs[$file->sha256])) {
                    $bytes = $app->drawerStorage->read($tenantId, $file->sha256);
                    if ($bytes !== null && strlen($bytes) === $file->sizeBytes && hash_equals($file->sha256, hash('sha256', $bytes))) {
                        $drawerBlobs[$file->sha256] = base64_encode($bytes);
                    } else {
                        $warnings[] = sprintf('Drawer file %s (%s) is missing or failed its integrity check and was skipped.', $file->filename, $file->id);
                    }
                }
            }
        }
        $drawerManifests = $app->drawerService->exportManifestsForTenant($tenantId);
        foreach ($drawerManifests as $manifest) {
            if (!is_array($manifest) || !is_array($manifest['pdf'] ?? null)) {
                continue;
            }
            $sha = (string) ($manifest['pdf']['sha256'] ?? '');
            if ($sha === '' || isset($drawerBlobs[$sha])) {
                continue;
            }
            $bytes = $app->drawerStorage->read($tenantId, $sha);
            if ($bytes !== null && hash_equals($sha, hash('sha256', $bytes))) {
                $drawerBlobs[$sha] = base64_encode($bytes);
            } else {
                $warnings[] = sprintf('Drawer manifest PDF %s for manifest %s is missing or failed its integrity check and was skipped.', (string) ($manifest['pdf']['filename'] ?? $sha), (string) ($manifest['id'] ?? ''));
            }
        }
        $connectors = $app->drawerConnectors->exportConnectorsForTenant($tenantId);
        if ($connectors !== []) {
            $warnings[] = 'Doc Drawer connector definitions are exported without credentials; configure connector credentials after import/clone.';
        }
        return new \TinyTickets\Services\AppTransferExport([
            'drawerDrawers' => $drawerDrawers,
            'drawerNodes' => $drawerNodes,
            'drawerRevisions' => $drawerRevisions,
            'drawerFiles' => $drawerFiles,
            'drawerBlobs' => $drawerBlobs,
            'drawerManifests' => $drawerManifests,
            'drawerComments' => $app->drawerService->exportCommentsForTenant($tenantId),
            'drawerConnectors' => $connectors,
        ], $warnings);
    }


    public function planTransferImport(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $rows = &$ctx->rows;
        $realTarget = $ctx->realTenant();
        $isDryPlaceholder = $ctx->isDryPlaceholder();
        $existingDrawersByKey = [];
        if (!$isDryPlaceholder) {
            foreach ($app->drawersRepo->drawersForTenant($realTarget) as $drawer) {
                $existingDrawersByKey[strtoupper($drawer->key)] = $drawer;
            }
        }
        $drawerMap = [];
        $drawerRows = [];
        foreach (($sections['drawerDrawers'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $key = strtoupper(trim((string) ($raw['key'] ?? '')));
            $existing = $key !== '' ? ($existingDrawersByKey[$key] ?? null) : null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('drw');
            $drawerMap[$oldId] = $newId;
            $drawerRows[] = ['oldId' => $oldId, 'newId' => $newId, 'existing' => $existing, 'raw' => $raw];
        }
        $maps['drawer'] = $drawerMap;
        $rows['drawer'] = $drawerRows;
        $connectorMap = [];
        foreach (($sections['drawerConnectors'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $connectorMap[$raw['id']] = \TinyTickets\Support\Ids::new('dcon');
            }
        }
        $maps['connector'] = $connectorMap;
    }

    public function importTransferBlueprint(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $counts['drawerTemplates'] = 0;
        if (is_array($sections['drawerTemplates'] ?? null)) {
            $counts['drawerTemplates'] = $app->drawerService->importTemplates(
                array_values(array_filter($sections['drawerTemplates'], 'is_array')),
                $realTarget,
                $ctx->maps['user'],
                $dry
            );
        }
    }

    public function importTransferTransactions(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $warnings = &$ctx->warnings;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $ctxAuth = $ctx->auth;
        $userMap = &$maps['user'];
        $groupMap = &$maps['group'];
        $drawerMap = &$maps['drawer'];
        $connectorMap = &$maps['connector'];

        $counts['drawerBlobs'] = 0;
        $validDrawerBlobs = [];
        foreach (($sections['drawerBlobs'] ?? []) as $sha => $encoded) {
            if (!is_string($sha) || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1 || !is_string($encoded)) {
                continue;
            }
            $bytes = base64_decode($encoded, true);
            if ($bytes === false || !hash_equals($sha, hash('sha256', $bytes))) {
                $warnings[] = 'Skipped a Doc Drawer blob that failed its integrity check.';
                continue;
            }
            $validDrawerBlobs[$sha] = true;
            $counts['drawerBlobs']++;
            if (!$dry) {
                $app->drawerStorage->write($realTarget, $sha, $bytes);
            }
        }
        $nodeMap = [];
        foreach (($sections['drawerNodes'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $nodeMap[$raw['id']] = \TinyTickets\Support\Ids::new('drn');
            }
        }
        $maps['drawerNode'] = $nodeMap;
        $counts['drawerDrawers'] = 0;
        foreach (($sections['drawerDrawers'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedDrawer = $drawerMap[$raw['id']] ?? null;
            if ($mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $mappedDrawer;
            $raw['tenantId'] = $realTarget;
            $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['teamId'] = is_string($raw['teamId'] ?? null) && $raw['teamId'] !== '' ? ($this->mapId($raw['teamId'], $groupMap) ?? null) : null;
            $access = [];
            foreach ((is_array($raw['access'] ?? null) ? $raw['access'] : []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = (string) ($entry['principalId'] ?? '');
                $role = (string) ($entry['role'] ?? '');
                if ($type === 'user') {
                    $principalId = $this->mapId($principalId, $userMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer ACL entry for a user that was not imported into the target tenant (drawer %s).', (string) ($raw['key'] ?? ''));
                        continue;
                    }
                } elseif ($type === 'group') {
                    $principalId = $this->mapId($principalId, $groupMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer ACL entry for a support group that was not imported into the target tenant (drawer %s).', (string) ($raw['key'] ?? ''));
                        continue;
                    }
                } elseif ($type !== 'directory_group') {
                    continue;
                }
                if ($principalId === '' || $role === '') {
                    continue;
                }
                $access[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            }
            $raw['access'] = $access;
            $accessEvents = [];
            foreach ((is_array($raw['accessEvents'] ?? null) ? $raw['accessEvents'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['by'] = $this->mapId($event['by'] ?? null, $userMap);
                if (($event['scope'] ?? '') === 'node') {
                    $mappedEventNode = is_string($event['nodeId'] ?? null) ? ($nodeMap[$event['nodeId']] ?? null) : null;
                    if ($mappedEventNode === null) {
                        continue;
                    }
                    $event['nodeId'] = $mappedEventNode;
                }
                $accessEvents[] = $event;
            }
            $raw['accessEvents'] = $accessEvents;
            $counts['drawerDrawers']++;
            if (!$dry) {
                $app->drawersRepo->saveDrawer(\TinyTickets\Dto\DrawerDTO::fromArray($raw));
            }
        }

        $revisionMap = [];
        foreach (($sections['drawerRevisions'] ?? []) as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $revisionMap[$raw['id']] = \TinyTickets\Support\Ids::new('drev');
            }
        }
        $drawerFileMap = [];
        foreach (($sections['drawerFiles'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $sha = is_string($raw['sha256'] ?? null) ? $raw['sha256'] : '';
            if ($sha !== '' && isset($validDrawerBlobs[$sha])) {
                $drawerFileMap[$raw['id']] = \TinyTickets\Support\Ids::new('drf');
            }
        }
        $maps['drawerRevision'] = $revisionMap;
        $maps['drawerFile'] = $drawerFileMap;
        $counts['drawerFiles'] = 0;
        foreach (($sections['drawerFiles'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($drawerFileMap[$raw['id']])) {
                continue;
            }
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            if ($mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $drawerFileMap[$raw['id']];
            $raw['tenantId'] = $realTarget;
            $raw['drawerId'] = $mappedDrawer;
            $raw['nodeId'] = $this->mapId($raw['nodeId'] ?? null, $nodeMap);
            $raw['uploadedById'] = $this->mapId($raw['uploadedById'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['uploadedByName'] = (string) ($raw['uploadedByName'] ?? $ctxAuth->user->name);
            $counts['drawerFiles']++;
            if (!$dry) {
                $app->drawersRepo->saveFile(\TinyTickets\Dto\DrawerFileDTO::fromArray($raw));
            }
        }
        $counts['drawerConnectors'] = 0;
        if (is_array($sections['drawerConnectors'] ?? null) && $sections['drawerConnectors'] !== []) {
            $counts['drawerConnectors'] = $app->drawerConnectors->importConnectors(
                array_values(array_filter($sections['drawerConnectors'], 'is_array')),
                $realTarget,
                $userMap,
                $connectorMap,
                $dry
            );
        }
        $counts['drawerRevisions'] = 0;
        foreach (($sections['drawerRevisions'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($revisionMap[$raw['id']])) {
                continue;
            }
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            $mappedNode = $this->mapId($raw['nodeId'] ?? null, $nodeMap);
            if ($mappedDrawer === null || $mappedNode === null) {
                continue;
            }
            $raw['id'] = $revisionMap[$raw['id']];
            $raw['tenantId'] = $realTarget;
            $raw['drawerId'] = $mappedDrawer;
            $raw['nodeId'] = $mappedNode;
            $raw['parentRevisionId'] = $this->mapId($raw['parentRevisionId'] ?? null, $revisionMap);
            $raw['authorId'] = $this->mapId($raw['authorId'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['authorName'] = (string) ($raw['authorName'] ?? $ctxAuth->user->name);
            $markdown = (string) ($raw['markdown'] ?? '');
            $raw['markdown'] = preg_replace_callback('/drawer-file:\/\/([a-zA-Z0-9_]+)/', static function (array $m) use ($drawerFileMap): string {
                return 'drawer-file://' . ($drawerFileMap[$m[1]] ?? $m[1]);
            }, $markdown) ?? $markdown;
            $raw['markdown'] = \TinyTickets\Support\DrawioRenderer::rewriteEmbedFileIds((string) $raw['markdown'], $drawerFileMap);
            $raw['markdown'] = DrawerConnectorService::rewriteConnectorIds((string) $raw['markdown'], $connectorMap);
            $attachments = [];
            foreach ((is_array($raw['attachments'] ?? null) ? $raw['attachments'] : []) as $attachment) {
                if (!is_array($attachment)) {
                    continue;
                }
                $oldAttachmentId = (string) ($attachment['id'] ?? '');
                if (isset($drawerFileMap[$oldAttachmentId])) {
                    $attachment['id'] = $drawerFileMap[$oldAttachmentId];
                    $attachments[] = $attachment;
                }
            }
            usort($attachments, static fn (array $a, array $b): int => strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
            $raw['attachments'] = $attachments;
            $snapshots = [];
            foreach ((is_array($raw['connectorSnapshots'] ?? null) ? $raw['connectorSnapshots'] : []) as $snapshot) {
                if (!is_array($snapshot)) {
                    continue;
                }
                $snapshot['connectorId'] = $this->mapId($snapshot['connectorId'] ?? null, $connectorMap) ?? ($snapshot['connectorId'] ?? null);
                $snapshots[] = $snapshot;
            }
            $raw['connectorSnapshots'] = $snapshots;
            $title = (string) ($raw['title'] ?? '');
            $raw['hash'] = \TinyTickets\Support\DrawerManifestVerifier::revisionHash($title, (string) $raw['markdown'], $attachments, $snapshots);
            $workflow = [];
            foreach ((is_array($raw['workflow'] ?? null) ? $raw['workflow'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['byId'] = $this->mapId($event['byId'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $workflow[] = $event;
            }
            $raw['workflow'] = $workflow;
            $counts['drawerRevisions']++;
            if (!$dry) {
                $app->drawersRepo->saveRevision(\TinyTickets\Dto\DrawerRevisionDTO::fromArray($raw));
            }
        }
        $counts['drawerNodes'] = 0;
        foreach (($sections['drawerNodes'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($nodeMap[$raw['id']])) {
                continue;
            }
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            if ($mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $nodeMap[$raw['id']];
            $raw['tenantId'] = $realTarget;
            $raw['drawerId'] = $mappedDrawer;
            $raw['parentId'] = $this->mapId($raw['parentId'] ?? null, $nodeMap);
            $raw['currentRevisionId'] = $this->mapId($raw['currentRevisionId'] ?? null, $revisionMap);
            $raw['publishedRevisionId'] = $this->mapId($raw['publishedRevisionId'] ?? null, $revisionMap);
            $raw['currentFileId'] = $this->mapId($raw['currentFileId'] ?? null, $drawerFileMap);
            $raw['createdBy'] = $this->mapId($raw['createdBy'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $nodeAccess = [];
            foreach ((is_array($raw['access'] ?? null) ? $raw['access'] : []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $type = (string) ($entry['principalType'] ?? '');
                $principalId = (string) ($entry['principalId'] ?? '');
                $role = (string) ($entry['role'] ?? '');
                if ($type === 'user') {
                    $principalId = $this->mapId($principalId, $userMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer node ACL entry for a user that was not imported into the target tenant (node %s).', (string) ($raw['title'] ?? ''));
                        continue;
                    }
                } elseif ($type === 'group') {
                    $principalId = $this->mapId($principalId, $groupMap) ?? '';
                    if ($principalId === '') {
                        $warnings[] = sprintf('Skipped drawer node ACL entry for a support group that was not imported into the target tenant (node %s).', (string) ($raw['title'] ?? ''));
                        continue;
                    }
                } elseif ($type !== 'directory_group') {
                    continue;
                }
                if ($principalId === '' || $role === '') {
                    continue;
                }
                $nodeAccess[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            }
            $raw['access'] = $nodeAccess;
            $raw['inheritAccess'] = !array_key_exists('inheritAccess', $raw) || (bool) $raw['inheritAccess'];
            $counts['drawerNodes']++;
            if (!$dry) {
                $app->drawersRepo->saveNode(\TinyTickets\Dto\DrawerNodeDTO::fromArray($raw));
            }
        }
        $counts['drawerComments'] = 0;
        if (is_array($sections['drawerComments'] ?? null) && $sections['drawerComments'] !== []) {
            $counts['drawerComments'] = $app->drawerService->importComments(
                array_values(array_filter($sections['drawerComments'], 'is_array')),
                $realTarget,
                $drawerMap,
                $nodeMap,
                $revisionMap,
                $userMap,
                $dry
            );
        }
        $counts['drawerManifests'] = 0;
        if (is_array($sections['drawerManifests'] ?? null) && $sections['drawerManifests'] !== []) {
            $counts['drawerManifests'] = $app->drawerService->importManifests(
                array_values(array_filter($sections['drawerManifests'], 'is_array')),
                $realTarget,
                $drawerMap,
                $nodeMap,
                $revisionMap,
                $userMap,
                $dry,
                $warnings
            );
        }
    }

    public function transferObjectMaps(\TinyTickets\Services\AppTransferContext $ctx): array
    {
        $maps = $ctx->maps;
        return [
            'doc_drawer:drawer' => $maps['drawer'] ?? [],
            'drawer' => $maps['drawer'] ?? [],
            'doc_drawer:node' => $maps['drawerNode'] ?? [],
            'drawer_node' => $maps['drawerNode'] ?? [],
        ];
    }

}
