<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Services\DrawerArchiveService;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerManifestVerifier;

/** Doc Drawer whole-space near-line archive provider. */
final class DocDrawerArchiveProvider implements ArchiveObjectProviderInterface
{
    public function __construct(
        private readonly DrawerArchiveService $drawerArchive,
        private readonly StorageInterface $store,
    ) {
    }

    public function id(): string
    {
        return 'doc_drawer';
    }

    public function objectTypes(): array
    {
        return [
            'drawers' => [
                'label' => 'Doc Drawer spaces',
                'description' => 'Archived Doc Drawer spaces move into integrity-checked near-line packages with their folders, pages, files and blobs.',
                'defaultAgeDays' => 90,
                'supportsAnonymise' => true,
                'supportedExpireModes' => ['purge', 'tombstone', 'anonymize'],
                'archiveUnit' => 'drawer_aggregate',
            ],
        ];
    }

    public function activeCount(string $tenantId, string $objectType): int
    {
        if ($objectType !== 'drawers') {
            return 0;
        }
        $doc = $this->store->readTenant($tenantId, 'drawer_drawers.json', ['version' => 1, 'items' => []]);
        return count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
    }

    public function stage1Count(string $tenantId, string $objectType): int
    {
        return $objectType === 'drawers' ? count($this->drawerArchive->listArchived($tenantId)) : 0;
    }

    public function archiveEligible(string $tenantId, string $objectType, int $ageDays, bool $dryRun): array
    {
        if ($objectType !== 'drawers') {
            return ['moved' => 0, 'entries' => [], 'errors' => [], 'archivedYears' => []];
        }
        $result = $this->drawerArchive->archiveEligible($tenantId, $ageDays, $dryRun);
        $years = [];
        foreach ($result['entries'] as $entry) {
            if (isset($entry['archiveYear']) && $entry['archiveYear'] !== '') {
                $years[(string) $entry['archiveYear']] = true;
            }
        }
        return [
            'moved' => (int) $result['archived'],
            'entries' => $result['entries'],
            'errors' => $result['errors'],
            'archivedYears' => array_keys($years),
        ];
    }

