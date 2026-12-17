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
use TinyTickets\Support\Roles;

/**
 * Per-tenant LDAP / Active Directory configuration, user lookup and
 * credential verification. Only master administrators may change a tenant's
 * directory connection; tenant administrators can look up directory users
 * once it is configured.
 */
final class DirectoryService
{
    public function __construct(
        private readonly TenantDirectoryRepositoryInterface $directories,
        private readonly UserRepositoryInterface $users,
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
        );
        $this->directories->save($directory);
        return $directory;
    }

    public function save(AuthContextDTO $ctx, string $tenantId, array $input): TenantDirectoryDTO
    {
        $this->requireMaster($ctx);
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
        );
        $this->directories->save($directory);
        return $directory;
    }

    /** @return array{ok:bool, message:string} */
    public function test(AuthContextDTO $ctx, string $tenantId, ?array $input = null): array
    {
        $this->requireMaster($ctx);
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
     * @return array<int, array{dn:string, name:string, email:string}>
     */
    public function lookup(AuthContextDTO $ctx, string $query): array
    {
        if (!$ctx->isMasterAdmin() && !$ctx->can('admin.users')) {
            throw HttpException::forbidden('You do not have permission to search the directory.');
        }
        $directory = $this->directories->find($ctx->tenant->id);
        if ($directory === null || !$directory->enabled) {
            throw HttpException::conflict('No enabled LDAP / Active Directory connection is configured for this tenant.', 'directory_not_configured');
        }
        $client = $this->client($directory);
        return $client->lookup($query, 20);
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
            'createdAt' => $directory->createdAt,
            'updatedAt' => $directory->updatedAt,
        ];
    }

    private function requireRead(AuthContextDTO $ctx, string $tenantId): void
    {
        if ($ctx->isMasterAdmin()) {
            return;
        }
        if ($ctx->tenant->id !== $tenantId || !$ctx->can('admin.users')) {
            throw HttpException::forbidden('Only master administrators can view directory connections.');
        }
    }

    private function requireMaster(AuthContextDTO $ctx): void
    {
        if (!$ctx->isMasterAdmin()) {
            throw HttpException::forbidden('Only master administrators can configure LDAP / Active Directory connections.');
        }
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
