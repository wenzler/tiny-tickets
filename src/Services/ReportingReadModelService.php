<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;

/**
 * Offline rebuild/verification helper for KPI reporting aggregates. Reports
 * remain live bounded queries; this stores a verifiable per-tenant snapshot
 * for offline checks and future scheduled/cached aggregates.
 */
final class ReportingReadModelService
{
    private const FILE = 'reporting_read_model.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ReportingService $reports,
    ) {
    }

    /** @return array<string, mixed> */
    public function rebuild(AuthContextDTO $ctx, array $params = []): array
    {
        $report = $this->reports->kpiReport($ctx, $params);
        $checksum = hash('sha256', json_encode($report['kpis'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $snapshot = [
            'tenantId' => $ctx->tenant->id,
            'generatedAt' => Dates::now(),
            'filters' => $report['filters'],
            'checksum' => $checksum,
            'kpis' => $report['kpis'],
            'scope' => [
                'driver' => $report['scope']['driver'],
                'rowLimit' => $report['scope']['rowLimit'],
                'truncated' => $report['scope']['truncated'],
                'datasets' => $report['scope']['datasets'],
            ],
            'rebuiltById' => $ctx->user->id,
        ];
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($snapshot): void {
            $doc['version'] = 1;
            $items = [];
            foreach (($doc['items'] ?? []) as $row) {
                if (is_array($row)) { $items[] = $row; }
            }
            $items[] = $snapshot;
            $doc['items'] = array_slice($items, -20);
        }, self::DEFAULT_DOC);
        return $snapshot;
    }

    /** @return array<string, mixed>|null */
    public function latest(string $tenantId): ?array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $rows = array_values(array_filter($doc['items'] ?? [], 'is_array'));
        if ($rows === []) {
            return null;
        }
        return $rows[count($rows) - 1];
    }

    /** @return array<string, mixed> */
    public function verify(AuthContextDTO $ctx, array $params = []): array
    {
        $stored = $this->latest($ctx->tenant->id);
        if ($stored === null) {
            return ['ok' => false, 'status' => 'missing', 'message' => 'No reporting read model snapshot exists for this tenant.'];
        }
        $live = $this->reports->kpiReport($ctx, $params);
        $checksum = hash('sha256', json_encode($live['kpis'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $ok = hash_equals((string) ($stored['checksum'] ?? ''), $checksum);
        return [
            'ok' => $ok,
            'status' => $ok ? 'verified' : 'mismatch',
            'storedChecksum' => (string) ($stored['checksum'] ?? ''),
            'currentChecksum' => $checksum,
            'storedGeneratedAt' => $stored['generatedAt'] ?? null,
            'filters' => $live['filters'],
        ];
    }
}
