<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerStorage;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Doc Drawer documentation workspace: drawers (spaces), folders, Markdown
 * pages with immutable revisions, and content-addressed file versions/images.
 */
final class DrawerService
{
    public function __construct(
        private readonly DrawerRepositoryInterface $repo,
        private readonly DrawerStorage $storage,
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
        private readonly DrawerAccessService $access,
    ) {
    }

    /** @return array<string, mixed> */
    public function limits(): array
    {
        $cfg = $this->config->get('drawer', []);
        $cfg = is_array($cfg) ? $cfg : [];
        $configured = max(1, (int) ($cfg['maxBytes'] ?? 10_485_760));
        $upload = $this->iniBytes((string) ini_get('upload_max_filesize'));
        $post = $this->iniBytes((string) ini_get('post_max_size'));
        $effective = $configured;
        if ($upload > 0) {
            $effective = min($effective, $upload);
        }
        if ($post > 0) {
            $effective = min($effective, max(1, $post - 131072));
        }
        $allowed = [];
        foreach (($cfg['allowed'] ?? []) as $spec) {
            if (is_array($spec)) {
                $allowed[] = [
                    'id' => (string) ($spec['id'] ?? ''),
                    'label' => (string) ($spec['label'] ?? ''),
                    'extensions' => array_values(array_map('strval', is_array($spec['extensions'] ?? null) ? $spec['extensions'] : [])),
                    'mimes' => array_values(array_map('strval', is_array($spec['mimes'] ?? null) ? $spec['mimes'] : [])),
                    'contentType' => (string) ($spec['contentType'] ?? 'application/octet-stream'),
                    'image' => str_starts_with((string) ($spec['contentType'] ?? ''), 'image/'),
                ];
            }
        }
        return [
            'maxBytes' => $configured,
            'effectiveMaxBytes' => max(1, $effective),
            'maxPageBytes' => max(1024, (int) ($cfg['maxPageBytes'] ?? 524288)),
            'php' => [
                'uploadMaxBytes' => $upload,
                'postMaxBytes' => $post,
                'maxFileUploads' => (int) ini_get('max_file_uploads'),
            ],
            'allowed' => $allowed,
        ];
    }

