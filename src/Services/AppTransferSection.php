<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\App;

/**
 * Declarative tenant transfer section owned by an app runtime provider.
 *
 * The engine handles phase selection, dry-run, dependency ordering, id-map
 * pre-planning, natural-key/upsert matching, reference remapping hooks,
 * tenant stamping, secret stripping, counters and save invocation. Closures
 * supply only domain mapping and persistence hooks.
 */
final class AppTransferSection
{
    /**
     * @param 'blueprint'|'transactions'|'deferred' $phase
     * @param string[] $dependsOn other section names that must be planned first
     * @param array<string,mixed>|null $metadata
     */
    public function __construct(
        public readonly string $name,
        public readonly string $phase,
        public readonly bool $fullOnly = false,
        public readonly bool $transactionsOnly = true,
        public readonly array $dependsOn = [],
        public readonly ?string $idPrefix = null,
        public readonly ?string $idMap = null,
        public readonly ?string $idField = 'id',
        public readonly bool $setTenantId = true,
        public readonly bool $stripSecrets = false,
        public readonly ?string $naturalKeyField = null,
        public readonly ?\Closure $naturalKey = null,
        public readonly ?\Closure $findExisting = null,
        public readonly ?\Closure $export = null,
        public readonly ?\Closure $plan = null,
        public readonly ?\Closure $existing = null,
        public readonly ?\Closure $prepare = null,
        public readonly ?\Closure $save = null,
        public readonly ?array $metadata = null,
    ) {
    }

    /** @return array<int,array<string,mixed>> */
    public function exportRows(App $app, string $tenantId, bool $full = false): array
    {
        if ($this->export === null) {
            return [];
        }
        $rows = ($this->export)($app, $tenantId, $full);
        $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        if ($this->stripSecrets) {
            $rows = array_map(static fn (array $row): array => AppTransferSanitizer::stripSecrets($row), $rows);
        }
        return $rows;
    }

    public function keyFor(array $row): ?string
    {
        if ($this->naturalKeyField !== null && $this->naturalKeyField !== '') {
            foreach (explode('.', $this->naturalKeyField) as $segment) {
                if (!is_array($row) || !array_key_exists($segment, $row)) {
                    return null;
                }
                $row = $row[$segment];
            }
            $value = trim((string) (is_scalar($row) ? $row : ''));
            return $value !== '' ? strtoupper($value) : null;
        }
        if ($this->naturalKey !== null) {
            $value = ($this->naturalKey)($row);
            $value = trim((string) (is_scalar($value) ? $value : ''));
            return $value !== '' ? strtoupper($value) : null;
        }
        return null;
    }

    /** Resolve a natural-key match or the raw id for deterministic planning. */
    public function existingId(AppTransferContext $context, array $row, ?string $oldId): ?string
    {
        if ($this->findExisting !== null) {
            $key = $this->keyFor($row);
            if ($key !== null) {
                $found = ($this->findExisting)($context, $key, $row);
                if (is_string($found) && $found !== '') {
                    return $found;
                }
            }
        }
        if ($this->existing !== null) {
            $found = ($this->existing)($context, $row);
            if (is_string($found) && $found !== '') {
                return $found;
            }
        }
        return $oldId;
    }
}
