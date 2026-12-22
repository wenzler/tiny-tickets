<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\ProjectHistoryRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\StandupRepositoryInterface;
use TinyTickets\Contracts\StandupSessionRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\CeremonySessionDTO;
use TinyTickets\Dto\DeliveryHistoryEventDTO;
use TinyTickets\Dto\DeliverySnapshotDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\StandupDTO;
use TinyTickets\Dto\StandupSessionDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;

/** Scope Crepe archived project aggregate archive provider. */
final class ScopeCrepeArchiveProvider implements ArchiveObjectProviderInterface
{
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly ProjectRepositoryInterface $projects,
        private readonly WorkItemRepositoryInterface $workItems,
        private readonly SprintRepositoryInterface $sprints,
        private readonly StandupRepositoryInterface $standups,
        private readonly StandupSessionRepositoryInterface $standupSessions,
        private readonly CeremonySessionRepositoryInterface $ceremonies,
        private readonly ProjectHistoryRepositoryInterface $history,
        private readonly StorageInterface $store,
    ) {
    }

    public function id(): string
    {
        return 'scope_crepe';
    }

    public function objectTypes(): array
    {
        return [
            'projects' => [
                'label' => 'Scope Crepe projects',
                'description' => 'Archived Scope Crepe projects move as complete aggregates with work items, sprints, standups, ceremonies, history and project ACL/PRINCE2 records.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'project_aggregate',
            ],
        ];
    }

    public function activeCount(string $tenantId, string $objectType): int
    {
        return $objectType === 'projects' ? count($this->projects->forTenant($tenantId)) : 0;
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        return $objectType === 'projects' ? $this->library($tenantId)->count($tenantId, 'projects') : 0;
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        if ($objectType !== 'projects') {
            return ['moved' => 0, 'entries' => [], 'errors' => [], 'archivedYears' => []];
        }
        $cutoff = time() - max(1, $ageDays) * 86400;
        $moved = 0;
        $years = [];
        foreach ($this->projects->forTenant($tenantId) as $project) {
            if (!$project->archived && $project->status !== 'archived') {
                continue;
            }
            $stamp = $project->updatedAt !== '' ? $project->updatedAt : $project->createdAt;
            $ts = strtotime($stamp);
            if ($ts === false || $ts >= $cutoff) {
                continue;
            }
            $moved++;
            $year = gmdate('Y', $ts);
            $years[$year] = true;
            if ($dryRun) {
                continue;
            }
            $payload = $this->buildAggregate($tenantId, $project);
            $this->storeStage1PackageEntry($tenantId, 'projects', $project->id, $payload, [
                'label' => trim($project->key . ' · ' . $project->name, ' ·'),
                'archivedAt' => Dates::now(),
                'archiveYear' => $year,
            ]);
            $this->removeActiveProject($tenantId, $project->id);
        }
        return ['moved' => $moved, 'entries' => [], 'errors' => [], 'archivedYears' => array_keys($years)];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        return $objectType === 'projects' ? $this->library($tenantId)->entries($tenantId, 'projects') : [];
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        return $objectType === 'projects' ? $this->library($tenantId)->find($tenantId, 'projects', $entryId) : null;
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        if ($objectType === 'projects') {
            $this->library($tenantId)->save($tenantId, 'projects', $entryId, $payload, $meta);
        }
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        if ($objectType === 'projects') {
            $this->library($tenantId)->remove($tenantId, 'projects', $entryId);
        }
    }

    public function restoreStage1Entry(string $tenantId, string $objectType, string $entryId, bool $dryRun = false): array
    {
        $entry = $this->findStage1Entry($tenantId, $objectType, $entryId);
        if ($entry === null) {
            throw HttpException::notFound('Archived entry not found.', 'archive_entry_not_found');
        }
        $summary = [
            'objectType' => $objectType, 'objectId' => $entry['objectId'], 'label' => $entry['label'],
            'archiveYear' => $entry['archiveYear'], 'checksum' => $entry['checksum'], 'dryRun' => $dryRun,
        ];
        if ($dryRun) {
            return $summary;
        }
        $payload = $entry['payload'];
        if (is_array($payload['project'] ?? null)) {
            $this->projects->save(ProjectDTO::fromArray($payload['project']));
        }
        foreach ((is_array($payload['workItems'] ?? null) ? $payload['workItems'] : []) as $row) {
            if (is_array($row)) { $this->workItems->save(WorkItemDTO::fromArray($row)); }
        }
        foreach ((is_array($payload['sprints'] ?? null) ? $payload['sprints'] : []) as $row) {
            if (is_array($row)) { $this->sprints->save(SprintDTO::fromArray($row)); }
        }
        foreach ((is_array($payload['standups'] ?? null) ? $payload['standups'] : []) as $row) {
            if (is_array($row)) { $this->standups->save(StandupDTO::fromArray($row)); }
        }
        foreach ((is_array($payload['standupSessions'] ?? null) ? $payload['standupSessions'] : []) as $row) {
            if (is_array($row)) { $this->standupSessions->save(StandupSessionDTO::fromArray($row)); }
        }
        foreach ((is_array($payload['ceremonySessions'] ?? null) ? $payload['ceremonySessions'] : []) as $row) {
            if (is_array($row)) { $this->ceremonies->save(CeremonySessionDTO::fromArray($row)); }
        }
        foreach ((is_array($payload['historyEvents'] ?? null) ? $payload['historyEvents'] : []) as $row) {
            if (is_array($row)) {
                $this->history->saveEvent(DeliveryHistoryEventDTO::fromArray($row));
            }
        }
        foreach ((is_array($payload['historySnapshots'] ?? null) ? $payload['historySnapshots'] : []) as $row) {
            if (is_array($row)) {
                $this->history->saveSnapshot(DeliverySnapshotDTO::fromArray($row));
            }
        }
        $this->restoreRawItems($tenantId, 'project_access.json', is_array($payload['projectAccess'] ?? null) ? $payload['projectAccess'] : []);
        $this->restoreRawItems($tenantId, 'prince2_governance.json', is_array($payload['prince2Governance'] ?? null) ? $payload['prince2Governance'] : []);
        $this->removeStage1Entry($tenantId, $objectType, $entryId);
        return $summary;
    }

    public function stage2Package(string $tenantId, string $objectType, array $entry): array
    {
        return [
            'format' => 'tiny-tickets-archive-package-v1',
            'version' => 1,
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => $entry['objectId'],
            'label' => $entry['label'],
            'archiveYear' => $entry['archiveYear'],
            'archivedAt' => $entry['archivedAt'],
            'stage1EnteredAt' => $entry['stage1EnteredAt'],
            'payload' => $entry['payload'],
        ];
    }

    public function storeStage2Package(string $tenantId, string $objectType, array $package): void
    {
        $payload = is_array($package['payload'] ?? null) ? $package['payload'] : [];
        $entryId = (string) ($package['objectId'] ?? '');
        if ($entryId === '' || $payload === []) {
            throw HttpException::conflict('The stage-2 archive package is invalid.', 'archive_stage2_integrity_failed');
        }
        $this->library($tenantId)->save($tenantId, $objectType, $entryId, $payload, [
            'objectId' => $entryId,
            'label' => (string) ($package['label'] ?? $entryId),
            'archivedAt' => (string) ($package['archivedAt'] ?? Dates::now()),
            'stage1EnteredAt' => (string) ($package['stage1EnteredAt'] ?? ($package['archivedAt'] ?? Dates::now())),
            'archiveYear' => (string) ($package['archiveYear'] ?? gmdate('Y')),
        ]);
    }

    public function anonymisePayload(string $tenantId, string $objectType, array $payload): array
    {
        $clean = ArchivePayloadAnonymizer::anonymise($payload);
        if (is_array($clean['project'] ?? null)) {
            $clean['project']['name'] = 'Anonymised project';
            $clean['project']['description'] = '[anonymised]';
            $clean['project']['leadId'] = null;
            $clean['project']['memberIds'] = [];
        }
        return $clean;
    }

    public function anonymisePackage(string $tenantId, string $objectType, array $package): array
    {
        if (is_array($package['payload'] ?? null)) {
            $package['payload'] = $this->anonymisePayload($tenantId, $objectType, $package['payload']);
        }
        $package['anonymisedAt'] = Dates::now();
        return $package;
    }

    public function resealPackage(string $tenantId, string $objectType, array $package): array
    {
        return $package;
    }

    public function activePayloads(string $tenantId, string $objectType): array
    {
        return [];
    }

    /** @return array<string,mixed> */
    private function buildAggregate(string $tenantId, ProjectDTO $project): array
    {
        return [
            'format' => 'scope-crepe-project-archive-v1',
            'project' => $project->toArray(),
            'workItems' => array_map(static fn (WorkItemDTO $r): array => $r->toArray(), $this->workItems->forProject($tenantId, $project->id)),
            'sprints' => array_map(static fn (SprintDTO $r): array => $r->toArray(), $this->sprints->forProject($tenantId, $project->id)),
            'standups' => array_map(static fn (StandupDTO $r): array => $r->toArray(), $this->standups->forProject($tenantId, $project->id)),
            'standupSessions' => array_map(static fn (StandupSessionDTO $r): array => $r->toArray(), $this->standupSessions->forProject($tenantId, $project->id)),
            'ceremonySessions' => array_map(static fn (CeremonySessionDTO $r): array => $r->toArray(), $this->ceremonies->forProject($tenantId, $project->id)),
            'historyEvents' => array_map(static fn (DeliveryHistoryEventDTO $r): array => $r->toArray(), $this->history->eventsForProject($tenantId, $project->id)),
            'historySnapshots' => array_map(static fn (DeliverySnapshotDTO $r): array => $r->toArray(), $this->history->snapshotsForProject($tenantId, $project->id)),
            'projectAccess' => $this->rawItemsForProject($tenantId, 'project_access.json', $project->id),
            'prince2Governance' => $this->rawItemsForProject($tenantId, 'prince2_governance.json', $project->id),
        ];
    }

    private function removeActiveProject(string $tenantId, string $projectId): void
    {
        foreach ($this->workItems->forProject($tenantId, $projectId) as $item) {
            $this->workItems->delete($tenantId, $item->id);
        }
        foreach ($this->sprints->forProject($tenantId, $projectId) as $sprint) {
            $this->sprints->delete($tenantId, $sprint->id);
        }
        foreach ($this->standups->forProject($tenantId, $projectId) as $standup) {
            $this->standups->delete($tenantId, $standup->id);
        }
        foreach ($this->standupSessions->forProject($tenantId, $projectId) as $session) {
            $this->standupSessions->delete($tenantId, $session->id);
        }
        foreach ($this->ceremonies->forProject($tenantId, $projectId) as $session) {
            $this->ceremonies->delete($tenantId, $session->id);
        }
        $this->removeRawForProject($tenantId, 'project_history.json', $projectId);
        $this->removeRawForProject($tenantId, 'project_access.json', $projectId);
        $this->removeRawForProject($tenantId, 'prince2_governance.json', $projectId);
        $this->projects->delete($tenantId, $projectId);
    }

    /** @return array<int,array<string,mixed>> */
    private function rawItemsForProject(string $tenantId, string $file, string $projectId): array
    {
        if (!$this->store->tenantFileExists($tenantId, $file)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, $file, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['projectId'] ?? null) === $projectId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    private function removeRawForProject(string $tenantId, string $file, string $projectId): void
    {
        if (!$this->store->tenantFileExists($tenantId, $file)) {
            return;
        }
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($projectId): void {
            if (isset($doc['events']) || isset($doc['snapshots'])) {
                $doc['events'] = array_values(array_filter(is_array($doc['events'] ?? null) ? $doc['events'] : [], static fn (mixed $row): bool => !(is_array($row) && ($row['projectId'] ?? null) === $projectId)));
                $doc['snapshots'] = array_values(array_filter(is_array($doc['snapshots'] ?? null) ? $doc['snapshots'] : [], static fn (mixed $row): bool => !(is_array($row) && ($row['projectId'] ?? null) === $projectId)));
                return;
            }
            $doc['items'] = array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], static fn (mixed $row): bool => !(is_array($row) && ($row['projectId'] ?? null) === $projectId)));
        }, self::DEFAULT_DOC);
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function restoreRawItems(string $tenantId, string $file, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($rows): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $existing = [];
            foreach ($doc['items'] as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $existing[(string) $row['id']] = true;
                }
            }
            foreach ($rows as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '' || isset($existing[$id])) {
                    continue;
                }
                $doc['items'][] = $row;
                $existing[$id] = true;
            }
        }, self::DEFAULT_DOC);
    }

    /** @param array<string,mixed> $payload @param array<string,mixed> $meta */
    private function storeStage1PackageEntry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta): void
    {
        $this->library($tenantId)->save($tenantId, $objectType, $entryId, $payload, $meta);
    }

    private function library(string $tenantId): Stage1PackageStore
    {
        // One shared store instance per provider is safe; constructed lazily so
        // providers can be reused without extra constructor noise.
        return $this->packageStore ??= new Stage1PackageStore($this->store);
    }

    private ?Stage1PackageStore $packageStore = null;
}