    /** @return array<string, mixed> */
    public function listDrawers(AuthContextDTO $ctx): array
    {
        $rows = [];
        foreach ($this->repo->drawersForTenant($ctx->tenant->id) as $drawer) {
            if (!$this->access->canView($ctx, $drawer)) {
                continue;
            }
            $rows[] = $this->summary($ctx, $drawer);
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['key'], $b['key']));
        return [
            'drawers' => $rows,
            'total' => count($rows),
            'permissions' => [
                'canManage' => $this->access->canManageDrawers($ctx),
                'canEditAny' => $ctx->tenantCan('drawer.edit') || $ctx->tenantCan('drawer.manage'),
            ],
            'limits' => $this->limits(),
        ];
    }

    /** @return array<string, mixed> */
    public function createDrawer(AuthContextDTO $ctx, array $input): array
    {
        $this->access->requireManageAny($ctx);
        $errors = [];
        $key = strtoupper(trim((string) ($input['key'] ?? '')));
        if (preg_match('/^[A-Z][A-Z0-9]{1,9}$/', $key) !== 1) {
            $errors['key'] = 'Drawer key must be 2-10 uppercase letters or digits and start with a letter.';
        } elseif ($this->repo->findDrawerByKey($ctx->tenant->id, $key) !== null) {
            $errors['key'] = 'This drawer key is already used in the tenant.';
        }
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Drawer name must be between 2 and 100 characters.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 2000) {
            $errors['description'] = 'Description must be 2000 characters or fewer.';
        }
        $visibility = $this->visibility($input);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $drawer = new DrawerDTO(Ids::new('drw'), $ctx->tenant->id, $key, $name, $description, $visibility, $ctx->user->id, $now, $now, false);
        $this->repo->saveDrawer($drawer);
        return $this->detail($ctx, $drawer);
    }

    /** @return array<string, mixed> */
    public function updateDrawer(AuthContextDTO $ctx, string $id, array $input): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $id);
        $this->access->requireManage($ctx, $drawer);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $name = trim((string) $input['name']);
            if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
                $errors['name'] = 'Drawer name must be between 2 and 100 characters.';
            } else {
                $drawer->name = $name;
            }
        }
        if (array_key_exists('description', $input)) {
            $description = trim((string) $input['description']);
            if (mb_strlen($description) > 2000) {
                $errors['description'] = 'Description must be 2000 characters or fewer.';
            } else {
                $drawer->description = $description;
            }
        }
        if (array_key_exists('visibility', $input) || array_key_exists('restricted', $input)) {
            $drawer->visibility = $this->visibility($input, $drawer->visibility);
        }
        if (array_key_exists('archived', $input)) {
            $archived = Input::bool($input['archived'], $drawer->archived);
            if ($archived && !$drawer->archived) {
                $drawer->archived = true;
            } elseif (!$archived) {
                $drawer->archived = false;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $drawer->updatedAt = Dates::now();
        $this->repo->saveDrawer($drawer);
        return $this->detail($ctx, $drawer);
    }

    /** @return array<string, mixed> */
    public function showDrawer(AuthContextDTO $ctx, string $idOrKey): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $idOrKey);
        $this->access->requireView($ctx, $drawer);
        return $this->detail($ctx, $drawer);
    }

    /** @return array<string, mixed> */
    public function createNode(AuthContextDTO $ctx, string $drawerId, array $input): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $drawerId);
        $this->access->requireEdit($ctx, $drawer);
        $errors = [];
        $type = strtolower(trim((string) ($input['type'] ?? 'page')));
        if (!in_array($type, ['page', 'folder'], true)) {
            $errors['type'] = 'Select page or folder.';
        }
        $title = trim((string) ($input['title'] ?? ''));
        if (mb_strlen($title) < 1 || mb_strlen($title) > 200) {
            $errors['title'] = 'Title must be between 1 and 200 characters.';
        }
        $parentId = $this->nullableString($input['parentId'] ?? null);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        if ($parentId !== null) {
            $parent = $this->findNodeIn($nodes, $parentId);
            if ($parent === null || $parent->archived) {
                $errors['parentId'] = 'Select a valid parent folder or page in this drawer.';
            } elseif (!in_array($parent->type, ['folder', 'page'], true)) {
                $errors['parentId'] = 'Files cannot contain child nodes.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $position = 1;
        foreach ($nodes as $node) {
            if ($node->parentId === $parentId) {
                $position = max($position, $node->position + 1);
            }
        }
        $node = new DrawerNodeDTO(
            Ids::new('drn'), $ctx->tenant->id, $drawer->id, $parentId, $type, $title, $position,
            Input::bool($input['restricted'] ?? false, false), null, null, $ctx->user->id, $now, $now, false
        );
        $this->repo->saveNode($node);
        if ($type === 'page') {
            $markdown = (string) ($input['markdown'] ?? '');
            $revision = $this->createRevision($ctx, $drawer, $node, $title, $markdown, (string) ($input['message'] ?? 'Initial version'));
            $node->currentRevisionId = $revision->id;
            $node->updatedAt = Dates::now();
            $this->repo->saveNode($node);
        }
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function showNode(AuthContextDTO $ctx, string $id): array
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $this->requireNodeVisible($ctx, $drawer, $node);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function updateNode(AuthContextDTO $ctx, string $id, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireEdit($ctx, $drawer);
        $errors = [];
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if (mb_strlen($title) < 1 || mb_strlen($title) > 200) {
                $errors['title'] = 'Title must be between 1 and 200 characters.';
            } else {
                $node->title = $title;
            }
        }
        if (array_key_exists('restricted', $input)) {
            $node->restricted = Input::bool($input['restricted'], $node->restricted);
        }
        if (array_key_exists('parentId', $input)) {
            $parentId = $this->nullableString($input['parentId']);
            if ($parentId !== null) {
                $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
                $parent = $this->findNodeIn($nodes, $parentId);
                if ($parent === null || $parent->archived || $parent->id === $node->id || !in_array($parent->type, ['folder', 'page'], true)) {
                    $errors['parentId'] = 'Select a valid parent folder or page in this drawer.';
                } elseif ($this->isDescendant($nodes, $parentId, $node->id)) {
                    $errors['parentId'] = 'A page or folder cannot be moved inside itself.';
                }
            }
            $node->parentId = $parentId;
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    public function deleteNode(AuthContextDTO $ctx, string $id): int
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireEdit($ctx, $drawer);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $ids = [$node->id => true];
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($nodes as $candidate) {
                if ($candidate->parentId !== null && isset($ids[$candidate->parentId]) && !isset($ids[$candidate->id])) {
                    $ids[$candidate->id] = true;
                    $changed = true;
                }
            }
        }
        $now = Dates::now();
        foreach ($nodes as $candidate) {
            if (isset($ids[$candidate->id]) && !$candidate->archived) {
                $candidate->archived = true;
                $candidate->updatedAt = $now;
                $this->repo->saveNode($candidate);
            }
        }
        return count($ids);
    }

    /** @return array<string, mixed> */
    public function savePage(AuthContextDTO $ctx, string $id, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireEdit($ctx, $drawer);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type !== 'page') {
            throw HttpException::validation(['node' => 'Only pages can be saved as Markdown revisions.']);
        }
        $title = trim((string) ($input['title'] ?? $node->title));
        if (mb_strlen($title) < 1 || mb_strlen($title) > 200) {
            throw HttpException::validation(['title' => 'Title must be between 1 and 200 characters.']);
        }
        $markdown = is_string($input['markdown'] ?? null) ? $input['markdown'] : '';
        $limits = $this->limits();
        if (strlen($markdown) > $limits['maxPageBytes']) {
            throw HttpException::validation(['markdown' => 'Page content is too large.']);
        }
        $message = trim((string) ($input['message'] ?? ''));
        if (mb_strlen($message) > 300) {
            throw HttpException::validation(['message' => 'Revision message must be 300 characters or fewer.']);
        }
        if (array_key_exists('restricted', $input)) {
            $node->restricted = Input::bool($input['restricted'], $node->restricted);
        }
        $revision = $this->createRevision($ctx, $drawer, $node, $title, $markdown, $message);
        $node->title = $title;
        $node->currentRevisionId = $revision->id;
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function listRevisions(AuthContextDTO $ctx, string $nodeId): array
    {
        $detail = $this->showNode($ctx, $nodeId);
        if (($detail['node']['type'] ?? '') !== 'page') {
            throw HttpException::notFound('Page revisions are only available for pages.', 'revision_not_found');
        }
        return [
            'node' => $detail['node'],
            'drawer' => $detail['drawer'],
            'currentRevisionId' => $detail['node']['currentRevisionId'] ?? null,
            'revisions' => $detail['revisions'] ?? [],
            'permissions' => $detail['permissions'] ?? [],
        ];
    }

    /** @return array<string, mixed> */
    public function showRevision(AuthContextDTO $ctx, string $nodeId, string $revisionId): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $this->requireNodeVisible($ctx, $drawer, $node);
        $revision = $this->repo->findRevision($ctx->tenant->id, $revisionId);
        if ($revision === null || $revision->nodeId !== $node->id) {
            throw HttpException::notFound('Revision not found.', 'revision_not_found');
        }
        return $this->revisionPayload($revision);
    }

    /** @return array<string, mixed> */
    public function uploadImage(AuthContextDTO $ctx, string $drawerId, array $file, array $input = []): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $drawerId);
        $this->access->requireEdit($ctx, $drawer);
        $spec = $this->validateUpload($file, true);
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        $fileDto = $this->storeFile($ctx, $drawer, null, $bytes, $spec);
        $nodeId = $this->nullableString($input['nodeId'] ?? null);
        if ($nodeId !== null) {
            $node = $this->repo->findNode($ctx->tenant->id, $nodeId);
            if ($node !== null && $node->drawerId === $drawer->id) {
                $fileDto->nodeId = $node->id;
                $this->repo->saveFile($fileDto);
            }
        }
        return [
            'file' => $this->filePayload($fileDto),
            'markdownUrl' => 'drawer-file://' . $fileDto->id,
        ];
    }

    /** @return array<string, mixed> */
    public function uploadFileNode(AuthContextDTO $ctx, string $drawerId, array $file, array $input = []): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $drawerId);
        $this->access->requireEdit($ctx, $drawer);
        $spec = $this->validateUpload($file, false);
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = $spec['filename'];
        }
        if (mb_strlen($title) < 1 || mb_strlen($title) > 200) {
            throw HttpException::validation(['title' => 'Title must be between 1 and 200 characters.']);
        }
        $parentId = $this->nullableString($input['parentId'] ?? null);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        if ($parentId !== null) {
            $parent = $this->findNodeIn($nodes, $parentId);
            if ($parent === null || $parent->archived || !in_array($parent->type, ['folder', 'page'], true)) {
                throw HttpException::validation(['parentId' => 'Select a valid parent folder or page in this drawer.']);
            }
        }
        $now = Dates::now();
        $position = 1;
        foreach ($nodes as $node) {
            if ($node->parentId === $parentId) {
                $position = max($position, $node->position + 1);
            }
        }
        $node = new DrawerNodeDTO(
            Ids::new('drn'), $ctx->tenant->id, $drawer->id, $parentId, 'file', $title, $position,
            Input::bool($input['restricted'] ?? false, false), null, null, $ctx->user->id, $now, $now, false
        );
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        $fileDto = $this->storeFile($ctx, $drawer, $node->id, $bytes, $spec);
        $node->currentFileId = $fileDto->id;
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function uploadFileVersion(AuthContextDTO $ctx, string $nodeId, array $file): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireEdit($ctx, $drawer);
        if ($node->archived || $node->type !== 'file') {
            throw HttpException::validation(['node' => 'Select a file node to upload a new version.']);
        }
        $spec = $this->validateUpload($file, false);
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        $fileDto = $this->storeFile($ctx, $drawer, $node->id, $bytes, $spec);
        $node->currentFileId = $fileDto->id;
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array{file: DrawerFileDTO, bytes: string} */
    public function fileContent(AuthContextDTO $ctx, string $fileId): array
    {
        $file = $this->repo->findFile($ctx->tenant->id, $fileId);
        if ($file === null) {
            throw HttpException::notFound('File not found.', 'drawer_file_not_found');
        }
        $drawer = $this->findDrawerOrFail($ctx, $file->drawerId);
        $this->access->requireView($ctx, $drawer);
        if ($file->nodeId !== null) {
            $node = $this->repo->findNode($ctx->tenant->id, $file->nodeId);
            if ($node !== null && $node->drawerId === $drawer->id) {
                $this->requireNodeVisible($ctx, $drawer, $node);
            }
        }
        $bytes = $this->storage->read($ctx->tenant->id, $file->sha256);
        if ($bytes === null) {
            throw HttpException::notFound('Stored file content is missing.', 'drawer_file_missing');
        }
        if (!hash_equals($file->sha256, hash('sha256', $bytes))) {
            throw new HttpException(500, 'drawer_file_corrupt', 'Stored file content failed its integrity check.');
        }
        return ['file' => $file, 'bytes' => $bytes];
    }

    /** @return array<string, mixed> */
    private function detail(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $visible = [];
        $restrictedAccess = $this->access->canViewRestricted($ctx, $drawer->id);
        foreach ($nodes as $node) {
            if ($node->archived) {
                continue;
            }
            if ($node->restricted && !$restrictedAccess) {
                continue;
            }
            $visible[] = $node;
        }
        $pages = array_values(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'page'));
        usort($pages, static fn (DrawerNodeDTO $a, DrawerNodeDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        $recent = array_map(fn (DrawerNodeDTO $node): array => $this->nodeSummary($node), array_slice($pages, 0, 8));
        return [
            'id' => $drawer->id,
            'key' => $drawer->key,
            'name' => $drawer->name,
            'description' => $drawer->description,
            'visibility' => $drawer->visibility,
            'archived' => $drawer->archived,
            'createdBy' => $drawer->createdBy,
            'createdAt' => $drawer->createdAt,
            'updatedAt' => $drawer->updatedAt,
            'tree' => $this->buildTree($visible),
            'nodes' => array_map(fn (DrawerNodeDTO $node): array => $this->nodeSummary($node), $visible),
            'recentPages' => $recent,
            'counts' => [
                'pages' => count(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'page')),
                'folders' => count(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'folder')),
                'files' => count(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'file')),
            ],
            'permissions' => [
                'canEdit' => $this->access->canEdit($ctx, $drawer->id),
                'canManage' => $this->access->canManage($ctx, $drawer->id),
                'canViewRestricted' => $restrictedAccess,
            ],
            'limits' => $this->limits(),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $detail = $this->detail($ctx, $drawer);
        unset($detail['nodes'], $detail['recentPages'], $detail['limits']);
        return $detail;
    }

    /** @return array<int, array<string, mixed>> */
    private function buildTree(array $nodes): array
    {
        $byParent = [];
        foreach ($nodes as $node) {
            $key = $node->parentId ?? '';
            $byParent[$key][] = $node;
        }
        foreach ($byParent as &$list) {
            usort($list, static fn (DrawerNodeDTO $a, DrawerNodeDTO $b): int => ($a->type === 'folder' ? 0 : 1) <=> ($b->type === 'folder' ? 0 : 1) ?: ($a->position <=> $b->position) ?: strnatcasecmp($a->title, $b->title));
        }
        unset($list);
        $build = function (string $parentId) use (&$build, $byParent): array {
            $out = [];
            foreach ($byParent[$parentId] ?? [] as $node) {
                $row = $this->nodeSummary($node);
                $row['children'] = $build($node->id);
                $out[] = $row;
            }
            return $out;
        };
        return $build('');
    }

    /** @return array<string, mixed> */
    private function nodeSummary(DrawerNodeDTO $node): array
    {
        return [
            'id' => $node->id, 'drawerId' => $node->drawerId, 'parentId' => $node->parentId,
            'type' => $node->type, 'title' => $node->title, 'position' => $node->position,
            'restricted' => $node->restricted, 'currentRevisionId' => $node->currentRevisionId,
            'currentFileId' => $node->currentFileId, 'updatedAt' => $node->updatedAt,
        ];
    }

    /** @return array<string, mixed> */
    private function nodeDetail(AuthContextDTO $ctx, DrawerNodeDTO $node, DrawerDTO $drawer): array
    {
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $breadcrumbs = [];
        $byId = [];
        foreach ($nodes as $candidate) {
            $byId[$candidate->id] = $candidate;
        }
        $cursor = $node->parentId !== null ? ($byId[$node->parentId] ?? null) : null;
        $guard = 0;
        while ($cursor !== null && $guard++ < 50) {
            array_unshift($breadcrumbs, ['id' => $cursor->id, 'type' => $cursor->type, 'title' => $cursor->title]);
            $cursor = $cursor->parentId !== null ? ($byId[$cursor->parentId] ?? null) : null;
        }
        $base = $this->nodeSummary($node);
        $base['breadcrumbs'] = $breadcrumbs;
        $base['children'] = [];
        foreach ($nodes as $candidate) {
            if ($candidate->parentId === $node->id && !$candidate->archived) {
                $base['children'][] = $this->nodeSummary($candidate);
            }
        }
        $detail = [
            'node' => $base,
            'drawer' => [
                'id' => $drawer->id, 'key' => $drawer->key, 'name' => $drawer->name,
                'visibility' => $drawer->visibility, 'archived' => $drawer->archived,
            ],
            'permissions' => [
                'canEdit' => $this->access->canEdit($ctx, $drawer->id) && !$drawer->archived,
                'canManage' => $this->access->canManage($ctx, $drawer->id),
            ],
            'limits' => $this->limits(),
        ];
        if ($node->type === 'page') {
            $revisions = $this->repo->revisionsForNode($ctx->tenant->id, $node->id);
            $current = null;
            foreach ($revisions as $revision) {
                if ($revision->id === $node->currentRevisionId) {
                    $current = $revision;
                    break;
                }
            }
            if ($current === null && $revisions !== []) {
                $current = $revisions[0];
            }
            $detail['revision'] = $current !== null ? $this->revisionPayload($current, true) : null;
            $detail['revisions'] = array_map(static fn (DrawerRevisionDTO $r): array => [
                'id' => $r->id, 'revisionNumber' => $r->revisionNumber, 'parentRevisionId' => $r->parentRevisionId,
                'hash' => $r->hash, 'title' => $r->title, 'message' => $r->message,
                'authorId' => $r->authorId, 'authorName' => $r->authorName, 'createdAt' => $r->createdAt,
                'status' => $r->status, 'isCurrent' => $r->id === ($current?->id),
            ], $revisions);
        } elseif ($node->type === 'file') {
            $files = $this->repo->filesForNode($ctx->tenant->id, $node->id);
            $detail['files'] = array_map(fn (DrawerFileDTO $f): array => $this->filePayload($f), $files);
            $currentFile = null;
            foreach ($files as $file) {
                if ($file->id === $node->currentFileId) {
                    $currentFile = $file;
                    break;
                }
            }
            if ($currentFile === null && $files !== []) {
                $currentFile = $files[0];
            }
            $detail['file'] = $currentFile !== null ? $this->filePayload($currentFile) : null;
        }
        return $detail;
    }

    /** @return array<string, mixed> */
    private function revisionPayload(DrawerRevisionDTO $revision, bool $includeMarkdown = true): array
    {
        $row = [
            'id' => $revision->id, 'nodeId' => $revision->nodeId, 'revisionNumber' => $revision->revisionNumber,
            'parentRevisionId' => $revision->parentRevisionId, 'hash' => $revision->hash,
            'title' => $revision->title, 'message' => $revision->message, 'authorId' => $revision->authorId,
            'authorName' => $revision->authorName, 'createdAt' => $revision->createdAt,
            'status' => $revision->status, 'attachments' => $revision->attachments,
        ];
        if ($includeMarkdown) {
            $row['markdown'] = $revision->markdown;
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function filePayload(DrawerFileDTO $file): array
    {
        return [
            'id' => $file->id, 'drawerId' => $file->drawerId, 'nodeId' => $file->nodeId,
            'filename' => $file->filename, 'mime' => $file->mime, 'extension' => $file->extension,
            'sizeBytes' => $file->sizeBytes, 'sha256' => $file->sha256,
            'uploadedById' => $file->uploadedById, 'uploadedByName' => $file->uploadedByName,
            'createdAt' => $file->createdAt,
        ];
    }

    private function createRevision(AuthContextDTO $ctx, DrawerDTO $drawer, DrawerNodeDTO $node, string $title, string $markdown, string $message): DrawerRevisionDTO
    {
        $markdown = $this->normalizeMarkdown($markdown);
        $existing = $this->repo->revisionsForNode($ctx->tenant->id, $node->id);
        $next = 1;
        $parentRevisionId = $node->currentRevisionId;
        foreach ($existing as $rev) {
            $next = max($next, $rev->revisionNumber + 1);
        }
        $fileIds = [];
        if (preg_match_all('/drawer-file:\/\/([a-zA-Z0-9_]+)/', $markdown, $matches)) {
            $fileIds = array_values(array_unique($matches[1]));
        }
        $attachments = [];
        foreach ($fileIds as $fileId) {
            $file = $this->repo->findFile($ctx->tenant->id, $fileId);
            if ($file !== null && $file->drawerId === $drawer->id) {
                $attachments[] = [
                    'id' => $file->id, 'filename' => $file->filename, 'mime' => $file->mime,
                    'sizeBytes' => $file->sizeBytes, 'sha256' => $file->sha256,
                ];
            }
        }
        usort($attachments, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        $hash = hash('sha256', $title . "\n" . $markdown . "\n" . json_encode($attachments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $revision = new DrawerRevisionDTO(
            Ids::new('drev'), $ctx->tenant->id, $drawer->id, $node->id, $next, $parentRevisionId,
            $hash, $title, $markdown, mb_substr($message, 0, 300), $attachments, $ctx->user->id, $ctx->user->name, Dates::now(), 'draft'
        );
        $this->repo->saveRevision($revision);
        return $revision;
    }

    /** @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file @return array{filename:string,extension:string,mime:string,contentType:string} */
    private function validateUpload(array $file, bool $imageOnly): array
    {
        $limits = $this->limits();
        $errors = [];
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            $errors['file'] = match ($uploadError) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large for the server upload limit.',
                UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
                UPLOAD_ERR_PARTIAL => 'The file upload was interrupted. Please try again.',
                default => 'The file could not be uploaded.',
            };
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if (!isset($errors['file']) && ($tmp === '' || !is_file($tmp) || !is_readable($tmp))) {
            $errors['file'] = 'The uploaded file is not available.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $size = filesize($tmp);
        if ($size === false || $size <= 0) {
            throw HttpException::validation(['file' => 'The file is empty.']);
        }
        if ($size > $limits['effectiveMaxBytes']) {
            throw HttpException::validation(['file' => sprintf('The file exceeds the upload limit of %d MB (adjust PHP upload_max_filesize / post_max_size and Doc Drawer configuration to change this).', (int) floor($limits['effectiveMaxBytes'] / 1_048_576))]);
        }
        $original = trim((string) ($file['name'] ?? 'file'));
        $original = basename(str_replace('\\', '/', $original));
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $filename = $this->safeFilename($original, $extension);
        $cfg = $this->config->get('drawer', []);
        $spec = null;
        foreach ((is_array($cfg['allowed'] ?? null) ? $cfg['allowed'] : []) as $candidate) {
            if (is_array($candidate) && in_array($extension, array_map('strval', $candidate['extensions'] ?? []), true)) {
                $spec = $candidate;
                break;
            }
        }
        if ($spec === null) {
            throw HttpException::validation(['file' => 'This file type is not allowed in Doc Drawer.']);
        }
        $contentType = (string) ($spec['contentType'] ?? 'application/octet-stream');
        if ($imageOnly && !str_starts_with($contentType, 'image/')) {
            throw HttpException::validation(['file' => 'Only PNG, JPEG, GIF or WebP images can be pasted into pages.']);
        }
        $bytes = (string) file_get_contents($tmp);
        $magic = (string) ($spec['requiresMagic'] ?? '');
        if ($magic === 'image') {
            $info = @getimagesize($tmp);
            $detected = is_array($info) ? (string) ($info['mime'] ?? '') : '';
            if ($detected === '' || !in_array($detected, array_map('strval', $spec['mimes'] ?? []), true)) {
                throw HttpException::validation(['file' => 'The file content is not a valid image of the selected type.']);
            }
        } elseif ($magic === 'pdf') {
            if (!str_starts_with($bytes, '%PDF-')) {
                throw HttpException::validation(['file' => 'The file content is not a valid PDF.']);
            }
        } elseif ($magic === 'zip') {
            if (!str_starts_with($bytes, "PK")) {
                throw HttpException::validation(['file' => 'The file content is not a valid ZIP-based Office document.']);
            }
        }
        if (!empty($spec['textOnly'])) {
            if (str_contains($bytes, "\0") || preg_match('//u', $bytes) !== 1) {
                throw HttpException::validation(['file' => 'Text files must be valid UTF-8 without binary content.']);
            }
        }
        return ['filename' => $filename, 'extension' => $extension, 'mime' => $contentType, 'contentType' => $contentType];
    }

    /** @param array{filename:string,extension:string,mime:string,contentType:string} $spec */
    private function storeFile(AuthContextDTO $ctx, DrawerDTO $drawer, ?string $nodeId, string $bytes, array $spec): DrawerFileDTO
    {
        $sha = hash('sha256', $bytes);
        $this->storage->write($ctx->tenant->id, $sha, $bytes);
        $file = new DrawerFileDTO(
            Ids::new('drf'), $ctx->tenant->id, $drawer->id, $nodeId, $spec['filename'],
            $spec['contentType'], $spec['extension'], strlen($bytes), $sha, $ctx->user->id, $ctx->user->name, Dates::now()
        );
        $this->repo->saveFile($file);
        return $file;
    }

    private function safeFilename(string $name, string $extension): string
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? 'file');
        $name = preg_replace('/[^\p{L}\p{N}._\- ()\[\]]+/u', '_', $name) ?? 'file';
        $name = ltrim($name, '.');
        if ($name === '' || $name === $extension) {
            $name = 'file' . ($extension !== '' ? '.' . $extension : '');
        }
        if (mb_strlen($name) > 160) {
            $base = mb_substr($name, 0, 120);
            $name = $base . ($extension !== '' ? '.' . $extension : '');
        }
        return $name;
    }

    private function normalizeMarkdown(string $markdown): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $markdown);
        $text = preg_replace('/^[ \t]*<br\s*\/?>[ \t]*$/im', '', $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/i', "\\\n", $text) ?? $text;
        return $text;
    }

    private function requireNodeVisible(AuthContextDTO $ctx, DrawerDTO $drawer, DrawerNodeDTO $node): void
    {
        if ($node->restricted && !$this->access->canViewRestricted($ctx, $drawer->id)) {
            throw HttpException::forbidden('You do not have permission to view this restricted document.');
        }
    }

    private function visibility(array $input, string $fallback = 'tenant'): string
    {
        if (array_key_exists('visibility', $input)) {
            $value = strtolower(trim((string) $input['visibility']));
            if (in_array($value, ['tenant', 'restricted'], true)) {
                return $value;
            }
            throw HttpException::validation(['visibility' => 'Select tenant-wide or restricted visibility.']);
        }
        if (array_key_exists('restricted', $input) && Input::bool($input['restricted'], false)) {
            return 'restricted';
        }
        return $fallback;
    }

    private function findDrawerOrFail(AuthContextDTO $ctx, string $idOrKey): DrawerDTO
    {
        $drawer = $this->repo->findDrawer($ctx->tenant->id, $idOrKey) ?? $this->repo->findDrawerByKey($ctx->tenant->id, strtoupper($idOrKey));
        if ($drawer === null) {
            throw HttpException::notFound('Drawer not found.', 'drawer_not_found');
        }
        return $drawer;
    }

    private function findNodeOrFail(AuthContextDTO $ctx, string $id): DrawerNodeDTO
    {
        $node = $this->repo->findNode($ctx->tenant->id, $id);
        if ($node === null) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        return $node;
    }

    private function findNodeIn(array $nodes, string $id): ?DrawerNodeDTO
    {
        foreach ($nodes as $node) {
            if ($node->id === $id) {
                return $node;
            }
        }
        return null;
    }

    private function isDescendant(array $nodes, string $candidateParentId, string $nodeId): bool
    {
        $cursorId = $candidateParentId;
        $guard = 0;
        while ($cursorId !== null && $guard++ < 100) {
            if ($cursorId === $nodeId) {
                return true;
            }
            $parent = $this->findNodeIn($nodes, $cursorId);
            $cursorId = $parent?->parentId;
        }
        return false;
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = trim((string) $value);
        return $text !== '' ? $text : null;
    }

    private function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1' || $value === '0') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $num = (float) $value;
        return match ($unit) {
            'g' => (int) ($num * 1024 * 1024 * 1024),
            'm' => (int) ($num * 1024 * 1024),
            'k' => (int) ($num * 1024),
            default => (int) $num,
        };
    }
}
