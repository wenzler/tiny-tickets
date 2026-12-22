<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * One-time first-run wizard: creates the first tenant, its first support
 * group, the master administrator and the application secret. Everything is
 * serialised through a dedicated lock file so two simultaneous setup requests
 * cannot create duplicate workspaces.
 */
final class SetupService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly TenantRepositoryInterface $tenants,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly string $dataDir,
        private readonly ?MailQueueRepositoryInterface $mailQueues = null,
        private readonly ?DirectoryService $directories = null,
    ) {
    }

    public function isInitialized(): bool
    {
        return $this->users->isInitialized();
    }

    /** Public, non-sensitive metadata needed to render the setup form. */
    public function timezones(): array
    {
        return $this->config->timezones();
    }

    public function appName(): string
    {
        return $this->config->appName();
    }

    /**
     * @return array{user:UserDTO, tenant:TenantDTO, group:GroupDTO}
     */
    public function complete(array $input): array
    {
        $lockPath = rtrim($this->dataDir, '/') . '/setup.lock';
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            throw new RuntimeException('Unable to open setup lock file.');
        }
        @chmod($lockPath, 0660);
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new RuntimeException('Unable to acquire setup lock.');
        }

        try {
            if ($this->users->isInitialized()) {
                throw HttpException::conflict('This installation has already been set up.', 'already_initialized');
            }

            $errors = [];
            $tenantName = Input::str($input, 'tenantName', '') ?? '';
            if (mb_strlen($tenantName) < 2 || mb_strlen($tenantName) > 100) {
                $errors['tenantName'] = 'Organisation name must be between 2 and 100 characters.';
            }

            $slug = strtolower(Input::str($input, 'tenantSlug', '') ?? '');
            if ($slug === '') {
                $slug = Input::slugify($tenantName);
            }
            if (!Input::isSlug($slug)) {
                $errors['tenantSlug'] = 'Use 2-32 lowercase letters, numbers or hyphens; start and end with a letter or number.';
            } elseif ($this->tenants->findBySlug($slug) !== null) {
                $errors['tenantSlug'] = 'This slug is already in use.';
            }

            $supportEmail = strtolower(Input::str($input, 'supportEmail', '') ?? '');
            if ($supportEmail !== '' && !Input::isEmail($supportEmail)) {
                $errors['supportEmail'] = 'Enter a valid service desk email address or leave this blank.';
            }

            $mailQueueEmail = strtolower(Input::str($input, 'mailQueueEmail', '') ?? '');
            if ($mailQueueEmail !== '' && !Input::isEmail($mailQueueEmail)) {
                $errors['mailQueueEmail'] = 'Enter a valid notification mailbox address or leave this blank.';
            }

            $authBackend = strtolower(Input::str($input, 'authBackend', 'local') ?? 'local');
            if (!in_array($authBackend, ['local', 'ldap'], true)) {
                $errors['authBackend'] = 'Select local accounts or LDAP / Active Directory.';
            }
            $directoryInput = [];
            if ($authBackend === 'ldap') {
                $directoryInput = [
                    'enabled' => true,
                    'host' => Input::str($input, 'ldapHost', '') ?? '',
                    'port' => $input['ldapPort'] ?? ((Input::str($input, 'ldapEncryption', 'starttls') ?? 'starttls') === 'ldaps' ? 636 : 389),
                    'encryption' => Input::str($input, 'ldapEncryption', 'starttls') ?? 'starttls',
                    'tlsVerify' => array_key_exists('ldapTlsVerify', $input) ? Input::bool($input['ldapTlsVerify'], true) : true,
                    'baseDn' => Input::str($input, 'ldapBaseDn', '') ?? '',
                    'bindDn' => Input::str($input, 'ldapBindDn', '') ?? '',
                    'bindPassword' => (string) ($input['ldapBindPassword'] ?? ''),
                    'userFilter' => Input::str($input, 'ldapUserFilter', '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))') ?? '',
                ];
                if ($this->directories !== null && $errors === []) {
                    try {
                        $this->directories->validateForSetup($directoryInput);
                    } catch (HttpException $e) {
                        foreach (($e->details['fields'] ?? []) as $key => $message) {
                            $errors['ldap' . ucfirst($key)] = $message;
                        }
                        if (($e->details['fields'] ?? []) === []) {
                            $errors['authBackend'] = $e->getMessage();
                        }
                    }
                }
            }

            $timezone = Input::str($input, 'timezone', 'UTC') ?? 'UTC';
            if (!in_array($timezone, $this->config->timezones(), true)) {
                $errors['timezone'] = 'Select a supported timezone.';
            }

            $adminName = Input::str($input, 'adminName', '') ?? '';
            if (mb_strlen($adminName) < 2 || mb_strlen($adminName) > 100) {
                $errors['adminName'] = 'Full name must be between 2 and 100 characters.';
            }

            $adminEmail = strtolower(Input::str($input, 'adminEmail', '') ?? '');
            if (!Input::isEmail($adminEmail)) {
                $errors['adminEmail'] = 'Enter a valid work email address.';
            } elseif ($this->users->findByEmail($adminEmail) !== null) {
                $errors['adminEmail'] = 'This email address is already registered.';
            }

            $adminPassword = (string) ($input['adminPassword'] ?? '');
            $problem = Input::passwordProblem($adminPassword);
            if ($problem !== null) {
                $errors['adminPassword'] = $problem;
            }
            if (array_key_exists('adminPasswordConfirm', $input) && (string) $input['adminPasswordConfirm'] !== $adminPassword) {
                $errors['adminPasswordConfirm'] = 'Passwords do not match.';
            }

            $groupName = Input::str($input, 'groupName', '') ?? '';
            if (mb_strlen($groupName) < 2 || mb_strlen($groupName) > 80) {
                $errors['groupName'] = 'Support group name must be between 2 and 80 characters.';
            }
            $groupDescription = Input::str($input, 'groupDescription', '') ?? '';
            if (mb_strlen($groupDescription) > 500) {
                $errors['groupDescription'] = 'Description must be 500 characters or fewer.';
            }

            $groupCode = strtoupper(trim(Input::str($input, 'groupCode', '') ?? ''));
            if ($groupCode !== '' && preg_match('/^[A-Z0-9][A-Z0-9-]{0,19}$/', $groupCode) !== 1) {
                $errors['groupCode'] = 'Use 1-20 letters, numbers or hyphens; start with a letter or number.';
            }

            if ($errors !== []) {
                throw HttpException::validation($errors);
            }

            $now = Dates::now();
            $tenant = new TenantDTO(
                id: Ids::new('ten'),
                name: $tenantName,
                slug: $slug,
                supportEmail: $supportEmail !== '' ? $supportEmail : null,
                timezone: $timezone,
                brandColor: '#4f8cff',
                createdAt: $now,
                updatedAt: $now,
            );

            $code = $groupCode;
            if ($code === '') {
                $code = substr(strtoupper(Input::slugify($groupName, '-')), 0, 20);
                if ($code === '') {
                    $code = 'SERVICE-DESK';
                }
            }
            $group = new GroupDTO(
                id: Ids::new('grp'),
                tenantId: $tenant->id,
                name: $groupName,
                code: $code,
                description: $groupDescription,
                email: null,
                routingStrategy: 'round_robin',
                routingCursor: 0,
                active: true,
                createdAt: $now,
                updatedAt: $now,
            );

            // Master administrators are global installation accounts above
            // tenants; they are not members of the first tenant or its group.
            $admin = new UserDTO(
                id: Ids::new('usr'),
                tenantId: null,
                name: $adminName,
                email: $adminEmail,
                title: '',
                passwordHash: password_hash($adminPassword, PASSWORD_DEFAULT),
                roles: [Roles::MASTER],
                groupIds: [],
                active: true,
                createdAt: $now,
                updatedAt: $now,
                lastLoginAt: null,
                assignments: [new RoleAssignmentDTO(Roles::MASTER, RoleAssignmentDTO::SCOPE_GLOBAL, null)],
            );

            $this->tenants->save($tenant);
            $this->groups->save($group);
            try {
                $this->users->initialize($admin, Ids::token(32), $now);
            } catch (RuntimeException $e) {
                if ($e->getMessage() === 'already_initialized') {
                    throw HttpException::conflict('This installation has already been set up.', 'already_initialized');
                }
                throw $e;
            }
            if ($authBackend === 'ldap' && $this->directories !== null) {
                $this->directories->createForSetup($tenant->id, $directoryInput);
            }
            if ($this->mailQueues !== null) {
                $queueEmail = $mailQueueEmail !== '' ? $mailQueueEmail : 'no-reply@' . $slug . '.example';
                $this->mailQueues->save(new MailQueueDTO(
                    id: Ids::new('mq'),
                    tenantId: $tenant->id,
                    name: $tenant->name . ' notifications',
                    email: $queueEmail,
                    enabled: true,
                    createdAt: $now,
                    updatedAt: $now,
                    isDefault: true,
                    outboundEnabled: true,
                    inboundEnabled: false,
                ));
            }

            return ['user' => $admin, 'tenant' => $tenant, 'group' => $group];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
