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

    public function create(AuthContextDTO $ctx, array $input): TenantDTO
    {
        if (!$ctx->isMasterAdmin()) {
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
        $allowed = $ctx->isMasterAdmin() || ($ctx->can('admin.tenant') && $ctx->tenant->id === $id);
        if (!$allowed) {
            throw HttpException::forbidden('You may only edit your own organisation settings.');
        }
        $tenant = $this->persist($input, $existing, Dates::now());
        $this->tenants->save($tenant);
        return $tenant;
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
                $errors['slug'] = 'Use 2–32 lowercase letters, numbers or hyphens; start and end with a letter or number.';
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
        );
    }
}
