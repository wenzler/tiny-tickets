<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Tenant resource quotas and per-minute API rate limits. Global defaults come
 * from config/itsm/quotas.json; tenant overrides live in tenant_quotas.json
 * (safe configuration export/import). 0 disables a limit.
 */
final class TenantQuotaService
{
    public const FILE = 'tenant_quotas.json';
    private const RATE_FILE = 'tenant_rate_limits.json';
    private const OVERRIDE_KEYS = [
        'maxUsers', 'maxTickets', 'maxAttachments', 'maxAttachmentBytes',
        'maxStorageBytes', 'apiRequestsPerMinute', 'scimRequestsPerMinute',
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ItsmConfig $config,
        private readonly UserRepositoryInterface $users,
        private readonly AttachmentRepositoryInterface $attachments,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<string,int> */
    public function defaults(): array
    {
        $cfg = $this->config->get('quotas', []);
        $defaults = is_array($cfg) && is_array($cfg['defaults'] ?? null) ? $cfg['defaults'] : [];
        $out = [];
        foreach (self::OVERRIDE_KEYS as $key) {
            $out[$key] = max(0, (int) ($defaults[$key] ?? 0));
        }
        return $out;
    }

    /** @return array<string,int> */
    public function overrides(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, ['version' => 1, 'limits' => []]);
        $raw = is_array($doc['limits'] ?? null) ? $doc['limits'] : [];
        $out = [];
        foreach (self::OVERRIDE_KEYS as $key) {
            if (array_key_exists($key, $raw) && is_numeric($raw[$key])) {
                $out[$key] = max(0, (int) $raw[$key]);
            }
        }
        return $out;
    }

    /** @return array<string,int> */
    public function limits(string $tenantId): array
    {
        return array_replace($this->defaults(), $this->overrides($tenantId));
    }

    /** @return array<string,int> */
    public function usage(string $tenantId): array
    {
        $users = count($this->users->forTenant($tenantId));
        $tickets = 0;
        if ($this->store->tenantFileExists($tenantId, 'tickets.json')) {
            $doc = $this->store->readTenant($tenantId, 'tickets.json', ['version' => 1, 'items' => []]);
            $tickets += count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
        }
        foreach ($this->store->tenantArchiveFiles($tenantId, 'tickets') as $rel) {
            if ($this->store->tenantFileExists($tenantId, $rel)) {
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                $tickets += count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
            }
        }
        $attachmentCount = 0;
        $attachmentBytes = 0;
        foreach ($this->attachments->forTenant($tenantId) as $attachment) {
            $attachmentCount++;
            $attachmentBytes += max(0, $attachment->sizeBytes);
        }
        return [
            'users' => $users,
            'tickets' => $tickets,
            'attachments' => $attachmentCount,
            'attachmentBytes' => $attachmentBytes,
            'storageBytes' => $this->storageBytes($tenantId, $attachmentBytes),
        ];
    }