    public function stage1Entries(string $tenantId, string $objectType): array
    {
        if ($objectType !== 'drawers') {
            return [];
        }
        $out = [];
        foreach ($this->drawerArchive->stage1Packages($tenantId) as $package) {
            $drawerId = (string) ($package['id'] ?? '');
            if ($drawerId === '') {
                continue;
            }
            $drawer = is_array($package['drawer'] ?? null) ? $package['drawer'] : [];
            $nodes = is_array($package['nodes'] ?? null) ? $package['nodes'] : [];
            $files = is_array($package['files'] ?? null) ? $package['files'] : [];
            $counts = [
                'pages' => count(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['type'] ?? '') === 'page')),
                'folders' => count(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['type'] ?? '') === 'folder')),
                'files' => count(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['type'] ?? '') === 'file')),
                'nodes' => count($nodes),
                'revisions' => count(is_array($package['revisions'] ?? null) ? $package['revisions'] : []),
                'fileVersions' => count($files),
                'comments' => count(is_array($package['comments'] ?? null) ? $package['comments'] : []),
                'manifests' => count(is_array($package['manifests'] ?? null) ? $package['manifests'] : []),
                'blobs' => count(is_array($package['blobs'] ?? null) ? $package['blobs'] : []),
            ];
            $out[] = [
                'id' => $drawerId,
                'objectType' => 'drawers',
                'objectId' => $drawerId,
                'label' => trim((string) ($drawer['key'] ?? '') . ' · ' . (string) ($drawer['name'] ?? ''), ' ·'),
                'archivedAt' => (string) ($package['archivedAt'] ?? ''),
                'stage1EnteredAt' => (string) ($package['archivedAt'] ?? ''),
                'archiveYear' => (string) ($package['archiveYear'] ?? gmdate('Y')),
                'checksum' => (string) ($package['checksum'] ?? ''),
                'anonymisedAt' => isset($package['anonymisedAt']) && $package['anonymisedAt'] !== '' ? (string) $package['anonymisedAt'] : null,
                'payload' => $package,
                'drawerId' => $drawerId,
                'key' => (string) ($drawer['key'] ?? ''),
                'name' => (string) ($drawer['name'] ?? ''),
                'archiveEntryId' => (string) ($package['archiveId'] ?? ''),
                'counts' => $counts,
                'storageStage' => 'stage1',
            ];
        }
        return $out;
    }

    public function findStage1Entry(string $tenantId, string $objectType, string $entryId): ?array
    {
        foreach ($this->stage1Entries($tenantId, $objectType) as $entry) {
            if ($entry['id'] === $entryId || $entry['objectId'] === $entryId) {
                return $entry;
            }
        }
        return null;
    }

    public function saveStage1Entry(string $tenantId, string $objectType, string $entryId, array $payload, array $meta = []): void
    {
        if ($objectType !== 'drawers') {
            return;
        }
        $package = $payload;
        if (!isset($package['id']) || $package['id'] === '') {
            $package['id'] = $entryId;
        }
        if (!isset($package['tenantId']) || $package['tenantId'] === '') {
            $package['tenantId'] = $tenantId;
        }
        if (!isset($package['drawer']) || !is_array($package['drawer'])) {
            throw HttpException::conflict('The Doc Drawer archive package is invalid.', 'drawer_archive_integrity_failed');
        }
        $this->drawerArchive->replaceStage1Package($tenantId, $package);
    }

    public function removeStage1Entry(string $tenantId, string $objectType, string $entryId): void
    {
        if ($objectType === 'drawers') {
            $this->drawerArchive->removeStage1Package($tenantId, $entryId, false);
        }
    }

    public function restoreStage1Entry(string $tenantId, string $objectType, string $entryId, bool $dryRun = false): array
    {
        return $this->drawerArchive->restore($tenantId, $entryId, $dryRun);
    }

    public function stage2Package(string $tenantId, string $objectType, array $entry): array
    {
        $package = $entry['payload'];
        $package['tenantId'] = $package['tenantId'] ?? $tenantId;
        return $package;
    }

    public function storeStage2Package(string $tenantId, string $objectType, array $package): void
    {
        if ($objectType !== 'drawers') {
            return;
        }
        if (!isset($package['drawer']) || !is_array($package['drawer'])) {
            throw HttpException::conflict('The restored drawer package failed its integrity check.', 'drawer_archive_integrity_failed');
        }
        $this->drawerArchive->storeStage1Package($tenantId, $package);
    }

    public function anonymisePayload(string $tenantId, string $objectType, array $payload): array
    {
        $package = ArchivePayloadAnonymizer::anonymise($payload);
        if (isset($package['blobs']) && is_array($package['blobs'])) {
            $package['blobs'] = [];
        }
        if (isset($package['drawer']) && is_array($package['drawer'])) {
            $package['drawer']['name'] = 'Anonymised drawer';
            $package['drawer']['description'] = '[anonymised]';
        }
        foreach (($package['nodes'] ?? []) as $index => $node) {
            if (!is_array($node)) {
                continue;
            }
            $node['title'] = ($node['type'] ?? '') === 'folder' ? 'Anonymised folder' : '[anonymised]';
            $node['createdBy'] = '';
            $package['nodes'][$index] = $node;
        }
        foreach (($package['revisions'] ?? []) as $index => $revision) {
            if (!is_array($revision)) {
                continue;
            }
            $revision['title'] = '[anonymised]';
            $revision['markdown'] = '[anonymised]';
            $revision['message'] = '[anonymised]';
            $revision['authorName'] = 'Anonymised person';
            $revision['authorId'] = '';
            $revision['attachments'] = [];
            $revision['hash'] = DrawerManifestVerifier::revisionHash(
                (string) ($revision['title'] ?? ''),
                (string) ($revision['markdown'] ?? ''),
                [],
                is_array($revision['connectorSnapshots'] ?? null) ? $revision['connectorSnapshots'] : []
            );
            $package['revisions'][$index] = $revision;
        }
        foreach (($package['comments'] ?? []) as $index => $comment) {
            if (!is_array($comment)) {
                continue;
            }
            $comment['body'] = '[anonymised]';
            $comment['authorName'] = 'Anonymised person';
            $comment['authorId'] = '';
            $package['comments'][$index] = $comment;
        }
        foreach (($package['files'] ?? []) as $index => $file) {
            if (!is_array($file)) {
                continue;
            }
            $file['filename'] = 'anonymised-file';
            $file['uploadedByName'] = 'Anonymised person';
            $file['uploadedById'] = '';
            $package['files'][$index] = $file;
        }
        $package['anonymisedAt'] = Dates::now();
        return $this->drawerArchive->resignPackage($package);
    }

    public function anonymisePackage(string $tenantId, string $objectType, array $package): array
    {
        return $this->anonymisePayload($tenantId, $objectType, $package);
    }

    public function resealPackage(string $tenantId, string $objectType, array $package): array
    {
        return $this->drawerArchive->resignPackage($package);
    }

    public function activePayloads(string $tenantId, string $objectType): array
    {
        return [];
    }
}
