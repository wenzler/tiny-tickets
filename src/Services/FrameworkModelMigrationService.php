<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use Throwable;
use TinyTickets\Apps\AppRuntimeRegistry;
use TinyTickets\Contracts\FrameworkMigrationContributorInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Model\FrameworkMigrationDefinition;
use TinyTickets\Model\FrameworkOwnershipMigrationDefinition;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Offline migration tooling for framework persisted formats (#140).
 *
 * Rewrites existing installations to the current framework generation:
 * canonical user role assignments + derived roles and migrated token
 * abilities, directory/OIDC role mappings, team hierarchy metadata and
 * declared ownership/team fields. Validation runs before any write; write
 * failures roll back already-applied documents. Runtime repositories read only
 * the current generation.
 */
final class FrameworkModelMigrationService
{
    private const ROLE_SCOPE_REQUIRES_ID = [
        RoleAssignmentDTO::SCOPE_QUEUE,
        RoleAssignmentDTO::SCOPE_CI,
        RoleAssignmentDTO::SCOPE_PROJECT,
        RoleAssignmentDTO::SCOPE_DRAWER,
        RoleAssignmentDTO::SCOPE_TEAM,
        RoleAssignmentDTO::SCOPE_ADMIN_AREA,
    ];

    /** @var array<string,string[]> */
    private array $roleMappings = [];
    /** @var array<string,string> */
    private array $permissionMappings = [];
    /** @var array<string,FrameworkOwnershipMigrationDefinition> */
    private array $ownershipDocuments = [];
    /** @var array<string,true> */
    private array $validRoleIds = [];
    /** @var array<string,true> */
    private array $assignableRoleIds = [];
    /** @var array<string,true> */
    private array $platformScopedRoleIds = [];
    /** @var array<string,true> */
    private array $permissionIds = [];
    /** @var array<string,true> */
    private array $delegatedAreaIds = [];
    /** @var string[] */
    private array $teamKindsBase = [];
    private ItsmConfig $itsm;

    /** @param string[] $extraRoleIds */
    public function __construct(?ItsmConfig $itsm = null, ?AppRuntimeRegistry $runtime = null, array $extraRoleIds = [])
    {
        $this->itsm = $itsm ?? ItsmConfig::fromDirectory(dirname(__DIR__, 2) . '/config/itsm');
        $coreRaw = $this->itsm->get('frameworkMigrations', []);
        $coreDefinition = FrameworkMigrationDefinition::fromArray(is_array($coreRaw) ? $coreRaw : [], 'config/itsm/framework-migrations.json');
        $this->mergeDefinition($coreDefinition, false);

        $providerSeen = [];
        if ($runtime !== null) {
            foreach ($runtime->all() as $provider) {
                if (!$provider instanceof FrameworkMigrationContributorInterface) {
                    continue;
                }
                $raw = $provider->frameworkMigration();
                $definition = $raw instanceof FrameworkMigrationDefinition
                    ? $raw
                    : FrameworkMigrationDefinition::fromArray(is_array($raw) ? $raw : [], get_class($provider));
                $this->mergeDefinition($definition, true, $providerSeen);
            }
        }

        foreach ($this->itsm->roleIds() as $roleId) {
            $this->validRoleIds[$roleId] = true;
            if (!in_array($roleId, [Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN], true)) {
                $this->assignableRoleIds[$roleId] = true;
            }
        }
        foreach ($extraRoleIds as $roleId) {
            $roleId = trim((string) $roleId);
            if ($roleId === '') {
                continue;
            }
            $this->validRoleIds[$roleId] = true;
            if (!in_array($roleId, [Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN], true)) {
                $this->assignableRoleIds[$roleId] = true;
            }
        }
        foreach ($this->itsm->platformScopedRoleIds() as $roleId) {
            $this->platformScopedRoleIds[$roleId] = true;
        }
        if ($runtime !== null) {
            foreach ($runtime->all() as $provider) {
                if (!$provider instanceof \TinyTickets\Contracts\AppModelContributorInterface) {
                    continue;
                }
                $descriptor = $provider->appModel();
                $packs = $descriptor instanceof \TinyTickets\Model\AppModelDefinition ? $descriptor->rolePacks : (is_array($descriptor) ? ($descriptor['rolePacks'] ?? []) : []);
                foreach (is_array($packs) ? $packs : [] as $pack) {
                    $roles = $pack instanceof \TinyTickets\Model\RolePackDefinition ? $pack->roles : (is_array($pack) && is_array($pack['roles'] ?? null) ? $pack['roles'] : []);
                    foreach (is_array($roles) ? $roles : [] as $role) {
                        if ($role instanceof \TinyTickets\Model\RoleDefinition) {
                            $roleId = $role->id;
                            $meta = $role->metadata;
                            $scopes = $role->allowedScopes;
                            $capabilities = $role->capabilities;
                        } elseif (is_array($role)) {
                            $roleId = (string) ($role['id'] ?? '');
                            $meta = is_array($role['metadata'] ?? null) ? $role['metadata'] : [];
                            $scopes = is_array($role['allowedScopes'] ?? null) ? $role['allowedScopes'] : [];
                            $capabilities = is_array($role['capabilities'] ?? null) ? $role['capabilities'] : [];
                        } else {
                            continue;
                        }
                        foreach ($capabilities as $ability) {
                            if (is_string($ability) && trim($ability) !== '') {
                                $this->permissionIds[trim($ability)] = true;
                            }
                        }
                        if ($roleId !== '') {
                            $this->validRoleIds[$roleId] = true;
                            if (($meta['assignable'] ?? true) === false) {
                                unset($this->assignableRoleIds[$roleId]);
                            } elseif (!in_array($roleId, [Roles::MASTER, Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN], true)) {
                                $this->assignableRoleIds[$roleId] = true;
                            }
                            if ((($meta['assignable'] ?? true) !== false)
                                && ((($meta['platformScoped'] ?? false) === true) || in_array('platform', $scopes, true))) {
                                $this->platformScopedRoleIds[$roleId] = true;
                            }
                        }
                    }
                }
            }
        }
        foreach (is_array($this->itsm->get('permissions', [])) ? $this->itsm->get('permissions', []) : [] as $abilities) {
            foreach (is_array($abilities) ? $abilities : [] as $ability) {
                if (is_string($ability) && trim($ability) !== '' && $ability !== '*') {
                    $this->permissionIds[trim($ability)] = true;
                }
            }
        }
        $delegated = $this->itsm->get('delegatedAdministration', []);
        foreach (is_array($delegated['areas'] ?? null) ? $delegated['areas'] : [] as $area) {
            if (is_array($area) && is_string($area['id'] ?? null) && trim($area['id']) !== '') {
                $this->delegatedAreaIds[trim($area['id'])] = true;
            }
        }
        $lists = $this->itsm->get('optionLists', []);
        foreach (is_array($lists['team_kinds']['base'] ?? null) ? $lists['team_kinds']['base'] : [] as $entry) {
            if (is_array($entry) && is_string($entry['id'] ?? null) && trim($entry['id']) !== '') {
                $this->teamKindsBase[] = trim($entry['id']);
            }
        }
    }

    /** @return array<string,mixed> */
    public function migrate(StorageInterface $store, bool $dryRun = false, ?array $tenantIds = null): array
    {
        $summary = [
            'schema' => 'tiny-tickets-framework-migration-summary-v1',
            'schemaVersion' => 1,
            'dryRun' => $dryRun,
            'applied' => !$dryRun,
            'changed' => false,
            'tenantsScanned' => 0,
            'documentsScanned' => 0,
            'documentsChanged' => 0,
            'usersScanned' => 0,
            'usersChanged' => 0,
            'assignmentsMapped' => 0,
            'assignmentsExpanded' => 0,
            'assignmentsNormalized' => 0,
            'configuredRolesMapped' => 0,
            'tokenAbilitiesMapped' => 0,
            'directoriesChanged' => 0,
            'authConfigsChanged' => 0,
            'groupsScanned' => 0,
            'groupsChanged' => 0,
            'ownershipDocumentsScanned' => 0,
            'ownershipRecordsChanged' => 0,
            'ownershipFieldsNormalized' => 0,
        ];
        $errors = [];
        $writes = [];

        $allTenantIds = $this->resolveTenantIds($store);
        $tenantSet = array_fill_keys($allTenantIds, true);
        $filter = null;
        if ($tenantIds !== null) {
            $filter = [];
            foreach ($tenantIds as $tenantId) {
                $tenantId = trim((string) $tenantId);
                if ($tenantId === '' || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
                    $errors[] = 'Invalid tenant id filter: ' . $tenantId;
                } elseif (!isset($tenantSet[$tenantId])) {
                    $errors[] = 'Tenant id filter does not reference an existing tenant: ' . $tenantId;
                } else {
                    $filter[$tenantId] = true;
                }
            }
        }
        $targetTenantIds = $filter === null ? $allTenantIds : array_values(array_keys($filter));
        $summary['tenantsScanned'] = count($targetTenantIds);

        // Index all tenant documents needed for reference validation.
        $teamKindsByTenant = [];
        $groupsByTenant = [];
        $groupTenantLookup = [];
        $groupDocState = [];
        foreach ($allTenantIds as $tenantId) {
            if (!$store->tenantFileExists($tenantId, 'groups.json')) {
                continue;
            }
            $doc = $store->readTenant($tenantId, 'groups.json', ['version' => 1, 'items' => []]);
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $item) {
                if (is_array($item) && is_string($item['id'] ?? null) && trim($item['id']) !== '') {
                    $groupTenantLookup[trim($item['id'])][] = $tenantId;
                }
            }
        }
        foreach ($targetTenantIds as $tenantId) {
            $teamKindsByTenant[$tenantId] = $this->teamKindsFor($store, $tenantId);
            $groupDocState[$tenantId] = $this->prepareGroupsForTenant(
                $store,
                $tenantId,
                $teamKindsByTenant[$tenantId],
                $summary,
                $errors
            );
            $groupsByTenant[$tenantId] = $groupDocState[$tenantId]['groups'];
        }

        // Users and groups reference each other; load raw users first for indexes.
        $secretsDoc = $store->read('secrets.json', ['version' => 1, 'app' => [], 'users' => []]);
        $usersRaw = $secretsDoc['users'] ?? [];
        if (!is_array($usersRaw)) {
            $errors[] = 'secrets.json users must be a list.';
            $usersRaw = [];
        }
        $allUsersById = [];
        $userTenantLookup = [];
        foreach ($usersRaw as $index => $rawUser) {
            if (!is_array($rawUser)) {
                $errors[] = 'secrets.json users[' . $index . '] is not an object.';
                continue;
            }
            $userId = trim((string) ($rawUser['id'] ?? ''));
            if ($userId === '') {
                $errors[] = 'secrets.json users[' . $index . '] is missing an id.';
                continue;
            }
            if (isset($allUsersById[$userId])) {
                $errors[] = 'Duplicate user id in secrets.json: ' . $userId;
                continue;
            }
            $userTenant = isset($rawUser['tenantId']) && is_string($rawUser['tenantId']) && trim($rawUser['tenantId']) !== ''
                ? trim($rawUser['tenantId'])
                : null;
            $allUsersById[$userId] = $rawUser;
            $userTenantLookup[$userId] = $userTenant;
        }

        $this->validateGroups($targetTenantIds, $groupsByTenant, $groupTenantLookup, $allUsersById, $userTenantLookup, $errors);
        // Finalize group document writes after validation/backfill flags.
        foreach ($targetTenantIds as $tenantId) {
            $state = $groupDocState[$tenantId];
            if (!$state['exists']) {
                continue;
            }
            $summary['documentsScanned']++;
            if ($state['changed']) {
                $summary['groupsChanged']++;
                $writes[] = [
                    'type' => 'tenant',
                    'tenantId' => $tenantId,
                    'file' => 'groups.json',
                    'default' => ['version' => 1, 'items' => []],
                    'doc' => $state['doc'],
                    'original' => $state['original'],
                    'restrict' => false,
                ];
            }
        }

        // Normalize users/secrets.json.
        $tenantDocumentIds = [];
        $usersChanged = false;
        foreach ($usersRaw as $index => $rawUser) {
            if (!is_array($rawUser)) {
                continue;
            }
            $userId = trim((string) ($rawUser['id'] ?? ''));
            if ($userId === '' || ($allUsersById[$userId] ?? null) !== $rawUser) {
                continue;
            }
            $rawTenant = isset($rawUser['tenantId']) && is_string($rawUser['tenantId']) && trim($rawUser['tenantId']) !== ''
                ? trim($rawUser['tenantId'])
                : null;
            if ($filter !== null && ($rawTenant === null || !isset($filter[$rawTenant]))) {
                continue;
            }
            $summary['usersScanned']++;
            $row = $rawUser;
            $context = 'user ' . $userId;
            $updated = $this->normalizeUser(
                $store,
                $row,
                $allTenantIds,
                $tenantSet,
                $allUsersById,
                $userTenantLookup,
                $groupTenantLookup,
                $tenantDocumentIds,
                $summary,
                $errors,
                $context
            );
            if ($updated !== $rawUser) {
                $usersRaw[$index] = $updated;
                $usersChanged = true;
                $summary['usersChanged']++;
            }
        }
        if ($secretsDoc !== ['version' => 1, 'app' => [], 'users' => []] || $usersRaw !== []) {
            $summary['documentsScanned']++;
        }
        if ($usersChanged) {
            $doc = $secretsDoc;
            $doc['users'] = array_values($usersRaw);
            $writes[] = [
                'type' => 'global',
                'file' => 'secrets.json',
                'default' => ['version' => 1, 'app' => [], 'users' => []],
                'doc' => $doc,
                'original' => $secretsDoc,
                'restrict' => true,
            ];
        }

        // Tenant directory/auth role mappings.
        foreach ($targetTenantIds as $tenantId) {
            $this->planDirectoryMigration($store, $tenantId, $summary, $errors, $writes);
            $this->planAuthConfigMigration($store, $tenantId, $summary, $errors, $writes);
        }

        // Declarative ownership/team field conversions.
        $this->planOwnershipMigrations(
            $store,
            $targetTenantIds,
            $allTenantIds,
            $allUsersById,
            $userTenantLookup,
            $groupTenantLookup,
            $summary,
            $errors,
            $writes
        );

        if ($errors !== []) {
            throw new RuntimeException("Framework model migration validation failed:\n- " . implode("\n- ", array_values(array_unique($errors))));
        }

        $summary['documentsChanged'] = count($writes);
        $summary['changed'] = $writes !== [];
        if ($dryRun || $writes === []) {
            return $summary;
        }
        if ($store->isReadOnly()) {
            throw new RuntimeException('The data store is read-only; framework model migration requires a writable store.');
        }

        $applied = [];
        try {
            foreach ($writes as $write) {
                $this->writeDocument($store, $write);
                $applied[] = $write;
            }
        } catch (Throwable $error) {
            $rollbackErrors = [];
            foreach (array_reverse($applied) as $write) {
                try {
                    $this->writeDocument($store, [
                        'type' => $write['type'],
                        'tenantId' => $write['tenantId'] ?? null,
                        'file' => $write['file'],
                        'default' => $write['default'],
                        'doc' => $write['original'],
                        'original' => $write['doc'],
                        'restrict' => $write['restrict'],
                    ]);
                } catch (Throwable $rollbackError) {
                    $rollbackErrors[] = $this->writeLabel($write) . ': ' . $rollbackError->getMessage();
                }
            }
            $message = 'Framework model migration failed while writing ' . $this->writeLabel($write) . ': ' . $error->getMessage();
            $message .= $rollbackErrors === []
                ? '; all applied documents were rolled back.'
                : '; rollback incomplete (' . implode('; ', $rollbackErrors) . ').';
            throw new RuntimeException($message, 0, $error);
        }
        return $summary;
    }

    /** @param array<string,true> $providerSeen */
    private function mergeDefinition(FrameworkMigrationDefinition $definition, bool $fromProvider, array &$providerSeen = []): void
    {
        foreach ($definition->roleMappings as $legacy => $targets) {
            $targets = $this->normaliseTargetList($targets);
            if (isset($this->roleMappings[$legacy]) && $this->roleMappings[$legacy] !== $targets) {
                if ($fromProvider && isset($providerSeen['role:' . $legacy])) {
                    throw new RuntimeException('Conflicting framework role migration for "' . $legacy . '" in ' . $definition->source);
                }
                if ($fromProvider) {
                    $this->roleMappings[$legacy] = $targets;
                }
                continue;
            }
            if (!isset($this->roleMappings[$legacy])) {
                $this->roleMappings[$legacy] = $targets;
            }
            if ($fromProvider) {
                $providerSeen['role:' . $legacy] = true;
            }
        }
        foreach ($definition->permissionMappings as $legacy => $target) {
            if (isset($this->permissionMappings[$legacy]) && $this->permissionMappings[$legacy] !== $target) {
                if ($fromProvider && isset($providerSeen['perm:' . $legacy])) {
                    throw new RuntimeException('Conflicting framework permission migration for "' . $legacy . '" in ' . $definition->source);
                }
                if ($fromProvider) {
                    $this->permissionMappings[$legacy] = $target;
                }
                continue;
            }
            if (!isset($this->permissionMappings[$legacy])) {
                $this->permissionMappings[$legacy] = $target;
            }
            if ($fromProvider) {
                $providerSeen['perm:' . $legacy] = true;
            }
        }
        foreach ($definition->ownershipDocuments as $document) {
            $key = $document->scope . '|' . $document->file;
            if (isset($this->ownershipDocuments[$key])) {
                if ($fromProvider && isset($providerSeen['doc:' . $key])) {
                    throw new RuntimeException('Duplicate framework ownership migration declaration for ' . $document->file . ' in ' . $definition->source);
                }
                if ($fromProvider) {
                    $this->ownershipDocuments[$key] = $document;
                }
                continue;
            }
            $this->ownershipDocuments[$key] = $document;
            if ($fromProvider) {
                $providerSeen['doc:' . $key] = true;
            }
        }
    }

    /** @return string[] */
    private function normaliseTargetList(string|array $targets): array
    {
        $list = is_array($targets) ? $targets : [$targets];
        $out = [];
        foreach ($list as $target) {
            $target = trim((string) $target);
            if ($target !== '' && !in_array($target, $out, true)) {
                $out[] = $target;
            }
        }
        return $out;
    }

    /** @return string[] */
    private function resolveTenantIds(StorageInterface $store): array
    {
        $ids = [];
        foreach ($store->tenantIds() as $tenantId) {
            $tenantId = trim((string) $tenantId);
            if ($tenantId !== '' && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) === 1) {
                $ids[$tenantId] = true;
            }
        }
        $tenantsDoc = $store->read('tenants.json', ['version' => 1, 'items' => []]);
        foreach (is_array($tenantsDoc['items'] ?? null) ? $tenantsDoc['items'] : [] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $id = trim($item['id']);
                if ($id !== '' && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) === 1) {
                    $ids[$id] = true;
                }
            }
        }
        $out = array_keys($ids);
        sort($out, SORT_STRING);
        return $out;
    }

    /** @return array<string,true> */
    private function teamKindsFor(StorageInterface $store, string $tenantId): array
    {
        $kinds = array_fill_keys($this->teamKindsBase, true);
        if ($store->tenantFileExists($tenantId, 'tenant_value_lists.json')) {
            $doc = $store->readTenant($tenantId, 'tenant_value_lists.json', ['version' => 1, 'items' => []]);
            foreach (is_array($doc['items'] ?? null) ? $doc['items'] : [] as $item) {
                if (is_array($item)
                    && ($item['listKey'] ?? null) === 'team_kinds'
                    && (($item['tenantId'] ?? null) === $tenantId || !isset($item['tenantId']))
                    && is_string($item['id'] ?? null)
                    && trim($item['id']) !== '') {
                    $kinds[trim($item['id'])] = true;
                }
            }
        }
        return $kinds;
    }

    /**
     * @param array<string,true> $teamKinds
     * @param array<string,mixed> $summary
     * @param string[] $errors
     * @return array{exists:bool,changed:bool,original:array<string,mixed>,doc:array<string,mixed>,groups:array<string,array<string,mixed>>}
     */
    private function prepareGroupsForTenant(
        StorageInterface $store,
        string $tenantId,
        array $teamKinds,
        array &$summary,
        array &$errors
    ): array {
        $exists = $store->tenantFileExists($tenantId, 'groups.json');
        $default = ['version' => 1, 'items' => []];
        if (!$exists) {
            return ['exists' => false, 'changed' => false, 'original' => $default, 'doc' => $default, 'groups' => []];
        }
        $original = $store->readTenant($tenantId, 'groups.json', $default);
        $doc = $original;
        $items = $doc['items'] ?? [];
        if (!is_array($items)) {
            $errors[] = 'Tenant ' . $tenantId . ' groups.json items must be a list.';
            $items = [];
        }
        $changed = false;
        $groups = [];
        foreach ($items as $index => $rawGroup) {
            if (!is_array($rawGroup)) {
                $errors[] = 'Tenant ' . $tenantId . ' groups[' . $index . '] is not an object.';
                continue;
            }
            $groupId = trim((string) ($rawGroup['id'] ?? ''));
            if ($groupId === '') {
                $errors[] = 'Tenant ' . $tenantId . ' groups[' . $index . '] is missing an id.';
                continue;
            }
            if (isset($groups[$groupId])) {
                $errors[] = 'Tenant ' . $tenantId . ' has duplicate group id ' . $groupId . '.';
                continue;
            }
            $summary['groupsScanned']++;
            $row = $rawGroup;
            $rowChanged = false;
            if (!isset($row['tenantId']) || trim((string) $row['tenantId']) === '') {
                $row['tenantId'] = $tenantId;
                $rowChanged = true;
            } elseif ((string) $row['tenantId'] !== $tenantId) {
                $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' has a cross-tenant tenantId.';
            }
            $kind = isset($row['kind']) && is_string($row['kind']) ? strtolower(trim($row['kind'])) : '';
            if ($kind === '') {
                $kind = 'team';
            }
            if (!isset($row['kind']) || $row['kind'] !== $kind) {
                $row['kind'] = $kind;
                $rowChanged = true;
            }
            if (!isset($teamKinds[$kind])) {
                $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' has unknown kind "' . $kind . '".';
            }
            if (!array_key_exists('parentId', $row)) {
                $row['parentId'] = null;
                $rowChanged = true;
            } elseif ($row['parentId'] !== null) {
                if (!is_string($row['parentId'])) {
                    $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' parentId must be a string or null.';
                } else {
                    $parent = trim($row['parentId']);
                    $parent = $parent === '' ? null : $parent;
                    if ($parent !== $row['parentId']) {
                        $row['parentId'] = $parent;
                        $rowChanged = true;
                    }
                }
            }
            foreach (['managerIds', 'deputyIds'] as $listField) {
                if (!array_key_exists($listField, $row)) {
                    $row[$listField] = [];
                    $rowChanged = true;
                    continue;
                }
                $raw = $row[$listField];
                if (!is_array($raw)) {
                    $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' ' . $listField . ' must be a list.';
                    continue;
                }
                $normalized = [];
                foreach ($raw as $value) {
                    if (!is_string($value) && !is_int($value)) {
                        $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' ' . $listField . ' contains an invalid id.';
                        continue;
                    }
                    $value = trim((string) $value);
                    if ($value !== '' && !in_array($value, $normalized, true)) {
                        $normalized[] = $value;
                    }
                }
                if ($normalized !== $raw) {
                    $row[$listField] = $normalized;
                    $rowChanged = true;
                }
            }
            if ($rowChanged) {
                $items[$index] = $row;
                $changed = true;
            }
            $groups[$groupId] = $row;
        }
        if ($changed) {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $doc['items'] = array_values($items);
        }
        return [
            'exists' => true,
            'changed' => $changed,
            'original' => $original,
            'doc' => $doc,
            'groups' => $groups,
        ];
    }

    /**
     * @param string[] $targetTenantIds
     * @param array<string,array<string,array<string,mixed>>> $groupsByTenant
     * @param array<string,string[]> $groupTenantLookup
     * @param array<string,array<string,mixed>> $allUsersById
     * @param array<string,?string> $userTenantLookup
     * @param string[] $errors
     */
    private function validateGroups(
        array $targetTenantIds,
        array $groupsByTenant,
        array $groupTenantLookup,
        array $allUsersById,
        array $userTenantLookup,
        array &$errors
    ): void {
        foreach ($targetTenantIds as $tenantId) {
            $groups = $groupsByTenant[$tenantId] ?? [];
            foreach ($groups as $groupId => $group) {
                $parentId = $group['parentId'] ?? null;
                if (is_string($parentId) && $parentId !== '') {
                    if ($parentId === $groupId) {
                        $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' cannot be its own parent.';
                    } elseif (isset($groups[$parentId])) {
                        if (($groups[$parentId]['active'] ?? true) === false) {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' has an inactive parent ' . $parentId . '.';
                        }
                        $seen = [$groupId => true];
                        $cursor = $parentId;
                        while ($cursor !== null && isset($groups[$cursor])) {
                            if (isset($seen[$cursor])) {
                                $errors[] = 'Tenant ' . $tenantId . ' group hierarchy contains a cycle at ' . $cursor . '.';
                                break;
                            }
                            $seen[$cursor] = true;
                            $cursor = $groups[$cursor]['parentId'] ?? null;
                        }
                    } else {
                        $owners = $groupTenantLookup[$parentId] ?? [];
                        if ($owners !== []) {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' references cross-tenant parent ' . $parentId . '.';
                        } else {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' references missing parent ' . $parentId . '.';
                        }
                    }
                }
                $managers = is_array($group['managerIds'] ?? null) ? $group['managerIds'] : [];
                $deputies = is_array($group['deputyIds'] ?? null) ? $group['deputyIds'] : [];
                foreach (['managerIds' => $managers, 'deputyIds' => $deputies] as $field => $ids) {
                    foreach ($ids as $userId) {
                        if (!isset($allUsersById[$userId])) {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' ' . $field . ' references missing user ' . $userId . '.';
                            continue;
                        }
                        $userTenant = $userTenantLookup[$userId] ?? null;
                        if ($userTenant !== $tenantId) {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' ' . $field . ' references cross-tenant user ' . $userId . '.';
                            continue;
                        }
                        $user = $allUsersById[$userId];
                        if (($user['active'] ?? true) !== true) {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' ' . $field . ' references inactive user ' . $userId . '.';
                        }
                        if (($user['accountType'] ?? 'person') === 'service' || !empty($user['apiOnly'])) {
                            $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' ' . $field . ' references service account ' . $userId . '.';
                        }
                    }
                }
                foreach (array_intersect($managers, $deputies) as $overlap) {
                    $errors[] = 'Tenant ' . $tenantId . ' group ' . $groupId . ' lists user ' . $overlap . ' as both manager and deputy.';
                }
            }
        }
    }

    /**
     * @param string[] $allTenantIds
     * @param array<string,true> $tenantSet
     * @param array<string,array<string,mixed>> $allUsersById
     * @param array<string,?string> $userTenantLookup
     * @param array<string,string[]> $groupTenantLookup
     * @param array<string,array<string,true>> $tenantDocumentIds
     * @param array<string,mixed> $summary
     * @param string[] $errors
     * @return array<string,mixed>
     */
    private function normalizeUser(
        StorageInterface $store,
        array $row,
        array $allTenantIds,
        array $tenantSet,
        array $allUsersById,
        array $userTenantLookup,
        array $groupTenantLookup,
        array &$tenantDocumentIds,
        array &$summary,
        array &$errors,
        string $context
    ): array {
        $inputRow = $row;
        $tenantId = isset($row['tenantId']) && is_string($row['tenantId']) && trim($row['tenantId']) !== ''
            ? trim($row['tenantId'])
            : null;
        if ($tenantId !== null && !isset($tenantSet[$tenantId])) {
            $errors[] = $context . ' references missing tenant ' . $tenantId . '.';
        }

        $rawSource = null;
        if (array_key_exists('assignments', $row)) {
            if (!is_array($row['assignments'])) {
                $errors[] = $context . ' assignments must be a list.';
            } elseif ($row['assignments'] !== []) {
                $rawSource = $row['assignments'];
            }
        }
        if ($rawSource === null) {
            if (is_array($row['roles'] ?? null) && $row['roles'] !== []) {
                $rawSource = [];
                foreach ($row['roles'] as $role) {
                    $rawSource[] = ['role' => (string) $role, 'scopeType' => RoleAssignmentDTO::SCOPE_TENANT, 'scopeId' => null];
                }
            } elseif (is_string($row['role'] ?? null) && trim($row['role']) !== '') {
                $rawSource = [['role' => $row['role'], 'scopeType' => RoleAssignmentDTO::SCOPE_TENANT, 'scopeId' => null]];
            }
        }
        if ($rawSource === null || $rawSource === []) {
            $errors[] = $context . ' has no role assignments.';
            $rawSource = [];
        }

        $assignments = [];
        $assignedKeys = [];
        foreach ($rawSource as $sourceIndex => $rawAssignment) {
            $legacyRole = '';
            $scopeType = RoleAssignmentDTO::SCOPE_TENANT;
            $scopeId = null;
            if (is_string($rawAssignment)) {
                $legacyRole = trim($rawAssignment);
            } elseif (is_array($rawAssignment)) {
                if (is_string($rawAssignment['role'] ?? null)) {
                    $legacyRole = trim($rawAssignment['role']);
                } elseif (is_string($rawAssignment['roleId'] ?? null)) {
                    $legacyRole = trim($rawAssignment['roleId']);
                }
                $scopeTypeRaw = $rawAssignment['scopeType'] ?? null;
                if (!is_string($scopeTypeRaw) && is_array($rawAssignment['scope'] ?? null) && is_string($rawAssignment['scope']['type'] ?? null)) {
                    $scopeTypeRaw = $rawAssignment['scope']['type'];
                }
                if (is_string($scopeTypeRaw) && trim($scopeTypeRaw) !== '') {
                    $scopeType = strtolower(trim($scopeTypeRaw));
                }
                $scopeIdRaw = $rawAssignment['scopeId'] ?? null;
                if ($scopeIdRaw === null && is_array($rawAssignment['scope'] ?? null)) {
                    $scopeIdRaw = $rawAssignment['scope']['id'] ?? null;
                }
                if (is_string($scopeIdRaw) && trim($scopeIdRaw) !== '') {
                    $scopeId = trim($scopeIdRaw);
                }
            }
            if ($legacyRole === '') {
                $errors[] = $context . ' assignments[' . $sourceIndex . '] is missing a role.';
                continue;
            }
            if (!in_array($scopeType, RoleAssignmentDTO::SCOPE_TYPES, true)) {
                $errors[] = $context . ' assignment for ' . $legacyRole . ' has unsupported scope "' . $scopeType . '".';
                continue;
            }
            [$targetRoles, $wasMapped] = $this->mapRoleTargets($legacyRole);
            if ($targetRoles === []) {
                $errors[] = $context . ' references unknown role "' . $legacyRole . '" with no declared migration mapping.';
                continue;
            }
            if ($wasMapped) {
                $summary['assignmentsMapped']++;
                if (count($targetRoles) > 1) {
                    $summary['assignmentsExpanded'] += count($targetRoles) - 1;
                }
            }
            foreach ($targetRoles as $targetRole) {
                if (!isset($this->validRoleIds[$targetRole])) {
                    $errors[] = $context . ' maps role "' . $legacyRole . '" to unknown role "' . $targetRole . '".';
                    continue;
                }
                $assignment = new RoleAssignmentDTO($targetRole, $scopeType, $scopeId);
                if (!in_array($assignment->scopeType, RoleAssignmentDTO::SCOPE_TYPES, true)) {
                    $errors[] = $context . ' assignment for ' . $targetRole . ' has unsupported scope "' . $scopeType . '".';
                    continue;
                }
                if ($assignment->scopeId === null && in_array($assignment->scopeType, self::ROLE_SCOPE_REQUIRES_ID, true)) {
                    $errors[] = $context . ' assignment for ' . $targetRole . ' at scope ' . $assignment->scopeType . ' requires a scopeId.';
                    continue;
                }
                $this->validateAssignmentReference(
                    $store,
                    $context,
                    $tenantId,
                    $assignment,
                    $allTenantIds,
                    $tenantSet,
                    $allUsersById,
                    $userTenantLookup,
                    $groupTenantLookup,
                    $tenantDocumentIds,
                    $errors
                );
                $key = $assignment->key();
                if (isset($assignedKeys[$key])) {
                    continue;
                }
                $assignedKeys[$key] = true;
                $assignments[] = $assignment;
            }
        }

        $hasMaster = false;
        $hasPlatformAdmin = false;
        foreach ($assignments as $assignment) {
            if ($assignment->role === Roles::MASTER) {
                $hasMaster = true;
            }
            if ($assignment->role === Roles::PLATFORM_ADMIN) {
                $hasPlatformAdmin = true;
            }
        }
        if ($hasMaster) {
            if (count($assignments) !== 1) {
                $errors[] = $context . ' combines the master administrator role with other assignments.';
            }
            $assignments = [new RoleAssignmentDTO(Roles::MASTER, RoleAssignmentDTO::SCOPE_GLOBAL, null)];
            $row['tenantId'] = null;
            $row['groupIds'] = [];
            $row['authSource'] = 'local';
            $row['externalId'] = null;
            $row['directoryId'] = null;
        } elseif ($hasPlatformAdmin) {
            foreach ($assignments as $assignment) {
                if (!in_array($assignment->role, [Roles::PLATFORM_ADMIN, Roles::TENANT_ADMIN], true)) {
                    $errors[] = $context . ' platform administrator account may only hold platform_administrator and tenant_administrator assignments.';
                }
            }
            $row['tenantId'] = null;
            $row['groupIds'] = [];
            $row['authSource'] = 'local';
            $row['externalId'] = null;
            $row['directoryId'] = null;
        } elseif ($tenantId === null) {
            $errors[] = $context . ' must be tenant-bound or hold a platform/master role.';
        }

        $groupIds = [];
        $rawGroupIds = $row['groupIds'] ?? [];
        if (!is_array($rawGroupIds)) {
            $errors[] = $context . ' groupIds must be a list.';
            $rawGroupIds = [];
        }
        if (!$hasMaster && !$hasPlatformAdmin) {
            foreach ($rawGroupIds as $groupId) {
                if (!is_string($groupId)) {
                    $errors[] = $context . ' groupIds contains an invalid id.';
                    continue;
                }
                $groupId = trim($groupId);
                if ($groupId === '' || in_array($groupId, $groupIds, true)) {
                    continue;
                }
                $groupIds[] = $groupId;
                $owners = $groupTenantLookup[$groupId] ?? [];
                if ($owners === []) {
                    $errors[] = $context . ' references missing group ' . $groupId . '.';
                } elseif ($tenantId === null || !in_array($tenantId, $owners, true)) {
                    $errors[] = $context . ' references cross-tenant group ' . $groupId . '.';
                }
            }
        } else {
            $groupIds = [];
        }
        $row['groupIds'] = $groupIds;

        foreach (['directoryRoleKeys'] as $roleKeyField) {
            if (!array_key_exists($roleKeyField, $row) || !is_array($row[$roleKeyField])) {
                continue;
            }
            $mappedKeys = [];
            foreach ($row[$roleKeyField] as $roleKey) {
                if (!is_string($roleKey) || trim($roleKey) === '') {
                    continue;
                }
                [$mappedRoles, $wasMapped] = $this->mapRoleTargets(trim($roleKey));
                if ($mappedRoles === []) {
                    $errors[] = $context . ' ' . $roleKeyField . ' references unknown role "' . $roleKey . '".';
                    continue;
                }
                if ($wasMapped) {
                    $summary['assignmentsMapped']++;
                    if (count($mappedRoles) > 1) {
                        $summary['assignmentsExpanded'] += count($mappedRoles) - 1;
                    }
                }
                foreach ($mappedRoles as $mappedRole) {
                    if (!isset($this->validRoleIds[$mappedRole])) {
                        $errors[] = $context . ' ' . $roleKeyField . ' maps to unknown role "' . $mappedRole . '".';
                        continue;
                    }
                    if (!in_array($mappedRole, $mappedKeys, true)) {
                        $mappedKeys[] = $mappedRole;
                    }
                }
            }
            if ($mappedKeys !== $row[$roleKeyField]) {
                $row[$roleKeyField] = $mappedKeys;
            }
        }

        if (array_key_exists('apiTokens', $row)) {
            if (!is_array($row['apiTokens'])) {
                $errors[] = $context . ' apiTokens must be a list.';
            } else {
                foreach ($row['apiTokens'] as $tokenIndex => $token) {
                    if (!is_array($token) || !array_key_exists('abilities', $token) || !is_array($token['abilities'])) {
                        continue;
                    }
                    $abilities = [];
                    foreach ($token['abilities'] as $ability) {
                        if (!is_string($ability) || trim($ability) === '') {
                            $errors[] = $context . ' apiTokens[' . $tokenIndex . '] has an invalid ability.';
                            continue;
                        }
                        $ability = trim($ability);
                        if ($ability !== '*' && isset($this->permissionMappings[$ability])) {
                            $ability = $this->permissionMappings[$ability];
                            $summary['tokenAbilitiesMapped']++;
                        }
                        if ($ability !== '*' && !isset($this->permissionIds[$ability])) {
                            $errors[] = $context . ' apiTokens[' . $tokenIndex . '] references unknown permission "' . $ability . '".';
                            continue;
                        }
                        if (!in_array($ability, $abilities, true)) {
                            $abilities[] = $ability;
                        }
                    }
                    if ($abilities !== $token['abilities']) {
                        $row['apiTokens'][$tokenIndex]['abilities'] = $abilities;
                    }
                }
            }
        }

        $assignmentArrays = array_map(static fn (RoleAssignmentDTO $assignment): array => $assignment->toArray(), $assignments);
        $derivedRoles = [];
        foreach ($assignments as $assignment) {
            if (!in_array($assignment->role, $derivedRoles, true)) {
                $derivedRoles[] = $assignment->role;
            }
        }
        $originalAssignments = is_array($inputRow['assignments'] ?? null) ? $inputRow['assignments'] : null;
        $originalRoles = is_array($inputRow['roles'] ?? null) ? $inputRow['roles'] : null;
        if ($originalAssignments !== $assignmentArrays || $originalRoles !== $derivedRoles || array_key_exists('role', $inputRow)) {
            $summary['assignmentsNormalized'] += count($assignmentArrays);
        }
        if (!array_key_exists('assignments', $row) || $row['assignments'] !== $assignmentArrays) {
            $row['assignments'] = $assignmentArrays;
        }
        if (!array_key_exists('roles', $row) || $row['roles'] !== $derivedRoles) {
            $row['roles'] = $derivedRoles;
        }
        if (array_key_exists('role', $row)) {
            unset($row['role']);
        }
        return $row;
    }

    /**
     * @param string[] $allTenantIds
     * @param array<string,true> $tenantSet
     * @param array<string,array<string,mixed>> $allUsersById
     * @param array<string,?string> $userTenantLookup
     * @param array<string,string[]> $groupTenantLookup
     * @param array<string,array<string,true>> $tenantDocumentIds
     * @param string[] $errors
     */
    private function validateAssignmentReference(
        StorageInterface $store,
        string $context,
        ?string $tenantId,
        RoleAssignmentDTO $assignment,
        array $allTenantIds,
        array $tenantSet,
        array $allUsersById,
        array $userTenantLookup,
        array $groupTenantLookup,
        array &$tenantDocumentIds,
        array &$errors
    ): void {
        if ($assignment->role === Roles::MASTER) {
            return;
        }
        if ($assignment->role === Roles::PLATFORM_ADMIN && $assignment->scopeType !== RoleAssignmentDTO::SCOPE_PLATFORM) {
            $errors[] = $context . ' platform_administrator must use platform scope.';
            return;
        }
        if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_GLOBAL) {
            $errors[] = $context . ' only core:master_administrator may use global scope.';
        }
        if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PLATFORM
            && $assignment->role !== Roles::PLATFORM_ADMIN
            && empty($this->platformScopedRoleIds[$assignment->role])) {
            $errors[] = $context . ' role ' . $assignment->role . ' is not allowed platform scope.';
        }
        if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ALL_TENANTS && $assignment->role !== Roles::TENANT_ADMIN) {
            $errors[] = $context . ' only core:tenant_administrator may use all_tenants scope.';
        }
        if ($assignment->role === 'core:delegated_admin' && $assignment->scopeType !== RoleAssignmentDTO::SCOPE_ADMIN_AREA) {
            $errors[] = $context . ' core:delegated_admin requires admin_area scope.';
        }
        if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_ADMIN_AREA) {
            if ($assignment->role !== 'core:delegated_admin') {
                $errors[] = $context . ' only core:delegated_admin may use admin_area scope.';
            } elseif ($assignment->scopeId === null || !isset($this->delegatedAreaIds[$assignment->scopeId])) {
                $errors[] = $context . ' references unknown delegated administration area ' . (string) $assignment->scopeId . '.';
            }
            return;
        }
        if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_TENANT) {
            if ($assignment->scopeId !== null && !isset($tenantSet[$assignment->scopeId])) {
                $errors[] = $context . ' references missing tenant ' . $assignment->scopeId . '.';
            }
            return;
        }
        if (!in_array($assignment->scopeType, [RoleAssignmentDTO::SCOPE_QUEUE, RoleAssignmentDTO::SCOPE_TEAM, RoleAssignmentDTO::SCOPE_CI, RoleAssignmentDTO::SCOPE_PROJECT, RoleAssignmentDTO::SCOPE_DRAWER], true)) {
            return;
        }
        $scopeId = (string) ($assignment->scopeId ?? '');
        if ($tenantId === null) {
            $errors[] = $context . ' ' . $assignment->scopeType . ' scope requires a tenant-bound user.';
            return;
        }
        if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_QUEUE || $assignment->scopeType === RoleAssignmentDTO::SCOPE_TEAM) {
            $owners = $groupTenantLookup[$scopeId] ?? [];
            if ($owners === []) {
                $errors[] = $context . ' references missing group ' . $scopeId . ' in ' . $assignment->scopeType . ' scope.';
            } elseif (!in_array($tenantId, $owners, true)) {
                $errors[] = $context . ' references cross-tenant group ' . $scopeId . ' in ' . $assignment->scopeType . ' scope.';
            }
            return;
        }
        $file = match ($assignment->scopeType) {
            RoleAssignmentDTO::SCOPE_CI => 'assets.json',
            RoleAssignmentDTO::SCOPE_PROJECT => 'projects.json',
            RoleAssignmentDTO::SCOPE_DRAWER => 'drawer_drawers.json',
            default => '',
        };
        if ($file === '') {
            return;
        }
        $ids = $this->tenantDocumentIds($store, $tenantId, $file, $tenantDocumentIds);
        if (isset($ids[$scopeId])) {
            return;
        }
        foreach ($allTenantIds as $otherTenantId) {
            if ($otherTenantId === $tenantId) {
                continue;
            }
            if (isset($this->tenantDocumentIds($store, $otherTenantId, $file, $tenantDocumentIds)[$scopeId])) {
                $errors[] = $context . ' references cross-tenant ' . $assignment->scopeType . ' object ' . $scopeId . '.';
                return;
            }
        }
        $errors[] = $context . ' references missing ' . $assignment->scopeType . ' object ' . $scopeId . '.';
    }

    /** @param array<string,array<string,true>> $cache @return array<string,true> */
    private function tenantDocumentIds(StorageInterface $store, string $tenantId, string $file, array &$cache): array
    {
        $key = $tenantId . '|' . $file;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        if (!$store->tenantFileExists($tenantId, $file)) {
            return $cache[$key] = [];
        }
        $doc = $store->readTenant($tenantId, $file, ['version' => 1, 'items' => []]);
        $ids = [];
        foreach (is_array($doc['items'] ?? null) ? $doc['items'] : [] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && trim($item['id']) !== '') {
                $ids[trim($item['id'])] = true;
            }
        }
        return $cache[$key] = $ids;
    }

    /** @return array{0:string[],1:bool} */
    private function mapRoleTargets(string $legacyRole): array
    {
        $legacyRole = trim($legacyRole);
        if (isset($this->roleMappings[$legacyRole])) {
            return [$this->roleMappings[$legacyRole], true];
        }
        return [[$legacyRole], false];
    }

    /** @param array<string,mixed> $summary @param string[] $errors @param array<int,array<string,mixed>> $writes */
    private function planDirectoryMigration(
        StorageInterface $store,
        string $tenantId,
        array &$summary,
        array &$errors,
        array &$writes
    ): void {
        if (!$store->tenantFileExists($tenantId, 'tenant_directories.json')) {
            return;
        }
        $default = ['version' => 1, 'items' => []];
        $original = $store->readTenant($tenantId, 'tenant_directories.json', $default);
        $summary['documentsScanned']++;
        $doc = $original;
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        $changedItems = 0;
        foreach ($items as $index => $rawDirectory) {
            if (!is_array($rawDirectory)) {
                $errors[] = 'Tenant ' . $tenantId . ' tenant_directories.json items[' . $index . '] is not an object.';
                continue;
            }
            $row = $rawDirectory;
            $context = 'tenant ' . $tenantId . ' directory ' . (string) ($row['id'] ?? $index);
            if (!isset($row['tenantId']) || trim((string) $row['tenantId']) === '') {
                $row['tenantId'] = $tenantId;
            } elseif ((string) $row['tenantId'] !== $tenantId) {
                $errors[] = $context . ' has a cross-tenant tenantId.';
            }
            if (!array_key_exists('defaultRole', $row)) {
                $row['defaultRole'] = Roles::SERVICE_REQUESTER;
            } else {
                $row['defaultRole'] = $this->mapSingleConfiguredRole((string) $row['defaultRole'], $context . ' defaultRole', $summary, $errors);
            }
            if (!array_key_exists('roleMappings', $row)) {
                $row['roleMappings'] = [];
            } elseif (!is_array($row['roleMappings'])) {
                $errors[] = $context . ' roleMappings must be a list.';
            } else {
                $mapped = [];
                $seen = [];
                foreach ($row['roleMappings'] as $mappingIndex => $mapping) {
                    if (!is_array($mapping)) {
                        $errors[] = $context . ' roleMappings[' . $mappingIndex . '] is invalid.';
                        continue;
                    }
                    $group = trim((string) ($mapping['group'] ?? ''));
                    $role = trim((string) ($mapping['role'] ?? ''));
                    if ($group === '' || mb_strlen($group) > 500) {
                        $errors[] = $context . ' roleMappings[' . $mappingIndex . '] requires a group name.';
                        continue;
                    }
                    $mappedRole = $this->mapSingleConfiguredRole($role, $context . ' roleMappings[' . $mappingIndex . ']', $summary, $errors);
                    if ($mappedRole === '') {
                        continue;
                    }
                    $key = mb_strtolower($group) . '|' . $mappedRole;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $mapped[] = ['group' => $group, 'role' => $mappedRole];
                }
                if (count($mapped) > 200) {
                    $errors[] = $context . ' has more than 200 role mappings.';
                }
                $row['roleMappings'] = $mapped;
            }
            if ($row !== $rawDirectory) {
                $items[$index] = $row;
                $changedItems++;
            }
        }
        if ($changedItems > 0) {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $doc['items'] = array_values($items);
            $summary['directoriesChanged'] += $changedItems;
            $writes[] = [
                'type' => 'tenant',
                'tenantId' => $tenantId,
                'file' => 'tenant_directories.json',
                'default' => $default,
                'doc' => $doc,
                'original' => $original,
                'restrict' => false,
            ];
        }
    }

    /** @param array<string,mixed> $summary @param string[] $errors @param array<int,array<string,mixed>> $writes */
    private function planAuthConfigMigration(
        StorageInterface $store,
        string $tenantId,
        array &$summary,
        array &$errors,
        array &$writes
    ): void {
        if (!$store->tenantFileExists($tenantId, 'auth_config.json')) {
            return;
        }
        $default = ['version' => 1, 'oidc' => [], 'session' => [], 'mfa' => [], 'identityFederation' => ['enabled' => false, 'providers' => []]];
        $original = $store->readTenant($tenantId, 'auth_config.json', $default);
        $summary['documentsScanned']++;
        $doc = $original;
        $changed = false;
        if (is_array($doc['oidc'] ?? null)) {
            $oidc = $doc['oidc'];
            $context = 'tenant ' . $tenantId . ' oidc';
            if (array_key_exists('defaultRole', $oidc)) {
                $mapped = $this->mapSingleConfiguredRole((string) $oidc['defaultRole'], $context . ' defaultRole', $summary, $errors);
                if ($mapped !== (string) $oidc['defaultRole']) {
                    $oidc['defaultRole'] = $mapped;
                }
            }
            if (array_key_exists('roleMappings', $oidc)) {
                $oidc['roleMappings'] = $this->mapAuthRoleMappingMap($oidc['roleMappings'], $context . ' roleMappings', $summary, $errors);
            }
            if ($oidc !== $doc['oidc']) {
                $doc['oidc'] = $oidc;
                $changed = true;
            }
        }
        if (is_array($doc['identityFederation'] ?? null) && is_array($doc['identityFederation']['providers'] ?? null)) {
            $providers = $doc['identityFederation']['providers'];
            foreach ($providers as $index => $provider) {
                if (!is_array($provider)) {
                    continue;
                }
                $context = 'tenant ' . $tenantId . ' identityFederation provider ' . (string) ($provider['id'] ?? $index);
                $updated = $provider;
                if (array_key_exists('defaultRole', $provider)) {
                    $updated['defaultRole'] = $this->mapSingleConfiguredRole((string) $provider['defaultRole'], $context . ' defaultRole', $summary, $errors);
                }
                if (array_key_exists('roleMappings', $provider)) {
                    $updated['roleMappings'] = $this->mapAuthRoleMappingMap($provider['roleMappings'], $context . ' roleMappings', $summary, $errors);
                }
                if ($updated !== $provider) {
                    $providers[$index] = $updated;
                    $changed = true;
                }
            }
            if ($changed) {
                $identityFederation = $doc['identityFederation'];
                $identityFederation['providers'] = array_values($providers);
                $doc['identityFederation'] = $identityFederation;
            }
        }
        if ($changed) {
            $summary['authConfigsChanged']++;
            $writes[] = [
                'type' => 'tenant',
                'tenantId' => $tenantId,
                'file' => 'auth_config.json',
                'default' => $default,
                'doc' => $doc,
                'original' => $original,
                'restrict' => false,
            ];
        }
    }

    /** @param array<string,mixed> $summary @param string[] $errors */
    private function mapSingleConfiguredRole(string $role, string $context, array &$summary, array &$errors): string
    {
        $role = trim($role);
        if ($role === '') {
            $errors[] = $context . ' is empty.';
            return '';
        }
        [$targets, $wasMapped] = $this->mapRoleTargets($role);
        if ($targets === []) {
            $errors[] = $context . ' references unknown role "' . $role . '" with no declared migration mapping.';
            return '';
        }
        if ($wasMapped) {
            $summary['configuredRolesMapped']++;
        }
        if (count($targets) !== 1) {
            $errors[] = $context . ' maps "' . $role . '" to multiple roles where a single role is required.';
            return '';
        }
        $target = $targets[0];
        if (!isset($this->validRoleIds[$target])) {
            $errors[] = $context . ' maps "' . $role . '" to unknown role "' . $target . '".';
            return '';
        }
        if (!isset($this->assignableRoleIds[$target])) {
            $errors[] = $context . ' maps "' . $role . '" to privileged role "' . $target . '".';
            return '';
        }
        return $target;
    }

    /** @param array<string,mixed> $summary @param string[] $errors */
    private function mapAuthRoleMappingMap(mixed $raw, string $context, array &$summary, array &$errors): array
    {
        if (!is_array($raw)) {
            $errors[] = $context . ' must be an object.';
            return [];
        }
        $out = [];
        foreach ($raw as $group => $role) {
            if (!is_string($group) && !is_int($group)) {
                $errors[] = $context . ' has an invalid group key.';
                continue;
            }
            $group = trim((string) $group);
            if ($group === '') {
                $errors[] = $context . ' has an empty group key.';
                continue;
            }
            if (!is_string($role)) {
                $errors[] = $context . ' for group "' . $group . '" must be a role string.';
                continue;
            }
            $mapped = $this->mapSingleConfiguredRole($role, $context . '["' . $group . '"]', $summary, $errors);
            if ($mapped !== '') {
                $out[$group] = $mapped;
            }
        }
        return $out;
    }

    /**
     * @param string[] $targetTenantIds
     * @param string[] $allTenantIds
     * @param array<string,array<string,mixed>> $allUsersById
     * @param array<string,?string> $userTenantLookup
     * @param array<string,string[]> $groupTenantLookup
     * @param array<string,mixed> $summary
     * @param string[] $errors
     * @param array<int,array<string,mixed>> $writes
     */
    private function planOwnershipMigrations(
        StorageInterface $store,
        array $targetTenantIds,
        array $allTenantIds,
        array $allUsersById,
        array $userTenantLookup,
        array $groupTenantLookup,
        array &$summary,
        array &$errors,
        array &$writes
    ): void {
        $allTenantSet = array_fill_keys($allTenantIds, true);
        foreach ($this->ownershipDocuments as $declaration) {
            if ($declaration->scope === 'platform') {
                if (count($targetTenantIds) !== count($allTenantIds)) {
                    continue;
                }
                $default = $this->setPathValue(['version' => 1], $declaration->collection, []);
                $original = $store->read($declaration->file, $default);
                $this->migrateOwnershipDocument(
                    $declaration,
                    null,
                    $original,
                    $default,
                    $allTenantSet,
                    $allUsersById,
                    $userTenantLookup,
                    $groupTenantLookup,
                    true,
                    $summary,
                    $errors,
                    $writes
                );
                continue;
            }
            foreach ($targetTenantIds as $tenantId) {
                if (!$store->tenantFileExists($tenantId, $declaration->file)) {
                    continue;
                }
                $default = ['version' => 1, 'items' => []];
                $original = $store->readTenant($tenantId, $declaration->file, $default);
                $this->migrateOwnershipDocument(
                    $declaration,
                    $tenantId,
                    $original,
                    $default,
                    $allTenantSet,
                    $allUsersById,
                    $userTenantLookup,
                    $groupTenantLookup,
                    false,
                    $summary,
                    $errors,
                    $writes
                );
            }
        }
    }

    /**
     * @param array<string,mixed> $original
     * @param array<string,mixed> $default
     * @param array<string,true> $allTenantSet
     * @param array<string,array<string,mixed>> $allUsersById
     * @param array<string,?string> $userTenantLookup
     * @param array<string,string[]> $groupTenantLookup
     * @param array<string,mixed> $summary
     * @param string[] $errors
     * @param array<int,array<string,mixed>> $writes
     */
    private function migrateOwnershipDocument(
        FrameworkOwnershipMigrationDefinition $declaration,
        ?string $tenantId,
        array $original,
        array $default,
        array $allTenantSet,
        array $allUsersById,
        array $userTenantLookup,
        array $groupTenantLookup,
        bool $platform,
        array &$summary,
        array &$errors,
        array &$writes
    ): void {
        $summary['ownershipDocumentsScanned']++;
        $summary['documentsScanned']++;
        $rows = $this->pathValue($original, $declaration->collection);
        if ($rows === null) {
            if ($platform && $original === $default) {
                return;
            }
            $errors[] = $this->writeLabel(['type' => $platform ? 'global' : 'tenant', 'tenantId' => $tenantId, 'file' => $declaration->file])
                . ' collection "' . $declaration->collection . '" is missing or not a list.';
            return;
        }
        if (!array_is_list($rows)) {
            $errors[] = $this->writeLabel(['type' => $platform ? 'global' : 'tenant', 'tenantId' => $tenantId, 'file' => $declaration->file])
                . ' collection "' . $declaration->collection . '" must be a list.';
            return;
        }
        $doc = $original;
        $recordsChanged = 0;
        $fieldsNormalized = 0;
        foreach ($rows as $index => $rawRow) {
            if (!is_array($rawRow)) {
                $errors[] = $this->writeLabel(['type' => $platform ? 'global' : 'tenant', 'tenantId' => $tenantId, 'file' => $declaration->file])
                    . ' collection row ' . $index . ' is not an object.';
                continue;
            }
            $row = $rawRow;
            $rowTenant = $tenantId;
            if ($platform && is_string($rawRow['tenantId'] ?? null) && trim($rawRow['tenantId']) !== '') {
                $rowTenant = trim($rawRow['tenantId']);
                if (!isset($allTenantSet[$rowTenant])) {
                    $errors[] = $declaration->file . '[' . $index . '] references missing tenant ' . $rowTenant . '.';
                }
            }
            $rowContext = $declaration->file . ($tenantId !== null ? ' (tenant ' . $tenantId . ')' : '') . '[' . $index . ']';
            foreach ($declaration->fields as $field => $spec) {
                $found = false;
                $sourceValue = null;
                foreach ($spec['sources'] as $source) {
                    if (!array_key_exists($source, $row)) {
                        continue;
                    }
                    $candidate = $row[$source];
                    if ($candidate === null || $candidate === '') {
                        continue;
                    }
                    $found = true;
                    $sourceValue = $candidate;
                    break;
                }
                if (!$found) {
                    if ($spec['hasDefault']) {
                        $sourceValue = $spec['default'];
                    } elseif ($spec['required']) {
                        $errors[] = $rowContext . ' is missing required ownership field ' . $field . '.';
                        continue;
                    } else {
                        continue;
                    }
                }
                $normalized = $this->normalizeOwnershipValue(
                    $spec['kind'],
                    $sourceValue,
                    $rowContext . ' ' . $field,
                    $rowTenant,
                    $allUsersById,
                    $userTenantLookup,
                    $groupTenantLookup,
                    $errors
                );
                if (!array_key_exists($field, $row) || $row[$field] !== $normalized) {
                    $row[$field] = $normalized;
                    $fieldsNormalized++;
                }
            }
            foreach ($declaration->removeFields as $removeField) {
                if (array_key_exists($removeField, $row)) {
                    unset($row[$removeField]);
                    $fieldsNormalized++;
                }
            }
            if ($row !== $rawRow) {
                $rows[$index] = $row;
                $recordsChanged++;
            }
        }
        if ($recordsChanged === 0) {
            return;
        }
        $doc = $this->setPathValue($doc, $declaration->collection, array_values($rows));
        $summary['ownershipRecordsChanged'] += $recordsChanged;
        $summary['ownershipFieldsNormalized'] += $fieldsNormalized;
        $writes[] = [
            'type' => $platform ? 'global' : 'tenant',
            'tenantId' => $tenantId,
            'file' => $declaration->file,
            'default' => $default,
            'doc' => $doc,
            'original' => $original,
            'restrict' => false,
        ];
    }

    /**
     * @param array<string,array<string,mixed>> $allUsersById
     * @param array<string,?string> $userTenantLookup
     * @param array<string,string[]> $groupTenantLookup
     * @param string[] $errors
     */
    private function normalizeOwnershipValue(
        string $kind,
        mixed $value,
        string $context,
        ?string $tenantId,
        array $allUsersById,
        array $userTenantLookup,
        array $groupTenantLookup,
        array &$errors
    ): mixed {
        if ($kind === 'user') {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_string($value) && !is_int($value)) {
                $errors[] = $context . ' must be a user id string or null.';
                return null;
            }
            $userId = trim((string) $value);
            if ($userId === '') {
                return null;
            }
            if (!isset($allUsersById[$userId])) {
                $errors[] = $context . ' references missing user ' . $userId . '.';
                return $userId;
            }
            if ($tenantId !== null && ($userTenantLookup[$userId] ?? null) !== $tenantId) {
                $errors[] = $context . ' references cross-tenant user ' . $userId . '.';
            }
            return $userId;
        }
        if ($kind === 'team') {
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_string($value) && !is_int($value)) {
                $errors[] = $context . ' must be a team id string or null.';
                return null;
            }
            $teamId = trim((string) $value);
            if ($teamId === '') {
                return null;
            }
            $this->validateOwnershipTeam($teamId, $context, $tenantId, $groupTenantLookup, $errors);
            return $teamId;
        }
        if ($kind === 'shares') {
            if ($value === null || $value === '') {
                return [];
            }
            if (is_string($value) || is_int($value)) {
                $value = [$value];
            }
            if (!is_array($value)) {
                $errors[] = $context . ' must be a list of shared teams.';
                return [];
            }
            $teams = [];
            foreach ($value as $entryIndex => $entry) {
                $teamId = '';
                $capabilities = [];
                if (is_string($entry) || is_int($entry)) {
                    $teamId = trim((string) $entry);
                } elseif (is_array($entry)) {
                    foreach (['teamId', 'id', 'groupId', 'team'] as $idKey) {
                        if (isset($entry[$idKey]) && is_scalar($entry[$idKey]) && trim((string) $entry[$idKey]) !== '') {
                            $teamId = trim((string) $entry[$idKey]);
                            break;
                        }
                    }
                    foreach (['capabilities', 'allowedCapabilities', 'actions', 'capabilityCeilings'] as $capKey) {
                        if (!isset($entry[$capKey])) {
                            continue;
                        }
                        $capValues = is_array($entry[$capKey]) ? $entry[$capKey] : [$entry[$capKey]];
                        foreach ($capValues as $cap) {
                            if (is_scalar($cap) && trim((string) $cap) !== '') {
                                $capabilities[] = trim((string) $cap);
                            }
                        }
                    }
                }
                if ($teamId === '') {
                    $errors[] = $context . '[' . $entryIndex . '] is missing a team id.';
                    continue;
                }
                $this->validateOwnershipTeam($teamId, $context . '[' . $entryIndex . ']', $tenantId, $groupTenantLookup, $errors);
                $existing = $teams[$teamId] ?? [];
                foreach (array_values(array_unique($capabilities)) as $capability) {
                    if (!in_array($capability, $existing, true)) {
                        $existing[] = $capability;
                    }
                }
                $teams[$teamId] = $existing;
            }
            ksort($teams, SORT_STRING);
            $out = [];
            foreach ($teams as $teamId => $capabilities) {
                $capabilities = array_values(array_unique($capabilities));
                sort($capabilities, SORT_STRING);
                $out[] = ['teamId' => $teamId, 'capabilities' => $capabilities];
            }
            return $out;
        }
        return $value;
    }

    /** @param array<string,string[]> $groupTenantLookup @param string[] $errors */
    private function validateOwnershipTeam(string $teamId, string $context, ?string $tenantId, array $groupTenantLookup, array &$errors): void
    {
        $owners = $groupTenantLookup[$teamId] ?? [];
        if ($owners === []) {
            $errors[] = $context . ' references missing team ' . $teamId . '.';
        } elseif ($tenantId === null) {
            $errors[] = $context . ' team ownership requires a tenant context for team ' . $teamId . '.';
        } elseif (!in_array($tenantId, $owners, true)) {
            $errors[] = $context . ' references cross-tenant team ' . $teamId . '.';
        }
    }

    /** @return array<mixed>|null */
    private function pathValue(array $doc, string $path): ?array
    {
        $current = $doc;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        return is_array($current) ? $current : null;
    }

    /** @param array<mixed> $value @return array<string,mixed> */
    private function setPathValue(array $doc, string $path, array $value): array
    {
        $segments = explode('.', $path);
        $cursor = &$doc;
        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $cursor[$segment] = $value;
                break;
            }
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }
        unset($cursor);
        return $doc;
    }

    /** @param array<string,mixed> $write */
    private function writeDocument(StorageInterface $store, array $write): void
    {
        $doc = $write['doc'];
        if ($write['type'] === 'global') {
            $store->mutate($write['file'], static function (array &$target) use ($doc): void {
                $target = $doc;
            }, $write['default']);
            if (!empty($write['restrict'])) {
                $store->restrict($write['file'], 0600);
            }
            return;
        }
        $tenantId = (string) $write['tenantId'];
        $store->mutateTenant($tenantId, $write['file'], static function (array &$target) use ($doc): void {
            $target = $doc;
        }, $write['default']);
    }

    /** @param array<string,mixed> $write */
    private function writeLabel(array $write): string
    {
        return ($write['type'] === 'global' ? 'global ' : 'tenant ' . (string) ($write['tenantId'] ?? '') . ' ') . (string) $write['file'];
    }
}
