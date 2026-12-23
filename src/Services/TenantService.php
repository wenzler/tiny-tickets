<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

final class TenantService
{
    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly ItsmConfig $config,
        private readonly ?MailQueueRepositoryInterface $mailQueues = null,
        private readonly ?TenantDeletionService $deletion = null,
        private readonly ?AuthorizationService $authorization = null,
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
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'core_tenant', 'read', CorePolicies::tenantObject($ctx->tenant->id, $ctx->tenant->id));
        }
        return $ctx->isMasterAdmin() || $ctx->can('core:admin.tenant');
    }

    public function create(AuthContextDTO $ctx, array $input): TenantDTO
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_tenant', 'create', CorePolicies::tenantObject($ctx->tenant->id, 'new'))
            : $ctx->isMasterAdmin();
        if (!$allowed) {
            throw HttpException::forbidden('Only master administrators can create tenants.');
        }
        $now = Dates::now();
        $tenant = $this->persist($input, null, $now);
        $this->tenants->save($tenant);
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
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_tenant', 'update', CorePolicies::tenantObject($id, $id))
            : ($ctx->isMasterAdmin() || ($ctx->can('core:admin.tenant') && $ctx->tenant->id === $id));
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
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_tenant', 'delete', CorePolicies::tenantObject($id, $id))
            : $ctx->isMasterAdmin();
        if (!$allowed) {
            throw HttpException::forbidden('Only master administrators can delete tenants.');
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
        );
    }
}