    private function storageBytes(string $tenantId, int $attachmentBytes): int
    {
        $dir = $this->store->tenantDirectory($tenantId);
        $disk = 0;
        if (is_dir($dir)) {
            try {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    if ($file->isFile() && !str_ends_with($file->getFilename(), '.lock')) {
                        $disk += max(0, (int) $file->getSize());
                    }
                }
            } catch (\Throwable) {
                $disk = 0;
            }
        }
        return max($disk, $attachmentBytes);
    }

    public function assertCanCreateUser(string $tenantId, int $additional = 1): void
    {
        $limit = (int) ($this->limits($tenantId)['maxUsers'] ?? 0);
        if ($limit <= 0) {
            return;
        }
        $usage = count($this->users->forTenant($tenantId));
        if ($usage + $additional > $limit) {
            throw new HttpException(422, 'quota_exceeded', sprintf('Tenant user quota exceeded (%d/%d).', $usage, $limit), [
                'quota' => 'maxUsers', 'limit' => $limit, 'usage' => $usage,
            ]);
        }
    }

    public function assertCanCreateTicket(string $tenantId, int $additional = 1): void
    {
        $limit = (int) ($this->limits($tenantId)['maxTickets'] ?? 0);
        if ($limit <= 0) {
            return;
        }
        $usage = $this->usage($tenantId)['tickets'];
        if ($usage + $additional > $limit) {
            throw new HttpException(422, 'quota_exceeded', sprintf('Tenant incident quota exceeded (%d/%d).', $usage, $limit), [
                'quota' => 'maxTickets', 'limit' => $limit, 'usage' => $usage,
            ]);
        }
    }

    public function assertCanStoreAttachment(string $tenantId, int $bytes, int $additionalCount = 1): void
    {
        $limits = $this->limits($tenantId);
        $attachmentCount = 0;
        $attachmentBytes = 0;
        foreach ($this->attachments->forTenant($tenantId) as $attachment) {
            $attachmentCount++;
            $attachmentBytes += max(0, $attachment->sizeBytes);
        }
        $maxCount = (int) ($limits['maxAttachments'] ?? 0);
        if ($maxCount > 0 && $attachmentCount + $additionalCount > $maxCount) {
            throw new HttpException(422, 'quota_exceeded', sprintf('Tenant attachment quota exceeded (%d/%d).', $attachmentCount, $maxCount), [
                'quota' => 'maxAttachments', 'limit' => $maxCount, 'usage' => $attachmentCount,
            ]);
        }
        $maxBytes = (int) ($limits['maxAttachmentBytes'] ?? 0);
        if ($maxBytes > 0 && $attachmentBytes + $bytes > $maxBytes) {
            throw new HttpException(422, 'quota_exceeded', sprintf('Tenant attachment storage quota exceeded (%d/%d bytes).', $attachmentBytes, $maxBytes), [
                'quota' => 'maxAttachmentBytes', 'limit' => $maxBytes, 'usage' => $attachmentBytes,
            ]);
        }
        $maxStorage = (int) ($limits['maxStorageBytes'] ?? 0);
        if ($maxStorage > 0 && $this->storageBytes($tenantId, $attachmentBytes) + $bytes > $maxStorage) {
            throw new HttpException(422, 'quota_exceeded', sprintf('Tenant storage quota exceeded (%d/%d bytes).', $this->storageBytes($tenantId, $attachmentBytes), $maxStorage), [
                'quota' => 'maxStorageBytes', 'limit' => $maxStorage, 'usage' => $this->storageBytes($tenantId, $attachmentBytes),
            ]);
        }
    }

    public function consumeRequest(string $tenantId, string $category = 'api'): void
    {
        if ($this->store->isReadOnly()) {
            return;
        }
        $limits = $this->limits($tenantId);
        $limit = (int) ($limits[$category === 'scim' ? 'scimRequestsPerMinute' : 'apiRequestsPerMinute'] ?? 0);
        if ($limit <= 0) {
            return;
        }
        $now = time();
        $window = intdiv($now, 60);
        $key = $tenantId . '|' . $category . '|' . $window;
        $count = (int) $this->store->mutate(self::RATE_FILE, static function (array &$doc) use ($key, $window): int {
            $doc['version'] = 1;
            $buckets = is_array($doc['buckets'] ?? null) ? $doc['buckets'] : [];
            $kept = [];
            foreach ($buckets as $bucketKey => $value) {
                $parts = explode('|', (string) $bucketKey);
                if ((int) (end($parts) ?: 0) >= $window - 1) {
                    $kept[(string) $bucketKey] = (int) $value;
                }
            }
            $kept[$key] = ($kept[$key] ?? 0) + 1;
            $doc['buckets'] = $kept;
            return $kept[$key];
        }, ['version' => 1, 'buckets' => []]);
        if ($count > $limit) {
            $retry = max(1, 60 - ($now % 60));
            throw new HttpException(429, 'rate_limited', sprintf('Tenant API rate limit exceeded (%d requests per minute).', $limit), [
                'category' => $category, 'limit' => $limit, 'retryAfterSeconds' => $retry,
            ], ['Retry-After' => (string) $retry]);
        }
    }

    /** @return array<string,mixed> */
    public function getConfig(AuthContextDTO $ctx, string $tenantId): array
    {
        $this->requireRead($ctx, $tenantId);
        return [
            'limits' => $this->limits($tenantId),
            'defaults' => $this->defaults(),
            'overrides' => $this->overrides($tenantId),
            'usage' => $this->usage($tenantId),
            'keys' => self::OVERRIDE_KEYS,
            'access' => $this->authorization?->accessMap($ctx, 'core_quota', CorePolicies::tenantObject($tenantId, 'quotas')) ?? [],
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function saveConfig(AuthContextDTO $ctx, string $tenantId, array $input): array
    {
        $this->requireConfigure($ctx, $tenantId);
        if ($this->store->isReadOnly()) {
            throw new HttpException(403, 'read_only', 'This deployment is read-only.');
        }
        $raw = is_array($input['limits'] ?? null) ? $input['limits'] : $input;
        $defaults = $this->defaults();
        $overrides = [];
        $errors = [];
        foreach (self::OVERRIDE_KEYS as $key) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $value = $raw[$key];
            if ($value === null || $value === '') {
                continue;
            }
            $int = Input::int($value, null);
            if ($int === null || $int < 0 || $int > 1_099_511_627_776) {
                $errors[$key] = 'Enter a non-negative whole number (0 disables the limit).';
                continue;
            }
            if ($int !== (int) ($defaults[$key] ?? 0)) {
                $overrides[$key] = $int;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($overrides): void {
            $doc = ['version' => 1, 'limits' => $overrides];
        }, ['version' => 1, 'limits' => []]);
        return $this->getConfig($ctx, $tenantId);
    }

    /** @return array<string,int> */
    public function exportForTransfer(string $tenantId): array
    {
        return $this->overrides($tenantId);
    }

    /** @param array<string,mixed> $rows @return array{imported:bool,warnings:array<int,string>} */
    public function importForTransfer(string $tenantId, array $rows, bool $dryRun = false): array
    {
        $clean = [];
        foreach (self::OVERRIDE_KEYS as $key) {
            if (array_key_exists($key, $rows) && is_numeric($rows[$key])) {
                $int = max(0, (int) $rows[$key]);
                if ($int <= 1_099_511_627_776) {
                    $clean[$key] = $int;
                }
            }
        }
        if (!$dryRun) {
            $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($clean): void {
                $doc = ['version' => 1, 'limits' => $clean];
            }, ['version' => 1, 'limits' => []]);
        }
        return ['imported' => true, 'warnings' => []];
    }

    private function requireRead(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_quota', 'read', CorePolicies::tenantObject($tenantId, 'quotas'))
            : ($ctx->isMasterAdmin() || $ctx->canAny(['core:admin.tenant', 'core:admin.users']));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view tenant quotas.');
        }
    }

    private function requireConfigure(AuthContextDTO $ctx, string $tenantId): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_quota', 'configure', CorePolicies::tenantObject($tenantId, 'quotas'))
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.tenant'));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to configure tenant quotas.');
        }
    }
}
