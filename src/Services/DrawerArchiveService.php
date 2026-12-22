<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerStorage;
use TinyTickets\Support\Ids;

/**
 * Near-line (stage 1) archive for whole Doc Drawer spaces.
 *
 * An eligible archived drawer is sealed into an integrity-checked package in
 * the tenant archive tree: drawer metadata, nodes, revisions, files, comments
 * and manifests, plus content-addressed blobs. Active documents/blobs are
 * removed only after the archive package has been written and verified.
 * Restoring verifies the package/checksums before re-inserting active content.
 */
final class DrawerArchiveService
{
    public const ARCHIVE_TYPE = 'drawer_drawers';
    private const DOC_DEFAULT = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly DrawerRepositoryInterface $repo,
        private readonly DrawerStorage $drawerStorage,
    ) {
    }

    /** @return array{archived:int,entries:array<int,array<string,mixed>>,errors:array<int,string>} */
    public function archiveEligible(string $tenantId, int $ageDays, bool $dryRun = false): array
    {
        $ageDays = max(1, $ageDays);
        $cutoff = time() - $ageDays * 86400;
        $entries = [];
        $errors = [];
        foreach ($this->repo->drawersForTenant($tenantId) as $drawer) {
            if (!$drawer->archived) {
                continue;
            }
            $stamp = $drawer->updatedAt !== '' ? $drawer->updatedAt : $drawer->createdAt;
            $ts = $stamp !== '' ? strtotime($stamp) : false;
            if ($ts === false || $ts >= $cutoff) {
                continue;
            }
            try {
                $entry = $this->archiveDrawer($tenantId, $drawer->id, $dryRun);
                if ($entry !== null) {
                    $entries[] = $entry;
                }
            } catch (\Throwable $e) {
                $errors[] = sprintf('%s (%s): %s', $drawer->key, $drawer->id, $e->getMessage());
            }
        }
        return ['archived' => count($entries), 'entries' => $entries, 'errors' => $errors];
    }

    /** @return array<string,mixed>|null */
    public function archiveDrawer(string $tenantId, string $drawerId, bool $dryRun = false): ?array
    {
        $drawer = $this->repo->findDrawer($tenantId, $drawerId);
        if ($drawer === null) {
            throw HttpException::notFound('Drawer not found.', 'drawer_not_found');
        }
        if (!$drawer->archived) {
            throw HttpException::conflict('Archive the drawer before moving it to the near-line archive.', 'drawer_not_archived');
        }
        $package = $this->buildPackage($tenantId, $drawer);
        if ($dryRun) {
            return $this->packageSummary($package, $this->archiveYear($drawer));
        }
        $year = $this->archiveYear($drawer);
        $rel = 'archive/' . $year . '/' . self::ARCHIVE_TYPE . '.json';
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($package, $year): void {
            $doc['version'] = 1;
            $doc['year'] = (int) $year;
            $doc['type'] = self::ARCHIVE_TYPE;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $replaced = false;
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ($existing['id'] ?? null) === $package['id']) {
                    $doc['items'][$index] = $package;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $doc['items'][] = $package;
            }
        }, ['version' => 1, 'year' => (int) $year, 'type' => self::ARCHIVE_TYPE, 'items' => []]);
        $verified = $this->findPackageInFile($tenantId, $rel, $package['id']);
        if ($verified === null || !hash_equals($package['checksum'], (string) ($verified['checksum'] ?? '')) || !hash_equals($package['checksum'], $this->checksum($verified))) {
            throw new RuntimeException('The archived drawer package failed its checksum verification.');
        }
        $this->removeActiveDrawer($tenantId, $drawer->id, array_keys($package['blobs']));
        return $this->packageSummary($package, $year);
    }

    /** @return array<int,array<string,mixed>> */
    public function listArchived(string $tenantId): array
    {
        $out = [];
        foreach ($this->packages($tenantId) as $package) {
            $summary = $this->packageSummary($package, $this->packageYear($tenantId, (string) $package['id']));
            $summary['storageStage'] = 'stage1';
            $out[] = $summary;
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp((string) ($a['key'] ?? ''), (string) ($b['key'] ?? '')));
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function findArchived(string $tenantId, string $drawerId): ?array
    {
        foreach ($this->packages($tenantId) as $package) {
            if ((string) ($package['id'] ?? '') === $drawerId) {
                $summary = $this->packageSummary($package, $this->packageYear($tenantId, $drawerId));
                $summary['storageStage'] = 'stage1';
                return $summary;
            }
        }
        return null;
    }

    /** @return array<string,mixed> */
    public function restore(string $tenantId, string $drawerId, bool $dryRun = false): array
    {
        $located = $this->locatePackage($tenantId, $drawerId);
        if ($located === null) {
            $existing = $this->repo->findDrawer($tenantId, $drawerId);
            if ($existing !== null) {
                return ['drawerId' => $drawerId, 'key' => $existing->key, 'name' => $existing->name, 'alreadyActive' => true, 'dryRun' => $dryRun];
            }
            throw HttpException::notFound('Archived drawer package not found.', 'drawer_archive_not_found');
        }
        [$package, $rel] = $located;
        if (!hash_equals((string) ($package['checksum'] ?? ''), $this->checksum($package))) {
            throw HttpException::conflict('The archived drawer package failed its integrity check and cannot be restored.', 'drawer_archive_integrity_failed');
        }
        $drawerRaw = is_array($package['drawer'] ?? null) ? $package['drawer'] : [];
        $drawer = DrawerDTO::fromArray($drawerRaw);
        if ($drawer->id === '' || $drawer->tenantId !== $tenantId) {
            throw HttpException::conflict('The archived drawer package has an invalid tenant or drawer identity.', 'drawer_archive_integrity_failed');
        }
        if ($this->repo->findDrawer($tenantId, $drawer->id) !== null || $this->repo->findDrawerByKey($tenantId, $drawer->key) !== null) {
            throw HttpException::conflict('An active drawer with the same id or key already exists. Restore cannot overwrite it.', 'drawer_archive_conflict');
        }
        $blobs = [];
        foreach ((is_array($package['blobs'] ?? null) ? $package['blobs'] : []) as $sha => $encoded) {
            $sha = (string) $sha;
            $bytes = base64_decode((string) $encoded, true);
            if (preg_match('/^[a-f0-9]{64}$/', $sha) !== 1 || $bytes === false || !hash_equals($sha, hash('sha256', $bytes))) {
                throw HttpException::conflict('A Doc Drawer blob in the archive package failed its integrity check.', 'drawer_archive_integrity_failed');
            }
            $blobs[$sha] = $bytes;
        }
        $summary = $this->packageSummary($package, $this->archiveYear($drawer)) + ['dryRun' => $dryRun];
        if ($dryRun) {
            return $summary;
        }
        foreach ($blobs as $sha => $bytes) {
            $this->drawerStorage->write($tenantId, $sha, $bytes);
        }
        $this->repo->saveDrawer($drawer);
        foreach ((is_array($package['nodes'] ?? null) ? $package['nodes'] : []) as $raw) {
            if (is_array($raw)) {
                $this->repo->saveNode(DrawerNodeDTO::fromArray($raw));
            }
        }
        foreach ((is_array($package['revisions'] ?? null) ? $package['revisions'] : []) as $raw) {
            if (is_array($raw)) {
                $this->repo->saveRevision(DrawerRevisionDTO::fromArray($raw));
            }
        }
        foreach ((is_array($package['files'] ?? null) ? $package['files'] : []) as $raw) {
            if (is_array($raw)) {
                $this->repo->saveFile(DrawerFileDTO::fromArray($raw));
            }
        }
        $this->appendTenantItems($tenantId, 'drawer_comments.json', is_array($package['comments'] ?? null) ? $package['comments'] : []);
        $this->appendTenantItems($tenantId, 'drawer_manifests.json', is_array($package['manifests'] ?? null) ? $package['manifests'] : []);
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($drawerId): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $row): bool => !(is_array($row) && (string) ($row['id'] ?? '') === $drawerId)
            ));
        }, ['version' => 1, 'type' => self::ARCHIVE_TYPE, 'items' => []]);
        return $summary;
    }

    /** @return array<int, array<string, mixed>> full stage-1 drawer packages */
    public function stage1Packages(string $tenantId): array
    {
        return $this->packages($tenantId);
    }

    /** @param array<string,mixed> $package */
    public function verifyPackage(array $package): bool
    {
        return hash_equals((string) ($package['checksum'] ?? ''), $this->checksum($package));
    }

    /** @return array<string,mixed>|null */
    public function removeStage1Package(string $tenantId, string $drawerId, bool $dryRun = false): ?array
    {
        $located = $this->locatePackage($tenantId, $drawerId);
        if ($located === null) {
            return null;
        }
        [$package, $rel] = $located;
        if (!$this->verifyPackage($package)) {
            throw HttpException::conflict('The archived drawer package failed its integrity check.', 'drawer_archive_integrity_failed');
        }
        if (!$dryRun) {
            $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($drawerId): void {
                $doc['items'] = array_values(array_filter(
                    is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    static fn (mixed $row): bool => !(is_array($row) && (string) ($row['id'] ?? '') === $drawerId)
                ));
            }, ['version' => 1, 'type' => self::ARCHIVE_TYPE, 'items' => []]);
        }
        return $package;
    }

    /** @param array<string,mixed> $package @return array<string,mixed> */
    public function resignPackage(array $package): array
    {
        $package['checksum'] = $this->checksum($package);
        return $package;
    }

    /** @param array<string,mixed> $package */
    public function replaceStage1Package(string $tenantId, array $package): void
    {
        $package = $this->resignPackage($package);
        $this->storeStage1Package($tenantId, $package);
    }

    /** @param array<string,mixed> $package */
    public function storeStage1Package(string $tenantId, array $package): void
    {
        if (!$this->verifyPackage($package)) {
            throw HttpException::conflict('The restored drawer package failed its integrity check.', 'drawer_archive_integrity_failed');
        }
        $drawerId = (string) ($package['id'] ?? '');
        if ($drawerId === '') {
            throw new RuntimeException('Drawer archive package is missing its id.');
        }
        $year = (string) ($package['archiveYear'] ?? gmdate('Y'));
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            $year = gmdate('Y');
        }
        $rel = 'archive/' . $year . '/' . self::ARCHIVE_TYPE . '.json';
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($package, $year): void {
            $doc['version'] = 1;
            $doc['year'] = (int) $year;
            $doc['type'] = self::ARCHIVE_TYPE;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && (string) ($existing['id'] ?? '') === (string) $package['id']) {
                    $doc['items'][$index] = $package;
                    return;
                }
            }
            $doc['items'][] = $package;
        }, ['version' => 1, 'year' => (int) $year, 'type' => self::ARCHIVE_TYPE, 'items' => []]);
    }

    /**
     * Rewrite matched stage-1 drawer packages (used by cross-stage privacy
     * erasure/redaction) while preserving package checksums and archive files.
     *
     * @return array{matched:int, drawers:array<int,string>}
     */
    public function rewriteStage1Packages(string $tenantId, callable $mutator, bool $dryRun = false): array
    {
        $matched = 0;
        $drawers = [];
        foreach ($this->store->tenantArchiveFiles($tenantId, self::ARCHIVE_TYPE) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
            $changed = false;
            foreach (($doc['items'] ?? []) as $index => $row) {
                if (!is_array($row) || !$this->verifyPackage($row)) {
                    continue;
                }
                $package = $row;
                $hits = (int) $mutator($package);
                if ($hits <= 0) {
                    continue;
                }
                $package['checksum'] = $this->checksum($package);
                $doc['items'][$index] = $package;
                $changed = true;
                $matched++;
                $drawers[] = (string) ($package['id'] ?? '');
            }
            if ($changed && !$dryRun) {
                $this->store->mutateTenant($tenantId, $rel, static function (array &$target) use ($doc): void {
                    $target['items'] = $doc['items'];
                }, ['version' => 1, 'type' => self::ARCHIVE_TYPE, 'items' => []]);
            }
        }
        return ['matched' => $matched, 'drawers' => array_values(array_unique(array_filter($drawers)))];
    }

    /** @return array<string,mixed> */
    private function buildPackage(string $tenantId, DrawerDTO $drawer): array
    {
        $nodes = $this->repo->nodesForDrawer($tenantId, $drawer->id);
        $revisions = [];
        foreach ($nodes as $node) {
            foreach ($this->repo->revisionsForNode($tenantId, $node->id) as $revision) {
                $revisions[] = $revision->toArray();
            }
        }
        $files = [];
        foreach ($this->repo->filesForDrawer($tenantId, $drawer->id) as $file) {
            $files[] = $file->toArray();
        }
        $comments = $this->tenantItems($tenantId, 'drawer_comments.json', $drawer->id);
        $manifests = $this->tenantItems($tenantId, 'drawer_manifests.json', $drawer->id);
        $shas = [];
        foreach ($files as $file) {
            $sha = (string) ($file['sha256'] ?? '');
            if ($sha !== '') {
                $shas[$sha] = true;
            }
        }
        foreach ($manifests as $manifest) {
            $pdfSha = is_array($manifest['pdf'] ?? null) ? (string) ($manifest['pdf']['sha256'] ?? '') : '';
            if ($pdfSha !== '') {
                $shas[$pdfSha] = true;
            }
            foreach ((is_array($manifest['attachments'] ?? null) ? $manifest['attachments'] : []) as $att) {
                if (is_array($att) && isset($att['sha256']) && is_string($att['sha256']) && $att['sha256'] !== '') {
                    $shas[$att['sha256']] = true;
                }
            }
        }
        $blobs = [];
        foreach (array_keys($shas) as $sha) {
            $bytes = $this->drawerStorage->read($tenantId, $sha);
            if ($bytes === null) {
                throw new RuntimeException('Missing Doc Drawer blob ' . $sha . '; archive aborted without removing active data.');
            }
            $blobs[$sha] = base64_encode($bytes);
        }
        ksort($blobs);
        $package = [
            'id' => $drawer->id,
            'version' => 1,
            'tenantId' => $tenantId,
            'archiveId' => Ids::new('darc'),
            'archivedAt' => Dates::now(),
            'archiveYear' => $this->archiveYear($drawer),
            'drawer' => $drawer->toArray(),
            'nodes' => array_map(static fn (DrawerNodeDTO $n): array => $n->toArray(), $nodes),
            'revisions' => $revisions,
            'files' => $files,
            'comments' => $comments,
            'manifests' => $manifests,
            'blobs' => $blobs,
        ];
        $package['checksum'] = $this->checksum($package);
        return $package;
    }

    /** @param array<string,mixed> $package */
    private function checksum(array $package): string
    {
        $blobs = is_array($package['blobs'] ?? null) ? $package['blobs'] : [];
        ksort($blobs);
        $core = [
            'drawer' => $package['drawer'] ?? null,
            'nodes' => array_values(is_array($package['nodes'] ?? null) ? $package['nodes'] : []),
            'revisions' => array_values(is_array($package['revisions'] ?? null) ? $package['revisions'] : []),
            'files' => array_values(is_array($package['files'] ?? null) ? $package['files'] : []),
            'comments' => array_values(is_array($package['comments'] ?? null) ? $package['comments'] : []),
            'manifests' => array_values(is_array($package['manifests'] ?? null) ? $package['manifests'] : []),
            'blobs' => $blobs,
            'archivedAt' => (string) ($package['archivedAt'] ?? ''),
        ];
        return hash('sha256', json_encode($core, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $package @return array<string,mixed> */
    private function packageSummary(array $package, string $year): array
    {
        $drawer = is_array($package['drawer'] ?? null) ? $package['drawer'] : [];
        $nodes = is_array($package['nodes'] ?? null) ? $package['nodes'] : [];
        $files = is_array($package['files'] ?? null) ? $package['files'] : [];
        $blobs = is_array($package['blobs'] ?? null) ? $package['blobs'] : [];
        $blobBytes = 0;
        foreach ($blobs as $encoded) {
            $blobBytes += (int) strlen(base64_decode((string) $encoded) ?: '');
        }
        return [
            'id' => (string) ($package['id'] ?? $drawer['id'] ?? ''),
            'drawerId' => (string) ($drawer['id'] ?? $package['id'] ?? ''),
            'key' => (string) ($drawer['key'] ?? ''),
            'name' => (string) ($drawer['name'] ?? ''),
            'description' => (string) ($drawer['description'] ?? ''),
            'archivedAt' => (string) ($package['archivedAt'] ?? ''),
            'archiveYear' => $year,
            'archiveEntryId' => (string) ($package['archiveId'] ?? ''),
            'checksum' => (string) ($package['checksum'] ?? ''),
            'blobBytes' => $blobBytes,
            'counts' => [
                'pages' => count(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['type'] ?? '') === 'page')),
                'folders' => count(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['type'] ?? '') === 'folder')),
                'files' => count(array_filter($nodes, static fn (mixed $n): bool => is_array($n) && ($n['type'] ?? '') === 'file')),
                'nodes' => count($nodes),
                'revisions' => count(is_array($package['revisions'] ?? null) ? $package['revisions'] : []),
                'fileVersions' => count($files),
                'comments' => count(is_array($package['comments'] ?? null) ? $package['comments'] : []),
                'manifests' => count(is_array($package['manifests'] ?? null) ? $package['manifests'] : []),
                'blobs' => count($blobs),
            ],
        ];
    }

    private function archiveYear(DrawerDTO $drawer): string
    {
        $stamp = $drawer->updatedAt !== '' ? $drawer->updatedAt : $drawer->createdAt;
        $ts = $stamp !== '' ? strtotime($stamp) : false;
        return $ts !== false ? gmdate('Y', $ts) : gmdate('Y');
    }

    /** @return array<int,array<string,mixed>> */
    private function tenantItems(string $tenantId, string $file, string $drawerId): array
    {
        if (!$this->store->tenantFileExists($tenantId, $file)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, $file, self::DOC_DEFAULT);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId && ($row['drawerId'] ?? null) === $drawerId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function appendTenantItems(string $tenantId, string $file, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($rows): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $ids = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $ids[(string) $row['id']] = true;
                }
            }
            $doc['items'] = array_values(array_filter(
                $doc['items'],
                static fn (mixed $existing): bool => !(is_array($existing) && isset($existing['id']) && isset($ids[(string) $existing['id']]))
            ));
            foreach ($rows as $row) {
                $doc['items'][] = $row;
            }
        }, self::DOC_DEFAULT);
    }

    /** @param string[] $blobShas */
    private function removeActiveDrawer(string $tenantId, string $drawerId, array $blobShas): void
    {
        foreach (['drawer_drawers.json', 'drawer_nodes.json', 'drawer_revisions.json', 'drawer_files.json', 'drawer_comments.json', 'drawer_manifests.json'] as $file) {
            if (!$this->store->tenantFileExists($tenantId, $file)) {
                continue;
            }
            $isDrawerDoc = $file === 'drawer_drawers.json';
            $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($drawerId, $isDrawerDoc): void {
                $doc['items'] = array_values(array_filter(
                    is_array($doc['items'] ?? null) ? $doc['items'] : [],
                    static function (mixed $row) use ($drawerId, $isDrawerDoc): bool {
                        if (!is_array($row)) {
                            return false;
                        }
                        return $isDrawerDoc
                            ? (string) ($row['id'] ?? '') !== $drawerId
                            : (string) ($row['drawerId'] ?? '') !== $drawerId;
                    }
                ));
            }, self::DOC_DEFAULT);
        }
        $activeRefs = [];
        foreach (['drawer_files.json', 'drawer_manifests.json', 'drawer_revisions.json'] as $file) {
            if ($this->store->tenantFileExists($tenantId, $file)) {
                $this->collectShas($this->store->readTenant($tenantId, $file, self::DOC_DEFAULT), $activeRefs);
            }
        }
        foreach ($blobShas as $sha) {
            if (!isset($activeRefs[$sha])) {
                $this->drawerStorage->delete($tenantId, $sha);
            }
        }
    }

    /** @param array<string,mixed> $node @param array<string,bool> $out */
    private function collectShas(array $node, array &$out): void
    {
        foreach ($node as $value) {
            if (is_array($value)) {
                $this->collectShas($value, $out);
            } elseif (is_string($value) && preg_match('/^[a-f0-9]{64}$/', $value) === 1) {
                $out[$value] = true;
            }
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function packages(string $tenantId): array
    {
        $out = [];
        $seen = [];
        foreach ($this->store->tenantArchiveFiles($tenantId, self::ARCHIVE_TYPE) as $rel) {
            if (!$this->store->tenantFileExists($tenantId, $rel)) {
                continue;
            }
            $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
            foreach (($doc['items'] ?? []) as $row) {
                if (!is_array($row) || !is_string($row['id'] ?? null) || isset($seen[$row['id']])) {
                    continue;
                }
                if (($row['tenantId'] ?? $tenantId) !== $tenantId) {
                    continue;
                }
                $seen[$row['id']] = true;
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array{0:array<string,mixed>,1:string}|null */
    private function locatePackage(string $tenantId, string $drawerId): ?array
    {
        foreach ($this->store->tenantArchiveFiles($tenantId, self::ARCHIVE_TYPE) as $rel) {
            $package = $this->findPackageInFile($tenantId, $rel, $drawerId);
            if ($package !== null) {
                return [$package, $rel];
            }
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function findPackageInFile(string $tenantId, string $rel, string $drawerId): ?array
    {
        if (!$this->store->tenantFileExists($tenantId, $rel)) {
            return null;
        }
        $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $drawerId) {
                return $row;
            }
        }
        return null;
    }

    private function packageYear(string $tenantId, string $drawerId): string
    {
        $located = $this->locatePackage($tenantId, $drawerId);
        if ($located !== null && preg_match('#^archive/(\d{4})/#', $located[1], $m) === 1) {
            return $m[1];
        }
        return '';
    }
}
