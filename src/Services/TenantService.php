<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Dto\RoleAssignmentDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

final class TenantService
{
    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly ItsmConfig $config,
        private readonly ?MailQueueRepositoryInterface $mailQueues = null,
        private readonly ?TenantDeletionService $deletion = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?UserRepositoryInterface $users = null,
    ) {
    }

    /** @return TenantDTO[] */
    public function all(): array
    {
        return $this->tenants->all();
    }

    public function find(string $id): ?TenantDTO
    {
        return $this->tenants->find($id);
    }

    public function canRead(AuthContextDTO $ctx): bool
    {
        if ($ctx->isPlatformAdmin()) {
            return true;
        }
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'core_tenant', 'read', CorePolicies::tenantObject($ctx->tenant->id, $ctx->tenant->id));
        }
        return $ctx->isMasterAdmin() || $ctx->can('core:admin.tenant');
    }

    public function create(AuthContextDTO $ctx, array $input): TenantDTO
    {
        $allowed = $ctx->isPlatformAdmin() || ($this->authorization !== null
            ? $this->authorization->can($ctx, 'core_tenant', 'create', CorePolicies::tenantObject($ctx->tenant->id, 'new'))
            : false);
        if (!$allowed) {
            throw HttpException::forbidden('Only platform administrators can create tenants.');
        }
        $now = Dates::now();
        $initialAdmin = $this->initialAdminInput($input);
        $tenant = $this->persist($input, null, $now);
        $this->tenants->save($tenant);
        if ($initialAdmin !== null && $this->users !== null) {
            $this->users->save(new UserDTO(
                id: Ids::new('usr'),
                tenantId: $tenant->id,
                name: $initialAdmin['name'],
                email: $initialAdmin['email'],
                title: 'Tenant Administrator',
                passwordHash: password_hash($initialAdmin['password'], PASSWORD_DEFAULT),
                roles: [Roles::TENANT_ADMIN],
                groupIds: [],
                active: true,
                createdAt: $now,
                updatedAt: $now,
                lastLoginAt: null,
                assignments: [new RoleAssignmentDTO(Roles::TENANT_ADMIN, RoleAssignmentDTO::SCOPE_TENANT, null)],
            ));
        }
        if ($this->mailQueues !== null && $this->mailQueues->forTenant($tenant->id) === []) {
            $this->mailQueues->save(new MailQueueDTO(
                id: Ids::new('mq'),
                tenantId: $tenant->id,
                name: $tenant->name . ' notifications',
                email: 'no-reply@' . $tenant->slug . '.example',
                enabled: true,
                createdAt: $now,
                updatedAt: $now,
                isDefault: true,
                outboundEnabled: true,
                inboundEnabled: false,
            ));
        }
        return $tenant;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): TenantDTO
    {
        $existing = $this->tenants->find($id);
        if ($existing === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        $allowed = $ctx->isPlatformAdmin() || ($this->authorization !== null
            ? $this->authorization->can($ctx, 'core_tenant', 'update', CorePolicies::tenantObject($id, $id))
            : ($ctx->can('core:admin.tenant') && $ctx->tenant->id === $id));
        if (!$allowed) {
            throw HttpException::forbidden('You may only edit your own organisation settings.');
        }
        $tenant = $this->persist($input, $existing, Dates::now());
        $this->tenants->save($tenant);
        return $tenant;
    }

    /**
     * Permanently delete a tenant and all tenant-scoped data (users, groups,
     * CIs, tickets, changes, problems, service requests, knowledge, SLA,
     * categories/lists, mail records, counters and attachment blobs).
     *
     * @return array<string,mixed> deletion summary
     */
    public function delete(AuthContextDTO $ctx, string $id, array $input): array
    {
        $allowed = $ctx->isPlatformAdmin() || ($this->authorization !== null
            ? $this->authorization->can($ctx, 'core_tenant', 'delete', CorePolicies::tenantObject($id, $id))
            : false);
        if (!$allowed) {
            throw HttpException::forbidden('Only platform administrators can delete tenants.');
        }
        $existing = $this->tenants->find($id);
        if ($existing === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        if ($ctx->tenant->id === $id) {
            throw HttpException::conflict('Switch to another workspace before deleting this tenant.', 'tenant_active');
        }
        $all = $this->tenants->all();
        if (count($all) <= 1) {
            throw HttpException::conflict('The last tenant cannot be deleted.', 'tenant_last');
        }
        $confirm = Input::str($input, 'confirmSlug', '') ?? '';
        if ($confirm === '' || strcasecmp($confirm, $existing->slug) !== 0) {
            throw HttpException::validation(['confirmSlug' => 'Type the tenant slug to confirm permanent deletion.']);
        }
        if ($this->deletion === null) {
            throw new HttpException(500, 'tenant_delete_unavailable', 'Tenant deletion is not configured.');
        }
        $removed = $this->deletion->purgeTenantData($id);
        $this->tenants->delete($id);
        return ['id' => $id, 'name' => $existing->name, 'slug' => $existing->slug, 'removed' => $removed];
    }

    /** @return array{name:string,email:string,password:string}|null */
    private function initialAdminInput(array $input): ?array
    {
        $admin = is_array($input['admin'] ?? null) ? $input['admin'] : [];
        $name = trim((string) ($admin['name'] ?? $input['adminName'] ?? ''));
        $email = strtolower(trim((string) ($admin['email'] ?? $input['adminEmail'] ?? '')));
        $password = (string) ($admin['password'] ?? $input['adminPassword'] ?? '');
        if ($name === '' && $email === '' && $password === '') {
            return null;
        }
        $errors = [];
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['adminName'] = 'Tenant administrator name must be between 2 and 100 characters.';
        }
        if (!Input::isEmail($email)) {
            $errors['adminEmail'] = 'Enter a valid tenant administrator email address.';
        } elseif ($this->users !== null) {
            foreach ($this->users->findAllByEmail($email) as $owner) {
                if ($owner->tenantId === null) {
                    $errors['adminEmail'] = 'This email address belongs to a platform administrator.';
                    break;
                }
            }
        }
        $problem = Input::passwordProblem($password);
        if ($problem !== null) {
            $errors['adminPassword'] = $problem;
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return ['name' => $name, 'email' => $email, 'password' => $password];
    }

    private function persist(array $input, ?TenantDTO $existing, string $now): TenantDTO
    {
        $isCreate = $existing === null;
        $errors = [];

        $name = Input::has($input, 'name') || $isCreate ? (Input::str($input, 'name', '') ?? '') : $existing->name;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Tenant name must be between 2 and 100 characters.';
        }

        $slug = $existing?->slug ?? '';
        if (Input::has($input, 'slug') || $isCreate) {
            $rawSlug = Input::str($input, 'slug', '') ?? '';
            if ($rawSlug === '' && $isCreate) {
                $rawSlug = Input::slugify($name);
            }
            $slug = strtolower($rawSlug);
            if (!Input::isSlug($slug)) {
                $errors['slug'] = 'Use 2-32 lowercase letters, numbers or hyphens; start and end with a letter or number.';
            }
        }
        if (!isset($errors['slug']) && $slug !== '') {
            $owner = $this->tenants->findBySlug($slug);
            if ($owner !== null && $owner->id !== $existing?->id) {
                $errors['slug'] = 'This slug is already used by another tenant.';
            }
        }

        $supportEmail = $existing?->supportEmail;
        if (Input::has($input, 'supportEmail') || $isCreate) {
            $candidate = strtolower(Input::str($input, 'supportEmail', '') ?? '');
            if ($candidate === '') {
                $supportEmail = null;
            } elseif (!Input::isEmail($candidate)) {
                $errors['supportEmail'] = 'Enter a valid email address or leave this blank.';
            } else {
                $supportEmail = $candidate;
            }
        }

        $timezone = $existing?->timezone ?? 'UTC';
        if (Input::has($input, 'timezone') || $isCreate) {
            $candidate = Input::str($input, 'timezone', 'UTC') ?? 'UTC';
            if (!in_array($candidate, $this->config->timezones(), true)) {
                $errors['timezone'] = 'Select a supported timezone.';
            } else {
                $timezone = $candidate;
            }
        }

        $brandColor = $existing?->brandColor ?? '#4f8cff';
        if (Input::has($input, 'brandColor') || $isCreate) {
            $candidate = Input::str($input, 'brandColor', '#4f8cff') ?? '#4f8cff';
            if (!Input::isColor($candidate)) {
                $errors['brandColor'] = 'Use a six-digit hex colour such as #4f8cff.';
            } else {
                $brandColor = strtolower($candidate);
            }
        }

        $strictFourEyes = $existing?->strictFourEyes ?? false;
        if (Input::has($input, 'strictFourEyes')) {
            $strictFourEyes = Input::bool($input['strictFourEyes'], false);
        }

        $domains = $existing?->domains ?? [];
        if (Input::has($input, 'domains')) {
            $rawDomains = is_array($input['domains']) ? $input['domains'] : preg_split('/[\s,]+/', (string) $input['domains']);
            $domains = [];
            foreach ($rawDomains ?: [] as $candidate) {
                $host = strtolower(trim((string) $candidate));
                if ($host === '') {
                    continue;
                }
                if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host) !== 1) {
                    $errors['domains'] = 'Enter valid host names such as support.example.com.';
                    break;
                }
                if (!in_array($host, $domains, true)) {
                    $domains[] = $host;
                }
            }
        }
        if (!isset($errors['domains']) && $domains !== []) {
            foreach ($this->tenants->all() as $other) {
                if ($other->id === $existing?->id) {
                    continue;
                }
                foreach ($domains as $host) {
                    if (in_array($host, $other->domains, true)) {
                        $errors['domains'] = 'Domain ' . $host . ' is already assigned to another tenant.';
                        break 2;
                    }
                }
            }
        }
        $logoUrl = $existing?->logoUrl;
        if (Input::has($input, 'logoUrl')) {
            $candidate = trim((string) ($input['logoUrl'] ?? ''));
            if ($candidate === '') {
                $logoUrl = null;
            } elseif (mb_strlen($candidate) > 500 || preg_match('#^(https?://|/)#i', $candidate) !== 1) {
                $errors['logoUrl'] = 'Enter an https URL or an absolute site path for the logo.';
            } else {
                $logoUrl = $candidate;
            }
        }
        $loginMessage = $existing?->loginMessage;
        if (Input::has($input, 'loginMessage')) {
            $candidate = trim((string) ($input['loginMessage'] ?? ''));
            if (mb_strlen($candidate) > 500) {
                $errors['loginMessage'] = 'Login message must be 500 characters or fewer.';
            } else {
                $loginMessage = $candidate !== '' ? $candidate : null;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        return new TenantDTO(
            id: $existing?->id ?? Ids::new('ten'),
            name: $name,
            slug: $slug,
            supportEmail: $supportEmail,
            timezone: $timezone,
            brandColor: $brandColor,
            createdAt: $existing?->createdAt ?? $now,
            updatedAt: $now,
            strictFourEyes: $strictFourEyes,
            domains: $domains,
            logoUrl: $logoUrl,
            loginMessage: $loginMessage,
            storage: $existing?->storage ?? [],
        );
    }
}
