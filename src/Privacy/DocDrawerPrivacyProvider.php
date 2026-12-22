<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerManifestVerifier;
use TinyTickets\Support\DrawerStorage;

/** Doc Drawer documents, revisions, comments, files and manifests privacy provider. */
final class DocDrawerPrivacyProvider implements PrivacySubjectProviderInterface
{
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly DrawerRepositoryInterface $drawers,
        private readonly DrawerStorage $blobs,
        private readonly StorageInterface $store,
    ) {
    }

    public function id(): string
    {
        return 'doc_drawer';
    }

    public function label(): string
    {
        return 'Doc Drawer pages, comments & files';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $matches = $this->collect($subject);
        $items = [];
        foreach ($matches['nodes'] as $row) {
            $items[] = ['type' => 'drawer_node', 'id' => $row->id, 'label' => $row->title, 'drawerId' => $row->drawerId];
        }
        foreach ($matches['revisions'] as $row) {
            $items[] = ['type' => 'drawer_revision', 'id' => $row->id, 'label' => $row->title];
        }
        foreach ($matches['comments'] as $row) {
            $items[] = ['type' => 'drawer_comment', 'id' => (string) ($row['id'] ?? ''), 'label' => mb_substr((string) ($row['body'] ?? ''), 0, 120)];
        }
        foreach ($matches['files'] as $row) {
            $items[] = ['type' => 'drawer_file', 'id' => $row->id, 'label' => $row->filename];
        }
        foreach ($matches['manifests'] as $row) {
            $items[] = ['type' => 'drawer_manifest', 'id' => (string) ($row['id'] ?? ''), 'label' => (string) ($row['title'] ?? $row['nodeTitle'] ?? '')];
        }
        return [
            'counts' => $this->counts($matches),
            'items' => $items,
            'holds' => [],
            'links' => [],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $matches = $this->collect($subject);
        $files = [];
        foreach ($matches['files'] as $file) {
            $row = $file->toArray();
            if ($subject->hasUserId($file->uploadedById) || $subject->nameMatches($file->uploadedByName)
                || PrivacyPayload::contains($file->filename . ' ' . $file->description, $subject->name, $subject->email)) {
                $bytes = $this->blobs->read($subject->tenantId, $file->sha256);
                if ($bytes !== null) {
                    $row['contentBase64'] = base64_encode($bytes);
                }
            }
            $files[] = $row;
        }
        $counts = $this->counts($matches);
        $section = [
            'drawers' => array_values($matches['drawers']),
            'nodes' => array_map(static fn (DrawerNodeDTO $row): array => $row->toArray(), $matches['nodes']),
            'revisions' => array_map(static fn (DrawerRevisionDTO $row): array => $row->toArray(), $matches['revisions']),
            'comments' => array_values($matches['comments']),
            'files' => $files,
            'manifests' => array_values($matches['manifests']),
            'counts' => $counts,
        ];
        return [
            'counts' => $counts,
            'summary' => $counts,
            'sections' => ['docDrawer' => $section],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $matches = $this->collect($subject);
        $now = Dates::now();
        $tenantId = $subject->tenantId;

        // Subject-supplied files are removed; other matched files are redacted.
        $deleteFileIds = [];
        $deleteShas = [];
        $retainFiles = [];
        foreach ($matches['files'] as $file) {
            $owned = $subject->hasUserId($file->uploadedById) || $subject->nameMatches($file->uploadedByName);
            if ($owned) {
                $deleteFileIds[$file->id] = true;
                if ($file->sha256 !== '') {
                    $deleteShas[$file->sha256] = true;
                }
            } else {
                $retainFiles[] = $file;
            }
        }

        // Any revision referencing a removed file also needs its attachment list and hash updated.
        $affectedRevisions = [];
        foreach ($this->allRevisions($tenantId) as $revision) {
            $matched = in_array($revision->id, array_map(static fn (DrawerRevisionDTO $r): string => $r->id, $matches['revisions']), true);
            if ($matched || $this->revisionReferencesFiles($revision, $deleteFileIds, $deleteShas)) {
                $affectedRevisions[$revision->id] = $revision;
            }
        }
        $savedRevisionHashes = [];
        foreach ($affectedRevisions as $revision) {
            $payload = $revision->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $attachments = [];
            foreach (is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [] as $attachment) {
                if (!is_array($attachment)) {
                    continue;
                }
                $fileId = (string) ($attachment['fileId'] ?? $attachment['id'] ?? '');
                $sha = (string) ($attachment['sha256'] ?? '');
                if (($fileId !== '' && isset($deleteFileIds[$fileId])) || ($sha !== '' && isset($deleteShas[$sha]))) {
                    continue;
                }
                $attachments[] = $attachment;
            }
            $payload['attachments'] = $attachments;
            $rebuilt = DrawerRevisionDTO::fromArray($payload);
            $rebuilt->hash = DrawerManifestVerifier::revisionHash($rebuilt->title, $rebuilt->markdown, $rebuilt->attachments, $rebuilt->connectorSnapshots);
            $this->drawers->saveRevision($rebuilt);
            $savedRevisionHashes[$rebuilt->id] = $rebuilt->hash;
        }

        foreach ($matches['nodes'] as $node) {
            $payload = $node->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = DrawerNodeDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->drawers->saveNode($rebuilt);
        }

        if ($matches['comments'] !== []) {
            $commentIds = array_fill_keys(array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $matches['comments']), true);
            $this->store->mutateTenant($tenantId, 'drawer_comments.json', static function (array &$doc) use ($commentIds, $subject, $now): void {
                $doc['version'] = 1;
                $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                foreach ($doc['items'] as $index => $row) {
                    if (!is_array($row) || !isset($commentIds[(string) ($row['id'] ?? '')])) {
                        continue;
                    }
                    PrivacyPayload::redact($row, $subject->name, $subject->email);
                    PrivacyPayload::blankIds($row, $subject->userIds);
                    $row['updatedAt'] = $now;
                    $doc['items'][$index] = $row;
                }
            }, self::DEFAULT_DOC);
        }

        foreach ($retainFiles as $file) {
            $payload = $file->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $this->drawers->saveFile(DrawerFileDTO::fromArray($payload));
        }
        if ($deleteFileIds !== []) {
            $this->store->mutateTenant($tenantId, 'drawer_files.json', static function (array &$doc) use ($deleteFileIds): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $doc['items'] = array_values(array_filter($items, static fn (mixed $row): bool => !(is_array($row) && isset($deleteFileIds[(string) ($row['id'] ?? '')]))));
            }, self::DEFAULT_DOC);
        }

        if ($matches['manifests'] !== [] || $savedRevisionHashes !== []) {
            $manifestIds = array_fill_keys(array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $matches['manifests']), true);
            $this->store->mutateTenant($tenantId, 'drawer_manifests.json', static function (array &$doc) use ($manifestIds, $savedRevisionHashes, $deleteFileIds, $deleteShas, $subject): void {
                $doc['version'] = 1;
                $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                foreach ($doc['items'] as $index => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $id = (string) ($row['id'] ?? '');
                    $revisionId = (string) ($row['revisionId'] ?? '');
                    if (!isset($manifestIds[$id]) && !isset($savedRevisionHashes[$revisionId])) {
                        continue;
                    }
                    PrivacyPayload::redact($row, $subject->name, $subject->email);
                    PrivacyPayload::blankIds($row, $subject->userIds);
                    if (isset($savedRevisionHashes[$revisionId])) {
                        $row['revisionHash'] = $savedRevisionHashes[$revisionId];
                    }
                    $attachments = [];
                    foreach (is_array($row['attachments'] ?? null) ? $row['attachments'] : [] as $attachment) {
                        if (!is_array($attachment)) {
                            continue;
                        }
                        $fileId = (string) ($attachment['fileId'] ?? $attachment['id'] ?? '');
                        $sha = (string) ($attachment['sha256'] ?? '');
                        if (($fileId !== '' && isset($deleteFileIds[$fileId])) || ($sha !== '' && isset($deleteShas[$sha]))) {
                            continue;
                        }
                        $attachments[] = $attachment;
                    }
                    $row['attachments'] = $attachments;
                    $row['hash'] = DrawerManifestVerifier::hash($row);
                    $doc['items'][$index] = $row;
                }
            }, self::DEFAULT_DOC);
        }

        if ($deleteShas !== []) {
            $referenced = $this->referencedShas($tenantId);
            foreach (array_keys($deleteShas) as $sha) {
                if (!isset($referenced[$sha])) {
                    $this->blobs->delete($tenantId, $sha);
                }
            }
        }

        return ['counts' => $this->counts($matches)];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $matches = $this->collect($subject);
        $now = Dates::now();
        $tenantId = $subject->tenantId;

        foreach ($matches['nodes'] as $node) {
            $payload = $node->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $rebuilt = DrawerNodeDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->drawers->saveNode($rebuilt);
        }
        $revisionHashes = [];
        foreach ($matches['revisions'] as $revision) {
            $payload = $revision->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $rebuilt = DrawerRevisionDTO::fromArray($payload);
            $rebuilt->hash = DrawerManifestVerifier::revisionHash($rebuilt->title, $rebuilt->markdown, $rebuilt->attachments, $rebuilt->connectorSnapshots);
            $this->drawers->saveRevision($rebuilt);
            $revisionHashes[$rebuilt->id] = $rebuilt->hash;
        }
        foreach ($matches['comments'] as $comment) {
            $commentId = (string) ($comment['id'] ?? '');
            $this->store->mutateTenant($tenantId, 'drawer_comments.json', static function (array &$doc) use ($commentId, $subject, $changes, $now): void {
                $doc['version'] = 1;
                $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                foreach ($doc['items'] as $index => $row) {
                    if (!is_array($row) || (string) ($row['id'] ?? '') !== $commentId) {
                        continue;
                    }
                    PrivacyPayload::rectify($row, $subject->name, $subject->email, $changes);
                    $row['updatedAt'] = $now;
                    $doc['items'][$index] = $row;
                }
            }, self::DEFAULT_DOC);
        }
        foreach ($matches['files'] as $file) {
            $payload = $file->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $this->drawers->saveFile(DrawerFileDTO::fromArray($payload));
        }
        $manifestIds = array_fill_keys(array_map(static fn (array $r): string => (string) ($r['id'] ?? ''), $matches['manifests']), true);
        if ($manifestIds !== [] || $revisionHashes !== []) {
            $this->store->mutateTenant($tenantId, 'drawer_manifests.json', static function (array &$doc) use ($manifestIds, $revisionHashes, $subject, $changes): void {
                $doc['version'] = 1;
                $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                foreach ($doc['items'] as $index => $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $revisionId = (string) ($row['revisionId'] ?? '');
                    if (!isset($manifestIds[(string) ($row['id'] ?? '')]) && !isset($revisionHashes[$revisionId])) {
                        continue;
                    }
                    PrivacyPayload::rectify($row, $subject->name, $subject->email, $changes);
                    if (isset($revisionHashes[$revisionId])) {
                        $row['revisionHash'] = $revisionHashes[$revisionId];
                    }
                    $row['hash'] = DrawerManifestVerifier::hash($row);
                    $doc['items'][$index] = $row;
                }
            }, self::DEFAULT_DOC);
        }
        return ['counts' => $this->counts($matches)];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    /**
     * @return array{
     *   drawers:array<string,array<string,mixed>>,nodes:DrawerNodeDTO[],revisions:DrawerRevisionDTO[],
     *   comments:array<int,array<string,mixed>>,files:DrawerFileDTO[],manifests:array<int,array<string,mixed>>
     * }
     */
    private function collect(PrivacySubject $subject): array
    {
        $tenantId = $subject->tenantId;
        $drawers = [];
        $allNodes = [];
        $allRevisions = [];
        $allFiles = [];
        foreach ($this->drawers->drawersForTenant($tenantId) as $drawer) {
            $drawers[$drawer->id] = $drawer->toArray();
            foreach ($this->drawers->nodesForDrawer($tenantId, $drawer->id) as $node) {
                $allNodes[$node->id] = $node;
                foreach ($this->drawers->revisionsForNode($tenantId, $node->id) as $revision) {
                    $allRevisions[$revision->id] = $revision;
                }
                foreach ($this->drawers->filesForNode($tenantId, $node->id) as $file) {
                    $allFiles[$file->id] = $file;
                }
            }
            foreach ($this->drawers->filesForDrawer($tenantId, $drawer->id) as $file) {
                $allFiles[$file->id] = $file;
            }
        }
        $allComments = $this->rawItems($tenantId, 'drawer_comments.json');
        $allManifests = $this->rawItems($tenantId, 'drawer_manifests.json');

        $matchedRevisions = [];
        $matchedRevisionNodeIds = [];
        foreach ($allRevisions as $revision) {
            if ($subject->hasUserId($revision->authorId)
                || $subject->nameMatches($revision->authorName)
                || PrivacyPayload::contains($revision->toArray(), $subject->name, $subject->email)) {
                $matchedRevisions[$revision->id] = $revision;
                $matchedRevisionNodeIds[$revision->nodeId] = true;
            }
        }
        $matchedComments = [];
        $matchedCommentNodeIds = [];
        foreach ($allComments as $comment) {
            if ($subject->hasUserId((string) ($comment['authorId'] ?? ''))
                || $subject->nameMatches((string) ($comment['authorName'] ?? ''))
                || PrivacyPayload::contains($comment, $subject->name, $subject->email)) {
                $matchedComments[] = $comment;
                if (isset($comment['nodeId'])) {
                    $matchedCommentNodeIds[(string) $comment['nodeId']] = true;
                }
            }
        }
        $matchedNodes = [];
        foreach ($allNodes as $node) {
            if ($subject->hasUserId($node->createdBy)
                || isset($matchedRevisionNodeIds[$node->id])
                || isset($matchedCommentNodeIds[$node->id])
                || PrivacyPayload::contains($node->toArray(), $subject->name, $subject->email)) {
                $matchedNodes[$node->id] = $node;
            }
        }
        $matchedFiles = [];
        foreach ($allFiles as $file) {
            if ($subject->hasUserId($file->uploadedById)
                || $subject->nameMatches($file->uploadedByName)
                || PrivacyPayload::contains($file->toArray(), $subject->name, $subject->email)) {
                $matchedFiles[$file->id] = $file;
            }
        }
        $matchedManifests = [];
        $matchedManifestRevisionIds = array_fill_keys(array_keys($matchedRevisions), true);
        foreach ($allManifests as $manifest) {
            $nodeId = (string) ($manifest['nodeId'] ?? '');
            $revisionId = (string) ($manifest['revisionId'] ?? '');
            if ($subject->hasUserId((string) ($manifest['createdById'] ?? ''))
                || $subject->nameMatches((string) ($manifest['createdByName'] ?? ''))
                || isset($matchedManifestRevisionIds[$revisionId])
                || isset($matchedNodes[$nodeId])
                || PrivacyPayload::contains($manifest, $subject->name, $subject->email)) {
                $matchedManifests[] = $manifest;
            }
        }
        $matchedDrawers = [];
        foreach (array_merge($matchedNodes, $matchedFiles) as $row) {
            $drawerId = (string) ($row instanceof DrawerNodeDTO ? $row->drawerId : $row->drawerId);
            if (isset($drawers[$drawerId])) {
                $matchedDrawers[$drawerId] = $drawers[$drawerId];
            }
        }
        return [
            'drawers' => $matchedDrawers,
            'nodes' => array_values($matchedNodes),
            'revisions' => array_values($matchedRevisions),
            'comments' => $matchedComments,
            'files' => array_values($matchedFiles),
            'manifests' => $matchedManifests,
        ];
    }

    /** @param array<string,mixed> $matches @return array<string,int> */
    private function counts(array $matches): array
    {
        return [
            'drawerNodes' => count($matches['nodes'] ?? []),
            'drawerRevisions' => count($matches['revisions'] ?? []),
            'drawerComments' => count($matches['comments'] ?? []),
            'drawerFiles' => count($matches['files'] ?? []),
            'drawerManifests' => count($matches['manifests'] ?? []),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function rawItems(string $tenantId, string $file): array
    {
        if (!$this->store->tenantFileExists($tenantId, $file)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, $file, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return DrawerRevisionDTO[] */
    private function allRevisions(string $tenantId): array
    {
        $out = [];
        foreach ($this->drawers->drawersForTenant($tenantId) as $drawer) {
            foreach ($this->drawers->nodesForDrawer($tenantId, $drawer->id) as $node) {
                foreach ($this->drawers->revisionsForNode($tenantId, $node->id) as $revision) {
                    $out[$revision->id] = $revision;
                }
            }
        }
        return array_values($out);
    }

    /**
     * @param array<string,bool> $fileIds
     * @param array<string,bool> $shas
     */
    private function revisionReferencesFiles(DrawerRevisionDTO $revision, array $fileIds, array $shas): bool
    {
        foreach ($revision->attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $fileId = (string) ($attachment['fileId'] ?? $attachment['id'] ?? '');
            $sha = (string) ($attachment['sha256'] ?? '');
            if (($fileId !== '' && isset($fileIds[$fileId])) || ($sha !== '' && isset($shas[$sha]))) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,bool> */
    private function referencedShas(string $tenantId): array
    {
        $refs = [];
        foreach (['drawer_files.json', 'drawer_revisions.json', 'drawer_manifests.json'] as $file) {
            if ($this->store->tenantFileExists($tenantId, $file)) {
                $this->collectShas($this->store->readTenant($tenantId, $file, self::DEFAULT_DOC), $refs);
            }
        }
        return $refs;
    }

    /** @param array<string,mixed> $payload @param array<string,bool> $refs */
    private function collectShas(array $payload, array &$refs): void
    {
        foreach ($payload as $value) {
            if (is_array($value)) {
                $this->collectShas($value, $refs);
            } elseif (is_string($value) && preg_match('/^[a-f0-9]{64}$/', $value) === 1) {
                $refs[$value] = true;
            }
        }
    }
}
