<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ProjectHistoryRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\DeliveryHistoryEventDTO;
use TinyTickets\Dto\DeliverySnapshotDTO;

final class JsonProjectHistoryRepository implements ProjectHistoryRepositoryInterface
{
    public const FILE = 'project_history.json';
    private const DEFAULT_DOC = ['version' => 1, 'events' => [], 'snapshots' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function eventsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['events'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = DeliveryHistoryEventDTO::fromArray($row);
            }
        }
        return $out;
    }

    public function snapshotsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['snapshots'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = DeliverySnapshotDTO::fromArray($row);
            }
        }
        return $out;
    }

    public function eventsForProject(string $tenantId, string $projectId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['events'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['projectId'] ?? null) === $projectId) {
                $out[] = DeliveryHistoryEventDTO::fromArray($row);
            }
        }
        return $out;
    }

    public function snapshotsForProject(string $tenantId, string $projectId, ?string $scope = null, ?string $sprintId = null): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['snapshots'] ?? []) as $row) {
            if (!is_array($row) || ($row['tenantId'] ?? null) !== $tenantId || ($row['projectId'] ?? null) !== $projectId) {
                continue;
            }
            $rowScope = (string) ($row['scope'] ?? (($row['sprintId'] ?? null) !== null ? 'sprint' : 'project'));
            if ($scope !== null && $rowScope !== $scope) {
                continue;
            }
            if ($scope === 'sprint' && $sprintId !== null && ($row['sprintId'] ?? null) !== $sprintId) {
                continue;
            }
            $out[] = DeliverySnapshotDTO::fromArray($row);
        }
        return $out;
    }

    public function saveEvent(DeliveryHistoryEventDTO $event): void
    {
        $this->store->mutateTenant($event->tenantId, self::FILE, static function (array &$doc) use ($event): void {
            $doc['version'] = 1;
            $doc['events'] = is_array($doc['events'] ?? null) ? $doc['events'] : [];
            foreach ($doc['events'] as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $event->id) {
                    $doc['events'][$index] = $event->toArray();
                    return;
                }
            }
            $doc['events'][] = $event->toArray();
        }, self::DEFAULT_DOC);
    }

    public function saveSnapshot(DeliverySnapshotDTO $snapshot): void
    {
        $this->store->mutateTenant($snapshot->tenantId, self::FILE, static function (array &$doc) use ($snapshot): void {
            $doc['version'] = 1;
            $doc['snapshots'] = is_array($doc['snapshots'] ?? null) ? $doc['snapshots'] : [];
            $stored = $snapshot->toArray();
            foreach ($doc['snapshots'] as $index => $row) {
                if (!is_array($row) || ($row['tenantId'] ?? null) !== $snapshot->tenantId || ($row['projectId'] ?? null) !== $snapshot->projectId) {
                    continue;
                }
                $rowScope = (string) ($row['scope'] ?? (($row['sprintId'] ?? null) !== null ? 'sprint' : 'project'));
                if ($rowScope !== $snapshot->scope || ($row['sprintId'] ?? null) !== $snapshot->sprintId || ($row['date'] ?? null) !== $snapshot->date) {
                    continue;
                }
                $stored['id'] = (string) ($row['id'] ?? $snapshot->id);
                $doc['snapshots'][$index] = $stored;
                return;
            }
            $doc['snapshots'][] = $stored;
        }, self::DEFAULT_DOC);
    }
}
