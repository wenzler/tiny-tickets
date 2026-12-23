<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;

/**
 * Portable whole-tenant backup/restore. This is the only supported upgrade and
 * backend-switch path: restore always targets a fresh tenant volume/install;
 * there is no live/offline database schema migration or old-format reader.
 */
final class TenantBackupService
{
    public const FORMAT = 'tiny-tickets-tenant-backup';
    public const VERSION = 1;

    /**
     * Validate a portable backup package and return its tenant bundle.
     *
     * @param array<string, mixed> $package
     * @return array<string, mixed>
     */
    public static function validatePackage(array $package): array
    {
        if (($package['format'] ?? null) !== self::FORMAT || (int) ($package['version'] ?? 0) !== self::VERSION) {
            throw HttpException::validation(['package' => 'This file is not a supported tenant backup package.']);
        }
        $bundle = $package['bundle'] ?? null;
        if (!is_array($bundle)) {
            throw HttpException::validation(['package' => 'The backup package has no tenant bundle.']);
        }
        $expected = (string) ($package['checksum'] ?? '');
        if ($expected !== '' && !hash_equals($expected, hash('sha256', (string) json_encode($bundle, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)))) {
            throw HttpException::validation(['package' => 'Backup package checksum verification failed.']);
        }
        return $bundle;
    }

    public function __construct(
        private readonly TenantTransferService $transfer,
        private readonly TenantService $tenants,
        private readonly TenantStorageService $storage,
    ) {
    }

    /** @return array<string, mixed> */
    public function backup(AuthContextDTO $ctx, string $tenantId): array
    {
        $bundle = $this->transfer->export($ctx, $tenantId, [
            'mode' => 'full',
            'includeAttachments' => true,
        ]);
        $tenantSection = is_array($bundle['sections']['tenant'] ?? null) ? $bundle['sections']['tenant'] : [];
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'createdAt' => Dates::now(),
            'tenant' => [
                'name' => $tenantSection['name'] ?? '',
                'slug' => $tenantSection['slug'] ?? '',
            ],
            'bundle' => $bundle,
            'checksum' => hash('sha256', (string) json_encode($bundle, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
        ];
    }

    /** @return array<string, mixed> */
    public function restore(AuthContextDTO $ctx, array $package, array $options = []): array
    {
        if (!$ctx->isPlatformAdmin()) {
            throw HttpException::forbidden('Restoring a tenant backup requires a platform administrator.');
        }
        $bundle = self::validatePackage($package);
        $this->transfer->validateBundle($bundle);
        $sections = $bundle['sections'];
        $sourceTenant = is_array($sections['tenant'] ?? null) ? $sections['tenant'] : [];
        $slug = Input::str($options, 'slug', '') ?? '';
        if ($slug === '') {
            $base = Input::slugify(((string) ($sourceTenant['slug'] ?? 'tenant')) . '-restored');
            $slug = $base !== '' ? $base : 'tenant-restored';
            $suffix = 2;
            while ($this->tenants->all() !== [] && array_filter($this->tenants->all(), static fn ($t): bool => $t->slug === $slug) !== []) {
                $slug = substr($base, 0, 28) . '-' . $suffix;
                $suffix++;
            }
        }
        $domains = is_array($options['domains'] ?? null)
            ? array_values(array_map('strval', $options['domains']))
            : (is_array($sourceTenant['domains'] ?? null) ? array_values(array_map('strval', $sourceTenant['domains'])) : []);
        if (!is_array($options['domains'] ?? null) && $domains !== []) {
            $used = [];
            foreach ($this->tenants->all() as $existing) {
                foreach ($existing->domains as $host) {
                    $used[strtolower($host)] = true;
                }
            }
            $domains = array_values(array_filter($domains, static fn (string $host): bool => !isset($used[strtolower($host)])));
        }
        $payload = [
            'name' => Input::str($options, 'name', '') ?: ($sourceTenant['name'] ?? 'Restored tenant'),
            'slug' => $slug,
            'supportEmail' => $sourceTenant['supportEmail'] ?? null,
            'timezone' => $sourceTenant['timezone'] ?? 'UTC',
            'brandColor' => $sourceTenant['brandColor'] ?? '#4f8cff',
            'strictFourEyes' => (bool) ($sourceTenant['strictFourEyes'] ?? false),
            'domains' => $domains,
            'logoUrl' => $sourceTenant['logoUrl'] ?? null,
            'loginMessage' => $sourceTenant['loginMessage'] ?? null,
        ];
        $admin = is_array($options['admin'] ?? null) ? $options['admin'] : [];
        if ($admin !== []) {
            $payload['admin'] = $admin;
        }
        $tenant = $this->tenants->create($ctx, $payload);
        try {
            if (is_array($options['storage'] ?? null) && $options['storage'] !== []) {
                $this->storage->configure($ctx, $tenant->id, array_merge($options['storage'], [
                    'confirmStorageReset' => true,
                ]));
            }
            $result = $this->transfer->importInto($ctx, $tenant->id, $bundle, [
                'includeUsers' => true,
                'includeTransactions' => true,
                'dryRun' => false,
            ]);
        } catch (\Throwable $e) {
            try {
                $this->tenants->delete($ctx, $tenant->id, ['confirmSlug' => $tenant->slug]);
            } catch (\Throwable) {
            }
            throw $e;
        }
        return [
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug],
            'import' => $result,
        ];
    }
}
