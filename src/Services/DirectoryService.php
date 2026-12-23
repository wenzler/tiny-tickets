<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Auth\LdapClient;
use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TenantDirectoryDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Per-tenant LDAP / Active Directory configuration, user lookup and
 * credential verification. Master administrators may change any tenant's
 * directory connection; tenant administrators with `core:admin.auth` may configure
 * and switch the authentication backend for their own tenant.
 */
final class DirectoryService
{
    public function __construct(
        private readonly TenantDirectoryRepositoryInterface $directories,
        private readonly UserRepositoryInterface $users,
        private readonly ?ItsmConfig $config = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function find(string $tenantId): ?TenantDirectoryDTO
    {
        return $this->directories->find($tenantId);
    }

    /** @return array<string, mixed>|null */
    public function apiConfig(AuthContextDTO $ctx, string $tenantId): ?array
    {
        $this->requireRead($ctx, $tenantId);
        $directory = $this->directories->find($tenantId);
        return $directory !== null ? $this->sanitize($directory) : null;
    }

    /** Used by the first-run wizard before an authenticated context exists. */
    public function validateForSetup(array $input): void
    {
        $errors = [];
        $this->buildConfig($input, null, 'setup', Dates::now(), $errors, true, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
    }

    /** Used by the first-run wizard to persist the initial tenant directory. */
    public function createForSetup(string $tenantId, array $input): TenantDirectoryDTO
    {
        $now = Dates::now();
        $errors = [];
        $data = $this->buildConfig($input, null, $tenantId, $now, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $directory = new TenantDirectoryDTO(
            id: Ids::new('dir'),
            tenantId: $tenantId,
            enabled: $data['enabled'],
            host: $data['host'],
            port: $data['port'],
            encryption: $data['encryption'],
            tlsVerify: $data['tlsVerify'],
            baseDn: $data['baseDn'],
            bindDn: $data['bindDn'],
            bindPasswordEncrypted: $data['bindPasswordEncrypted'],
            userFilter: $data['userFilter'],
            nameAttribute: $data['nameAttribute'],
            emailAttribute: $data['emailAttribute'],
            idAttribute: $data['idAttribute'],
            titleAttribute: $data['titleAttribute'],
            phoneAttribute: $data['phoneAttribute'],
            locationAttribute: $data['locationAttribute'],
            createdAt: $now,
            updatedAt: $now,
            autoProvision: $data['autoProvision'],
            defaultRole: $data['defaultRole'],
            organisationName: $data['organisationName'],
            organisationAttribute: $data['organisationAttribute'],
            groupAttribute: $data['groupAttribute'],
            roleMappings: $data['roleMappings'],
        );
        $this->directories->save($directory);
        return $directory;
    }

    public function save(AuthContextDTO $ctx, string $tenantId, array $input): TenantDirectoryDTO
    {
        $this->requireManage($ctx, $tenantId);
        $existing = $this->directories->find($tenantId);
        $now = Dates::now();
        $errors = [];
        $data = $this->buildConfig($input, $existing, $tenantId, $now, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $directory = new TenantDirectoryDTO(
            id: $existing?->id ?? Ids::new('dir'),
            tenantId: $tenantId,
            enabled: $data['enabled'],
            host: $data['host'],
            port: $data['port'],
            encryption: $data['encryption'],
            tlsVerify: $data['tlsVerify'],
            baseDn: $data['baseDn'],
            bindDn: $data['bindDn'],
            bindPasswordEncrypted: $data['bindPasswordEncrypted'],
            userFilter: $data['userFilter'],
            nameAttribute: $data['nameAttribute'],
            emailAttribute: $data['emailAttribute'],
            idAttribute: $data['idAttribute'],
            titleAttribute: $data['titleAttribute'],
            phoneAttribute: $data['phoneAttribute'],
            locationAttribute: $data['locationAttribute'],
            createdAt: $existing?->createdAt ?? $now,
            updatedAt: $now,
            autoProvision: $data['autoProvision'],
            defaultRole: $data['defaultRole'],
            organisationName: $data['organisationName'],
            organisationAttribute: $data['organisationAttribute'],
            groupAttribute: $data['groupAttribute'],
            roleMappings: $data['roleMappings'],
        );
        $this->directories->save($directory);
        return $directory;
    }

    /** @return array{ok:bool, message:string} */
    public function test(AuthContextDTO $ctx, string $tenantId, ?array $input = null): array
    {
        $this->requireManage($ctx, $tenantId);
        $existing = $this->directories->find($tenantId);
        $errors = [];
        $data = $this->buildConfig($input ?? [], $existing ?? null, $tenantId, Dates::now(), $errors, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $client = new LdapClient($this->clientConfigFromArray($data, $this->decryptPassword($data['bindPasswordEncrypted'])));
        return $client->test();
    }

    /**
     * Save AD/LDAP group-to-role mappings. Master administrators can manage
     * mappings for any tenant; tenant administrators can manage their own
     * tenant's mappings (non-privileged roles only).
     */
    public function saveRoleMappings(AuthContextDTO $ctx, string $tenantId, array $input): TenantDirectoryDTO
    {
        $this->requireMappingsManage($ctx, $tenantId);
        $existing = $this->directories->find($tenantId);
        if ($existing === null) {
            throw HttpException::conflict('Configure the LDAP / Active Directory connection before adding role mappings.', 'directory_not_configured');
        }
        $errors = [];
        $mappings = $this->validateRoleMappings($input['roleMappings'] ?? $input, $errors, 'roleMappings');
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $updated = new TenantDirectoryDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            enabled: $existing->enabled,
            host: $existing->host,
            port: $existing->port,
            encryption: $existing->encryption,
            tlsVerify: $existing->tlsVerify,
            baseDn: $existing->baseDn,
            bindDn: $existing->bindDn,
            bindPasswordEncrypted: $existing->bindPasswordEncrypted,
            userFilter: $existing->userFilter,
            nameAttribute: $existing->nameAttribute,
            emailAttribute: $existing->emailAttribute,
            idAttribute: $existing->idAttribute,
            titleAttribute: $existing->titleAttribute,
            phoneAttribute: $existing->phoneAttribute,
            locationAttribute: $existing->locationAttribute,
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
            autoProvision: $existing->autoProvision,
            defaultRole: $existing->defaultRole,
            organisationName: $existing->organisationName,
            organisationAttribute: $existing->organisationAttribute,
            groupAttribute: $existing->groupAttribute,
            roleMappings: $mappings,
        );
        $this->directories->save($updated);
        return $updated;
    }

    /**
     * @return array<int, array{dn:string, name:string, email:string, title:string, phone:string, location:string, organisation:string, groups:string[]}>
     */
    public function lookup(AuthContextDTO $ctx, string $query): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_directory', 'lookup', CorePolicies::directoryObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->canAny([
                'core:admin.users', 'core:admin.groups', 'app:tiny_tickets:tickets.createOnBehalf', 'app:tiny_tickets:tickets.update',
                'app:tiny_tickets:service_requests.createOnBehalf', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:problems.viewAll',
                'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:assets.view',
                'app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.manage',
            ]));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to search the directory.');
        }
        $directory = $this->directories->find($ctx->tenant->id);
        if ($directory === null || !$directory->enabled) {
            throw HttpException::conflict('No enabled LDAP / Active Directory connection is configured for this tenant.', 'directory_not_configured');
        }
        $client = $this->client($directory);
        return $client->lookup($query, 20);
    }

    /** @return TenantDirectoryDTO[] enabled directory connections across all tenants */
    public function enabledDirectories(): array
    {
        return array_values(array_filter($this->directories->all(), static fn (TenantDirectoryDTO $d): bool => $d->enabled));
    }

    /**
     * Authenticate a login against one directory and return the normalized entry.
     *
     * @return array{dn:string, name:string, email:string, title:string, phone:string, location:string, organisation:string, groups:string[]}|null
     */
    public function authenticateEntry(TenantDirectoryDTO $directory, string $login, string $password): ?array
    {
        try {
            return $this->client($directory)->authenticate($login, $password);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] LDAP authentication failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Find one directory entry by login/email without verifying a password.
     *
     * @return array{dn:string, name:string, email:string, title:string, phone:string, location:string, organisation:string, groups:string[]}|null
     */
    public function findEntry(TenantDirectoryDTO $directory, string $login): ?array
    {
        try {
            return $this->client($directory)->findUser($login);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] LDAP user lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Find one directory entry and let transport/configuration errors surface
     * (used by admin-triggered group refresh so failures can be recorded).
     *
     * @return array{dn:string, name:string, email:string, title:string, phone:string, location:string, organisation:string, groups:string[]}|null
     */
    public function findEntryStrict(TenantDirectoryDTO $directory, string $login): ?array
    {
        return $this->client($directory)->findUser($login);
    }

    public function authenticate(UserDTO $user, string $password): bool
    {
        if ($user->authSource !== 'ldap') {
            return false;
        }
        $directory = $this->directories->find($user->tenantId);
        if ($directory === null || !$directory->enabled) {
            return false;
        }
        try {
            $result = $this->client($directory)->authenticate($user->email, $password);
            if ($result === null) {
                return false;
            }
            if ($user->externalId !== null && $user->externalId !== ''
                && strcasecmp($user->externalId, $result['dn']) !== 0) {
                return false;
            }
            $changed = false;
            if (($result['name'] ?? '') !== '' && $result['name'] !== $user->name) {
                $user->name = $result['name'];
                $changed = true;
            }
            foreach (['title', 'phone', 'location'] as $field) {
                $value = trim((string) ($result[$field] ?? ''));
                if ($value !== '' && $value !== ($user->$field ?? '')) {
                    $user->$field = $field === 'title' ? $value : ($value !== '' ? $value : null);
                    $changed = true;
                }
            }
            if ($changed) {
                $user->updatedAt = Dates::now();
                $this->users->save($user);
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] LDAP authentication failed: ' . $e->getMessage());
            return false;
        }
    }

    /** Verify that a provisioned directory DN actually exists in the tenant directory. */
    public function entryExists(TenantDirectoryDTO $directory, string $externalId): bool
    {
        $externalId = trim($externalId);
        if ($externalId === '') {
            return false;
        }
        try {
            return $this->client($directory)->entryExists($externalId);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] LDAP entry verification failed: ' . $e->getMessage());
            return false;
        }
    }

    /** @return array<string, mixed> */
    public function sanitize(TenantDirectoryDTO $directory): array
    {
        return [
            'id' => $directory->id,
            'tenantId' => $directory->tenantId,
            'enabled' => $directory->enabled,
            'host' => $directory->host,
            'port' => $directory->port,
            'encryption' => $directory->encryption,
            'tlsVerify' => $directory->tlsVerify,
            'baseDn' => $directory->baseDn,
            'bindDn' => $directory->bindDn,
            'hasBindPassword' => $directory->bindPasswordEncrypted !== '',
            'userFilter' => $directory->userFilter,
            'nameAttribute' => $directory->nameAttribute,
            'emailAttribute' => $directory->emailAttribute,
            'idAttribute' => $directory->idAttribute,
            'titleAttribute' => $directory->titleAttribute,
            'phoneAttribute' => $directory->phoneAttribute,
            'locationAttribute' => $directory->locationAttribute,
            'autoProvision' => $directory->autoProvision,
            'defaultRole' => $directory->defaultRole,
            'organisationName' => $directory->organisationName,
            'organisationAttribute' => $directory->organisationAttribute,
            'groupAttribute' => $directory->groupAttribute,
            'roleMappings' => array_values($directory->roleMappings),
            'createdAt' => $directory->createdAt,
            'updatedAt' => $directory->updatedAt,
        ];
    }

    private function requireRead(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_directory', 'read', CorePolicies::directoryObject($tenantId))
            : ($ctx->isMasterAdmin() || ($ctx->tenant->id === $tenantId && $ctx->canAny(['core:admin.users', 'core:admin.auth', 'core:admin.tenant'])));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view this tenant\'s directory connection.');
        }
    }

    private function requireManage(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_directory', 'configure', CorePolicies::directoryObject($tenantId))
            : ($ctx->isMasterAdmin() || ($ctx->tenant->id === $tenantId && $ctx->can('core:admin.auth')));
        if (!$allowed) {
            throw HttpException::forbidden('Only master administrators or tenant administrators with authentication permission can configure the LDAP / Active Directory connection.');
        }
    }

    private function requireMappingsManage(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_directory', 'mappings_manage', CorePolicies::directoryObject($tenantId))
            : ($ctx->isMasterAdmin() || ($ctx->tenant->id === $tenantId && $ctx->canAny(['core:admin.users', 'core:admin.tenant', 'core:admin.auth'])));
        if (!$allowed) {
            throw HttpException::forbidden('Only master administrators or the tenant\'s own administrators can manage directory role mappings.');
        }
    }

    /**
     * Switch the tenant's active authentication backend. Switching to LDAP
     * enables the configured directory connection; switching to local
     * requires an existing tenant administrator who is given a local password
     * before disabling the directory, preventing lock-outs.
     *
     * @return array<string, mixed>
     */
    public function switchBackend(AuthContextDTO $ctx, string $tenantId, array $input): array
    {
        $this->requireManage($ctx, $tenantId);
        $backend = strtolower(trim((string) ($input['backend'] ?? '')));
        if (!in_array($backend, ['local', 'ldap'], true)) {
            throw HttpException::validation(['backend' => 'Select local accounts or LDAP / Active Directory.']);
        }
        if ($backend === 'ldap') {
            $existing = $this->directories->find($tenantId);
            if ($existing === null) {
                if (!isset($input['host'])) {
                    throw HttpException::validation(['directory' => 'Configure the LDAP / Active Directory connection before switching to LDAP.']);
                }
                $saved = $this->save($ctx, $tenantId, array_merge($input, ['enabled' => true]));
                return ['backend' => 'ldap', 'directory' => $this->sanitize($saved)];
            }
            if (!$existing->enabled) {
                $saved = $this->save($ctx, $tenantId, ['enabled' => true]);
                return ['backend' => 'ldap', 'directory' => $this->sanitize($saved)];
            }
            return ['backend' => 'ldap', 'directory' => $this->sanitize($existing)];
        }
        // LDAP -> local: convert an active tenant administrator to a local account first.
        $existing = $this->directories->find($tenantId);
        if ($existing === null || !$existing->enabled) {
            throw HttpException::conflict('This tenant already uses local accounts.', 'already_local');
        }
        $email = strtolower(trim((string) ($input['adminEmail'] ?? '')));
        if ($email === '') {
            throw HttpException::validation(['adminEmail' => 'Select the tenant administrator who will keep local access.']);
        }
        $admin = null;
        foreach ($this->users->forTenant($tenantId) as $candidate) {
            if (strtolower($candidate->email) === $email) {
                $admin = $candidate;
                break;
            }
        }
        if ($admin === null || !$admin->active || $admin->apiOnly || $admin->accountType === 'service') {
            throw HttpException::validation(['adminEmail' => 'Select an active person account from this tenant.']);
        }
        if (!$admin->hasRole(Roles::TENANT_ADMIN)) {
            throw HttpException::validation(['adminEmail' => 'Choose an active tenant administrator account.']);
        }
        $password = (string) ($input['adminPassword'] ?? '');
        $problem = Input::passwordProblem($password);
        if ($problem !== null) {
            throw HttpException::validation(['adminPassword' => $problem]);
        }
        $existing->enabled = false;
        $existing->updatedAt = Dates::now();
        $this->directories->save($existing);
        $admin->authSource = 'local';
        $admin->externalId = null;
        $admin->directoryId = null;
        $admin->passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $admin->updatedAt = Dates::now();
        $this->users->save($admin);
        return [
            'backend' => 'local',
            'admin' => ['id' => $admin->id, 'name' => $admin->name, 'email' => $admin->email],
        ];
    }

    /** @return string[] roles that may be granted through directory group mapping */
    public function assignableMappingRoles(): array
    {
        $all = $this->config !== null ? $this->config->roleIds() : [
            'app:tiny_tickets:service_requester', 'app:tiny_tickets:incident_coordinator', 'app:tiny_tickets:incident_manager', 'app:tiny_tickets:change_coordinator',
            'app:tiny_tickets:change_manager', 'app:tiny_tickets:configuration_manager', 'app:tiny_tickets:security_manager', 'core:message_gateway', 'app:tiny_tickets:ci_discovery',
            'app:tiny_tickets:problem_manager', 'app:tiny_tickets:problem_coordinator', 'app:tiny_tickets:problem_user',
            'app:tiny_tickets:service_request_manager', 'app:tiny_tickets:service_request_coordinator', 'app:tiny_tickets:support_agent',
            'app:tiny_tickets:knowledge_manager', 'app:tiny_tickets:knowledge_coordinator', 'app:tiny_tickets:knowledge_user',
            'app:tiny_tickets:data_admin', 'app:tiny_tickets:data_manager',
        ];
        return array_values(array_filter($all, static fn (string $role): bool => !in_array($role, [Roles::MASTER, Roles::TENANT_ADMIN], true)));
    }

    /**
     * @return array<int, array{group:string,role:string}>
     */
    private function validateRoleMappings(mixed $raw, array &$errors, string $field): array
    {
        if (!is_array($raw)) {
            $errors[$field] = 'Role mappings must be a list of group and role entries.';
            return [];
        }
        $allowed = $this->assignableMappingRoles();
        $out = [];
        $seen = [];
        foreach ($raw as $index => $row) {
            if (!is_array($row)) {
                $errors[$field] = sprintf('Mapping row %d is invalid.', $index + 1);
                break;
            }
            $group = trim((string) ($row['group'] ?? ''));
            $role = Roles::canonical(trim((string) ($row['role'] ?? '')));
            if ($group === '' || mb_strlen($group) > 500) {
                $errors[$field] = sprintf('Mapping row %d: enter an AD/LDAP group name or DN (up to 500 characters).', $index + 1);
                break;
            }
            if (!in_array($role, $allowed, true)) {
                $errors[$field] = sprintf('Mapping row %d: select a valid non-administrative role.', $index + 1);
                break;
            }
            $key = mb_strtolower($group) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['group' => $group, 'role' => $role];
            if (count($out) > 200) {
                $errors[$field] = 'A maximum of 200 directory role mappings is supported.';
                break;
            }
        }
        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildConfig(array $input, ?TenantDirectoryDTO $existing, string $tenantId, string $now, array &$errors, bool $requireLive = false, bool $encryptPassword = true): array
    {
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], true) : ($existing?->enabled ?? true);
        $host = trim(Input::str($input, 'host', $existing?->host ?? '') ?? '');
        if ($host === '' || !preg_match('/^[A-Za-z0-9._:\-\[\]]+$/', $host)) {
            $errors['host'] = 'Enter a valid LDAP host name or IP address.';
        }
        $encryption = strtolower(trim(Input::str($input, 'encryption', $existing?->encryption ?? 'starttls') ?? 'starttls'));
        if (!in_array($encryption, ['ldaps', 'starttls', 'none'], true)) {
            $errors['encryption'] = 'Select LDAPS, StartTLS or none.';
            $encryption = 'starttls';
        }
        $defaultPort = $encryption === 'ldaps' ? 636 : 389;
        $portRaw = $input['port'] ?? $existing?->port ?? $defaultPort;
        $port = is_numeric($portRaw) ? (int) $portRaw : 0;
        if ($port < 1 || $port > 65535) {
            $errors['port'] = 'Enter a port between 1 and 65535.';
            $port = $defaultPort;
        }
        $tlsVerify = array_key_exists('tlsVerify', $input) ? Input::bool($input['tlsVerify'], true) : ($existing?->tlsVerify ?? true);
        $baseDn = trim(Input::str($input, 'baseDn', $existing?->baseDn ?? '') ?? '');
        if ($baseDn === '' || !preg_match('/^[A-Za-z0-9 _\-=,.+@\'()]+$/', $baseDn)) {
            $errors['baseDn'] = 'Enter the directory base DN (for example dc=example,dc=org).';
        }
        $bindDn = trim(Input::str($input, 'bindDn', $existing?->bindDn ?? '') ?? '');
        if (mb_strlen($bindDn) > 500) {
            $errors['bindDn'] = 'Bind DN must be 500 characters or fewer.';
        }
        $encrypted = $existing?->bindPasswordEncrypted ?? '';
        $passwordInput = $input['bindPassword'] ?? null;
        if (is_string($passwordInput) && $passwordInput !== '') {
            $encrypted = $encryptPassword ? Crypto::encrypt($passwordInput, $this->users->appSecret()) : 'validation-placeholder';
        }
        $userFilter = trim(Input::str($input, 'userFilter', $existing?->userFilter ?? '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))') ?? '');
        if ($userFilter === '' || !str_contains($userFilter, '{login}') || mb_strlen($userFilter) > 500) {
            $errors['userFilter'] = 'Enter an LDAP user filter containing the {login} placeholder.';
        }
        $attr = static function (string $key, string $default, ?string $fallback) use ($input, &$errors): string {
            $value = trim(Input::str($input, $key, $fallback ?? $default) ?? '');
            if ($value === '' || !preg_match('/^[A-Za-z][A-Za-z0-9;\-]*$/', $value)) {
                $errors[$key] = 'Enter a valid LDAP attribute name.';
                return $default;
            }
            return $value;
        };
        $nameAttribute = $attr('nameAttribute', 'displayName', $existing?->nameAttribute);
        $emailAttribute = $attr('emailAttribute', 'mail', $existing?->emailAttribute);
        $idAttribute = $attr('idAttribute', 'entryUUID', $existing?->idAttribute);
        $titleAttribute = $attr('titleAttribute', 'title', $existing?->titleAttribute);
        $phoneAttribute = $attr('phoneAttribute', 'telephoneNumber', $existing?->phoneAttribute);
        $locationAttribute = $attr('locationAttribute', 'physicalDeliveryOfficeName', $existing?->locationAttribute);
        $autoProvision = array_key_exists('autoProvision', $input) ? Input::bool($input['autoProvision'], true) : ($existing?->autoProvision ?? true);
        $defaultRole = Roles::canonical(trim(Input::str($input, 'defaultRole', $existing?->defaultRole ?? 'app:tiny_tickets:service_requester') ?? 'app:tiny_tickets:service_requester'));
        if ($defaultRole === '') {
            $defaultRole = 'app:tiny_tickets:service_requester';
        }
        if (!in_array($defaultRole, $this->assignableMappingRoles(), true)) {
            $errors['defaultRole'] = 'Select a valid non-administrative default role for directory users.';
            $defaultRole = 'app:tiny_tickets:service_requester';
        }
        $organisationName = trim(Input::str($input, 'organisationName', $existing?->organisationName ?? '') ?? '');
        if (mb_strlen($organisationName) > 120) {
            $errors['organisationName'] = 'Default customer organisation name must be 120 characters or fewer.';
        }
        $orgAttrRaw = trim(Input::str($input, 'organisationAttribute', $existing?->organisationAttribute ?? 'company') ?? '');
        if ($orgAttrRaw !== '' && preg_match('/^[A-Za-z][A-Za-z0-9;\-]*$/', $orgAttrRaw) !== 1) {
            $errors['organisationAttribute'] = 'Enter a valid LDAP attribute name, or leave blank to use the default organisation name.';
            $orgAttrRaw = 'company';
        }
        $groupAttribute = $attr('groupAttribute', 'memberOf', $existing?->groupAttribute);
        $roleMappings = $existing?->roleMappings ?? [];
        if (array_key_exists('roleMappings', $input)) {
            $roleMappings = $this->validateRoleMappings($input['roleMappings'], $errors, 'roleMappings');
        }

        return [
            'tenantId' => $tenantId,
            'enabled' => $enabled,
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'tlsVerify' => $tlsVerify,
            'baseDn' => $baseDn,
            'bindDn' => $bindDn,
            'bindPasswordEncrypted' => $encrypted,
            'userFilter' => $userFilter,
            'nameAttribute' => $nameAttribute,
            'emailAttribute' => $emailAttribute,
            'idAttribute' => $idAttribute,
            'titleAttribute' => $titleAttribute,
            'phoneAttribute' => $phoneAttribute,
            'locationAttribute' => $locationAttribute,
            'autoProvision' => $autoProvision,
            'defaultRole' => $defaultRole,
            'organisationName' => $organisationName,
            'organisationAttribute' => $orgAttrRaw,
            'groupAttribute' => $groupAttribute,
            'roleMappings' => $roleMappings,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function clientConfigFromArray(array $data, string $bindPassword): array
    {
        return [
            'host' => (string) $data['host'],
            'port' => (int) $data['port'],
            'encryption' => (string) $data['encryption'],
            'tlsVerify' => (bool) $data['tlsVerify'],
            'baseDn' => (string) $data['baseDn'],
            'bindDn' => (string) $data['bindDn'],
            'bindPassword' => $bindPassword,
            'userFilter' => (string) $data['userFilter'],
            'nameAttribute' => (string) $data['nameAttribute'],
            'emailAttribute' => (string) $data['emailAttribute'],
            'idAttribute' => (string) $data['idAttribute'],
            'titleAttribute' => (string) ($data['titleAttribute'] ?? 'title'),
            'phoneAttribute' => (string) ($data['phoneAttribute'] ?? 'telephoneNumber'),
            'locationAttribute' => (string) ($data['locationAttribute'] ?? 'physicalDeliveryOfficeName'),
            'groupAttribute' => (string) ($data['groupAttribute'] ?? 'memberOf'),
            'organisationAttribute' => (string) ($data['organisationAttribute'] ?? 'company'),
        ];
    }

    private function client(TenantDirectoryDTO $directory): LdapClient
    {
        return new LdapClient($this->clientConfigFromArray($directory->toArray(), $this->decryptPassword($directory->bindPasswordEncrypted)));
    }

    private function decryptPassword(string $encrypted): string
    {
        if ($encrypted === '') {
            return '';
        }
        try {
            return Crypto::decrypt($encrypted, $this->users->appSecret());
        } catch (\Throwable) {
            return '';
        }
    }
}
