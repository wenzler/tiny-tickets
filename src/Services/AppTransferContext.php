<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\App;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Shared mutable state for one tenant import/clone operation. Provider
 * transfer handlers plan and consume identifier maps through this object so
 * the kernel orchestrator never needs app-specific switches.
 */
final class AppTransferContext
{
    /** @var array<string, array<string, string>> */
    public array $maps = [
        'group' => [],
        'user' => [],
        'asset' => [],
        'project' => [],
        'drawer' => [],
        'connector' => [],
        'org' => [],
        'contact' => [],
        'site' => [],
        'contract' => [],
        'sprint' => [],
        'workItem' => [],
        'template' => [],
        'window' => [],
        'catalog' => [],
        'knowledge' => [],
        'ticket' => [],
        'ticketNumber' => [],
        'change' => [],
        'problem' => [],
        'serviceRequest' => [],
        'feedback' => [],
        'pir' => [],
        'release' => [],
        'drawerNode' => [],
        'drawerRevision' => [],
        'drawerFile' => [],
    ];

    /** @var array<string, array<string, array<string, string>>> */
    public array $collectionMaps = [
        'sail' => [
            'saleSailCampaigns' => [],
            'saleSailCompanies' => [],
            'saleSailContacts' => [],
            'saleSailLeads' => [],
            'saleSailOpportunities' => [],
            'saleSailOffers' => [],
            'saleSailActivities' => [],
            'saleSailMailThreads' => [],
            'saleSailMailMessages' => [],
        ],
    ];

    /** @var array<string, array<int, array<string, mixed>>> */
    public array $rows = [
        'asset' => [],
        'project' => [],
        'drawer' => [],
        'org' => [],
        'contact' => [],
        'site' => [],
        'contract' => [],
    ];

    /** @var array<string, int> */
    public array $counts = [];

    /** @var string[] */
    public array $warnings = [];

    /** @var array<string, array<string, string>> pre-planned section ids keyed by original id */
    public array $plannedIds = [];

    /** @var array<string, array<string, string>> extra object maps for access grants */
    public array $objectMaps = [];

    /** @var array<string, array<string, string>> provider-contributed attachment entity id maps */
    public array $attachmentEntityMaps = [];

    public function __construct(
        public readonly App $app,
        public readonly AuthContextDTO $auth,
        public readonly string $targetTenantId,
        public readonly bool $dryRun,
        public readonly bool $includeTransactions,
        public readonly bool $full,
        public readonly array $sections,
    ) {
    }

    public function isDryPlaceholder(): bool
    {
        return $this->dryRun && $this->targetTenantId === 'dry-run';
    }

    public function realTenant(): string
    {
        return $this->dryRun ? ($this->targetTenantId === 'dry-run' ? '' : $this->targetTenantId) : $this->targetTenantId;
    }

    public function mapId(string $map, mixed $oldId): ?string
    {
        if (!is_string($oldId) || $oldId === '') {
            return null;
        }
        return $this->maps[$map][$oldId] ?? null;
    }

    /** @param string[] $mapKeys */
    public function mapValue(mixed $oldId, string ...$mapKeys): ?string
    {
        foreach ($mapKeys as $key) {
            $mapped = $this->mapId($key, $oldId);
            if ($mapped !== null) {
                return $mapped;
            }
        }
        return null;
    }

    public function mapList(string $map, mixed $ids): array
    {
        $out = [];
        if (!is_array($ids)) {
            return $out;
        }
        foreach ($ids as $oldId) {
            $mapped = $this->mapId($map, $oldId);
            if ($mapped !== null && !in_array($mapped, $out, true)) {
                $out[] = $mapped;
            }
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function mapEvents(mixed $events, string $userMap = 'user'): array
    {
        $out = [];
        if (!is_array($events)) {
            return $out;
        }
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }
            if (isset($event['actorId']) && is_string($event['actorId']) && $event['actorId'] !== '') {
                $event['actorId'] = $this->mapId($userMap, $event['actorId']) ?? $event['actorId'];
            }
            $out[] = $event;
        }
        return $out;
    }

    public function count(string $section, int $value): void
    {
        $this->counts[$section] = $value;
    }

    public function increment(string $section): void
    {
        $this->counts[$section] = (int) ($this->counts[$section] ?? 0) + 1;
    }

    public function warn(string $warning): void
    {
        $this->warnings[] = $warning;
    }
}
