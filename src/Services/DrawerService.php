<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\DrawerFileDTO;
use TinyTickets\Dto\DrawerNodeDTO;
use TinyTickets\Dto\DrawerRevisionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerManifestVerifier;
use TinyTickets\Support\DrawioRenderer;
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
        private readonly ?GroupRepositoryInterface $groups = null,
        private readonly ?StorageInterface $store = null,
        private readonly ?DrawerConnectorService $connectors = null,
        private readonly ?DrawerArchiveService $drawerArchive = null,
        private readonly ?AppEventService $events = null,
    ) {
    }

    private const TEMPLATE_FILE = 'drawer_templates.json';
    private const TEMPLATE_DOC = ['version' => 1, 'items' => []];
    private const COMMENT_FILE = 'drawer_comments.json';
    private const COMMENT_DOC = ['version' => 1, 'items' => []];
    private const MANIFEST_FILE = 'drawer_manifests.json';
    private const MANIFEST_DOC = ['version' => 1, 'items' => []];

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
            'maxDiagramBytes' => max(1024, (int) ($cfg['maxDiagramBytes'] ?? 1048576)),
            'php' => [
                'uploadMaxBytes' => $upload,
                'postMaxBytes' => $post,
                'maxFileUploads' => (int) ini_get('max_file_uploads'),
            ],
            'allowed' => $allowed,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function builtInTemplates(): array
    {
        $cfg = $this->config->get('drawer', []);
        $rows = is_array($cfg['templates'] ?? null) ? $cfg['templates'] : [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'], $row['label'], $row['markdown'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $row['id'],
                'tenantId' => '',
                'label' => (string) $row['label'],
                'description' => (string) ($row['description'] ?? ''),
                'titlePrefix' => (string) ($row['titlePrefix'] ?? ''),
                'icon' => (string) ($row['icon'] ?? 'bi-file-earmark-text'),
                'markdown' => (string) $row['markdown'],
                'headings' => array_values(array_map('strval', is_array($row['headings'] ?? null) ? $row['headings'] : [])),
                'active' => true,
                'builtIn' => true,
                'createdAt' => '',
                'updatedAt' => '',
            ];
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function customTemplates(string $tenantId, bool $includeInactive = true): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::TEMPLATE_FILE, self::TEMPLATE_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (!is_array($row) || ($row['tenantId'] ?? null) !== $tenantId) {
                continue;
            }
            if (!$includeInactive && !($row['active'] ?? true)) {
                continue;
            }
            $out[] = $this->normaliseTemplate($row, $tenantId);
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp((string) $a['label'], (string) $b['label']));
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    public function allTemplates(string $tenantId, bool $includeInactive = false): array
    {
        return array_merge($this->builtInTemplates(), $this->customTemplates($tenantId, $includeInactive));
    }

    /** @return array<string, mixed> */
    public function templateFor(string $tenantId, string $id): ?array
    {
        foreach ($this->allTemplates($tenantId, false) as $template) {
            if ($template['id'] === $id) {
                return $template;
            }
        }
        return null;
    }

    /** @return array{templates:array<int,array<string,mixed>>,permissions:array{canManage:bool}} */
    public function listTemplates(AuthContextDTO $ctx): array
    {
        $canManage = $this->access->canManageDrawers($ctx);
        return [
            'templates' => $this->allTemplates($ctx->tenant->id, $canManage),
            'permissions' => ['canManage' => $canManage],
        ];
    }

    /** @return array<string, mixed> */
    public function createTemplate(AuthContextDTO $ctx, array $input): array
    {
        $this->access->requireManageAny($ctx);
        $errors = [];
        $clean = $this->validateTemplateInput($ctx->tenant->id, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $row = $clean + [
            'id' => Ids::new('dtpl'),
            'tenantId' => $ctx->tenant->id,
            'createdBy' => $ctx->user->id,
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $this->saveCustomTemplate($row);
        return ['template' => $this->normaliseTemplate($row, $ctx->tenant->id)];
    }

    /** @return array<string, mixed> */
    public function updateTemplate(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->access->requireManageAny($ctx);
        $existing = $this->findCustomTemplate($ctx->tenant->id, $id);
        if ($existing === null) {
            if ($this->isBuiltInTemplateId($id)) {
                throw HttpException::conflict('Built-in Doc Drawer templates are configured in config/itsm/drawer.json and cannot be edited in the tenant.', 'drawer_template_builtin');
            }
            throw HttpException::notFound('Page template not found.', 'drawer_template_not_found');
        }
        $errors = [];
        $clean = $this->validateTemplateInput($ctx->tenant->id, array_merge($existing, $input), $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $row = array_merge($existing, $clean, ['updatedAt' => Dates::now()]);
        $this->saveCustomTemplate($row);
        return ['template' => $this->normaliseTemplate($row, $ctx->tenant->id)];
    }

    /** @return array<string, mixed> */
    public function deleteTemplate(AuthContextDTO $ctx, string $id): array
    {
        $this->access->requireManageAny($ctx);
        if ($this->isBuiltInTemplateId($id)) {
            throw HttpException::conflict('Built-in Doc Drawer templates cannot be deleted in the tenant.', 'drawer_template_builtin');
        }
        if ($this->findCustomTemplate($ctx->tenant->id, $id) === null) {
            throw HttpException::notFound('Page template not found.', 'drawer_template_not_found');
        }
        if ($this->store !== null) {
            $this->store->mutateTenant($ctx->tenant->id, self::TEMPLATE_FILE, static function (array &$doc) use ($ctx, $id): void {
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $doc['items'] = array_values(array_filter($items, static fn (mixed $row): bool => !(is_array($row) && ($row['tenantId'] ?? null) === $ctx->tenant->id && ($row['id'] ?? null) === $id)));
            }, self::TEMPLATE_DOC);
        }
        return ['deleted' => true, 'id' => $id];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportTemplatesForTenant(string $tenantId): array
    {
        return $this->customTemplates($tenantId, true);
    }

    /** @param array<int, array<string, mixed>> $rows @param array<string, string> $userMap */
    public function importTemplates(array $rows, string $tenantId, array $userMap = [], bool $dry = false): int
    {
        if ($this->store === null) {
            return 0;
        }
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $now = Dates::now();
            $row = [
                'id' => Ids::new('dtpl'),
                'tenantId' => $tenantId,
                'label' => trim((string) ($raw['label'] ?? '')),
                'description' => trim((string) ($raw['description'] ?? '')),
                'titlePrefix' => trim((string) ($raw['titlePrefix'] ?? '')),
                'icon' => trim((string) ($raw['icon'] ?? 'bi-file-earmark-text')),
                'markdown' => (string) ($raw['markdown'] ?? ''),
                'headings' => array_values(array_map('strval', is_array($raw['headings'] ?? null) ? $raw['headings'] : [])),
                'active' => (bool) ($raw['active'] ?? true),
                'createdBy' => is_string($raw['createdBy'] ?? null) && isset($userMap[$raw['createdBy']]) ? $userMap[$raw['createdBy']] : null,
                'createdAt' => $now,
                'updatedAt' => $now,
            ];
            if ($row['label'] === '' || trim($row['markdown']) === '') {
                continue;
            }
            $count++;
            if (!$dry) {
                $this->saveCustomTemplate($row);
            }
        }
        return $count;
    }

    /** @return array<string, mixed> */
    private function normaliseTemplate(array $row, string $tenantId): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'tenantId' => $tenantId,
            'label' => (string) ($row['label'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'titlePrefix' => (string) ($row['titlePrefix'] ?? ''),
            'icon' => (string) ($row['icon'] ?? 'bi-file-earmark-text'),
            'markdown' => (string) ($row['markdown'] ?? ''),
            'headings' => array_values(array_map('strval', is_array($row['headings'] ?? null) ? $row['headings'] : [])),
            'active' => (bool) ($row['active'] ?? true),
            'builtIn' => false,
            'createdAt' => (string) ($row['createdAt'] ?? ''),
            'updatedAt' => (string) ($row['updatedAt'] ?? ''),
        ];
    }

    private function validateTemplateInput(string $tenantId, array $input, ?array $existing, array &$errors): array
    {
        $label = trim((string) ($input['label'] ?? ''));
        if (mb_strlen($label) < 2 || mb_strlen($label) > 100) {
            $errors['label'] = 'Template label must be between 2 and 100 characters.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Template description must be 500 characters or fewer.';
        }
        $titlePrefix = trim((string) ($input['titlePrefix'] ?? ''));
        if (mb_strlen($titlePrefix) > 100) {
            $errors['titlePrefix'] = 'Default title prefix must be 100 characters or fewer.';
        }
        $icon = trim((string) ($input['icon'] ?? ($existing['icon'] ?? 'bi-file-earmark-text')));
        if ($icon === '') {
            $icon = 'bi-file-earmark-text';
        }
        if (preg_match('/^bi-[a-z0-9-]+$/', $icon) !== 1) {
            $errors['icon'] = 'Icon must be a Bootstrap Icons class such as bi-file-earmark-text.';
        }
        $markdown = (string) ($input['markdown'] ?? '');
        if (trim($markdown) === '') {
            $errors['markdown'] = 'Enter the Markdown scaffold for this template.';
        }
        $limits = $this->limits();
        if (strlen($markdown) > $limits['maxPageBytes']) {
            $errors['markdown'] = 'Template Markdown is too large.';
        }
        $headings = [];
        $rawHeadings = $input['headings'] ?? [];
        if (is_string($rawHeadings)) {
            $rawHeadings = preg_split('/\r?\n/', $rawHeadings) ?: [];
        }
        if (is_array($rawHeadings)) {
            foreach ($rawHeadings as $heading) {
                $text = trim((string) $heading);
                if ($text === '') {
                    continue;
                }
                if (mb_strlen($text) > 120) {
                    $errors['headings'] = 'Each configured heading must be 120 characters or fewer.';
                    break;
                }
                $headings[] = $text;
                if (count($headings) > 20) {
                    $errors['headings'] = 'A template can declare at most 20 headings.';
                    break;
                }
            }
        }
        $active = array_key_exists('active', $input) ? Input::bool($input['active'], $existing['active'] ?? true) : (bool) ($existing['active'] ?? true);
        return [
            'label' => $label,
            'description' => $description,
            'titlePrefix' => $titlePrefix,
            'icon' => $icon,
            'markdown' => $markdown,
            'headings' => array_values(array_unique($headings)),
            'active' => $active,
        ];
    }

    private function isBuiltInTemplateId(string $id): bool
    {
        foreach ($this->builtInTemplates() as $template) {
            if ($template['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    private function findCustomTemplate(string $tenantId, string $id): ?array
    {
        foreach ($this->customTemplates($tenantId, true) as $template) {
            if ($template['id'] === $id) {
                return $template;
            }
        }
        return null;
    }

    private function saveCustomTemplate(array $row): void
    {
        if ($this->store === null) {
            return;
        }
        $this->store->mutateTenant((string) $row['tenantId'], self::TEMPLATE_FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ($existing['tenantId'] ?? null) === ($row['tenantId'] ?? null) && ($existing['id'] ?? null) === ($row['id'] ?? null)) {
                    $doc['items'][$index] = $row;
                    return;
                }
            }
            $doc['items'][] = $row;
        }, self::TEMPLATE_DOC);
    }

    public function renderTemplateMarkdown(array $template, string $title, ?string $date = null): string
    {
        $date ??= gmdate('Y-m-d');
        return str_replace(['{{title}}', '{{date}}'], [$title, $date], (string) ($template['markdown'] ?? ''));
    }

    /** @return array<string, mixed> */
    public function listComments(AuthContextDTO $ctx, string $nodeId): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node, $nodes);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type !== 'page') {
            throw HttpException::validation(['node' => 'Comments are available on Markdown pages.']);
        }
        $canSeeDrafts = $this->nodeDraftAccess($nodePerms);
        if (!$canSeeDrafts && $node->publishedRevisionId === null) {
            throw HttpException::notFound('Document has not been published yet.', 'drawer_page_unpublished');
        }
        $revisions = $this->repo->revisionsForNode($ctx->tenant->id, $node->id);
        $displayRevision = null;
        foreach ($revisions as $revision) {
            if ($canSeeDrafts) {
                if ($revision->id === $node->currentRevisionId) {
                    $displayRevision = $revision;
                    break;
                }
            } elseif ($revision->id === $node->publishedRevisionId) {
                $displayRevision = $revision;
                break;
            }
        }
        if ($displayRevision === null && $revisions !== []) {
            $displayRevision = $canSeeDrafts ? $revisions[0] : null;
        }
        $users = $this->userNames($ctx->tenant->id);
        $visibleRevisionIds = [];
        foreach ($revisions as $revision) {
            if ($canSeeDrafts || in_array($revision->status, ['published', 'superseded'], true)) {
                $visibleRevisionIds[$revision->id] = true;
            }
        }
        $rows = [];
        foreach ($this->commentsForNode($ctx->tenant->id, $node->id) as $comment) {
            $anchor = is_array($comment['anchor'] ?? null) ? $comment['anchor'] : null;
            if (!$canSeeDrafts && $anchor !== null) {
                $anchorRev = (string) ($anchor['revisionId'] ?? '');
                if ($anchorRev !== '' && !isset($visibleRevisionIds[$anchorRev])) {
                    continue;
                }
            }
            $rows[] = $this->decorateComment($comment, $displayRevision, $users);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($a['createdAt'] ?? ''), (string) ($b['createdAt'] ?? '')) ?: strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? '')));
        $operations = $this->access->nodeOperationMap($ctx, $drawer, $nodes, $node);
        $canResolve = (bool) ($operations['resolve'] ?? false);
        $canComment = (bool) ($operations['comment'] ?? false) && ($canSeeDrafts || $node->publishedRevisionId !== null);
        return [
            'nodeId' => $node->id,
            'drawerId' => $drawer->id,
            'revisionId' => $displayRevision?->id,
            'comments' => $rows,
            'total' => count($rows),
            'permissions' => [
                'canComment' => $canComment,
                'canResolve' => $canResolve,
                'canSeeDrafts' => $canSeeDrafts,
            ],
            'accessMap' => [
                'view' => (bool) ($operations['view'] ?? false),
                'comment' => $canComment,
                'resolve' => $canResolve,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function createComment(AuthContextDTO $ctx, string $nodeId, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type !== 'page') {
            throw HttpException::validation(['node' => 'Comments are available on Markdown pages.']);
        }
        $canSeeDrafts = $this->nodeDraftAccess($nodePerms);
        if (!$canSeeDrafts && $node->publishedRevisionId === null) {
            throw HttpException::notFound('Document has not been published yet.', 'drawer_page_unpublished');
        }
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        $errors = [];
        $body = trim((string) ($input['body'] ?? ''));
        if (mb_strlen($body) < 1 || mb_strlen($body) > 4000) {
            $errors['body'] = 'Comment must be between 1 and 4000 characters.';
        }
        $parentId = trim((string) ($input['parentId'] ?? ''));
        $parentId = $parentId !== '' ? $parentId : null;
        $parent = null;
        if ($parentId !== null) {
            $parent = $this->findComment($ctx->tenant->id, $parentId);
            if ($parent === null || ($parent['nodeId'] ?? null) !== $node->id) {
                $errors['parentId'] = 'Select a comment thread from this page.';
            } else {
                $rootId = (string) ($parent['parentId'] ?? $parent['id']);
                $root = $this->findComment($ctx->tenant->id, $rootId);
                if ($root !== null && !empty($root['resolved'])) {
                    throw HttpException::conflict('This comment thread is resolved. Reopen it before replying.', 'drawer_comment_thread_resolved');
                }
            }
        }
        $anchor = null;
        if (array_key_exists('anchor', $input) && $input['anchor'] !== null && $input['anchor'] !== '') {
            if (!is_array($input['anchor'])) {
                $errors['anchor'] = 'Comment anchor must include a quoted selection.';
            } elseif ($parentId !== null) {
                $errors['anchor'] = 'Inline anchors can only be set on a new thread.';
            } else {
                $quote = trim((string) ($input['anchor']['quote'] ?? ''));
                $start = Input::int($input['anchor']['start'] ?? null, 0);
                $end = Input::int($input['anchor']['end'] ?? null, $start + mb_strlen($quote));
                $anchorRevisionId = trim((string) ($input['anchor']['revisionId'] ?? ($input['revisionId'] ?? '')));
                if ($anchorRevisionId === '' && $node->currentRevisionId !== null) {
                    $anchorRevisionId = $node->currentRevisionId;
                }
                $revision = $anchorRevisionId !== '' ? $this->repo->findRevision($ctx->tenant->id, $anchorRevisionId) : null;
                if (mb_strlen($quote) < 1 || mb_strlen($quote) > 1000) {
                    $errors['anchor'] = 'Select up to 1000 characters to anchor the comment.';
                } elseif ($start === null || $end === null || $start < 0 || $end < $start) {
                    $errors['anchor'] = 'Inline anchor offsets are invalid.';
                } elseif ($revision === null || $revision->nodeId !== $node->id) {
                    $errors['anchor'] = 'Select a valid page revision for the inline anchor.';
                } elseif (!$canSeeDrafts && $revision->id !== $node->publishedRevisionId) {
                    $errors['anchor'] = 'Inline comments can only be anchored to the published revision.';
                } else {
                    $anchor = [
                        'quote' => $quote,
                        'start' => $start,
                        'end' => max($end, $start),
                        'revisionId' => $revision->id,
                    ];
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $id = Ids::new('dcm');
        $comment = [
            'id' => $id,
            'tenantId' => $ctx->tenant->id,
            'drawerId' => $drawer->id,
            'nodeId' => $node->id,
            'revisionId' => $anchor !== null ? $anchor['revisionId'] : ($node->currentRevisionId ?? $node->publishedRevisionId),
            'parentId' => $parentId,
            'body' => $body,
            'anchor' => $anchor,
            'resolved' => false,
            'resolvedBy' => null,
            'resolvedByName' => null,
            'resolvedAt' => null,
            'authorId' => $ctx->user->id,
            'authorName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedAt' => $now,
            'events' => [[
                'id' => Ids::new('dce'), 'type' => $parentId !== null ? 'reply' : 'created',
                'at' => $now, 'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => $parentId !== null ? 'Reply added.' : ($anchor !== null ? 'Inline comment created.' : 'Page comment created.'),
            ]],
        ];
        $this->saveComment($comment);
        $users = $this->userNames($ctx->tenant->id);
        $displayRevision = $this->displayRevisionFor($ctx, $drawer, $node);
        return ['comment' => $this->decorateComment($comment, $displayRevision, $users)];
    }

    /** @return array<string, mixed> */
    public function setCommentResolved(AuthContextDTO $ctx, string $commentId, bool $resolved): array
    {
        $comment = $this->findComment($ctx->tenant->id, $commentId);
        if ($comment === null) {
            throw HttpException::notFound('Comment not found.', 'drawer_comment_not_found');
        }
        $node = $this->findNodeOrFail($ctx, (string) $comment['nodeId']);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $this->requireNodeVisible($ctx, $drawer, $node);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $canResolve = $this->access->canNodeOperation($ctx, $drawer, $nodes, $node, 'resolve');
        if (!$canResolve) {
            throw HttpException::forbidden('Only drawer authors, reviewers or admins can resolve or reopen comment threads.');
        }
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        if (($comment['parentId'] ?? null) !== null) {
            $rootId = (string) $comment['parentId'];
            $root = $this->findComment($ctx->tenant->id, $rootId);
            if ($root === null) {
                throw HttpException::notFound('Comment thread not found.', 'drawer_comment_not_found');
            }
            $comment = $root;
            $commentId = (string) $root['id'];
        }
        $already = (bool) ($comment['resolved'] ?? false);
        if ($already !== $resolved) {
            $now = Dates::now();
            $comment['resolved'] = $resolved;
            $comment['resolvedBy'] = $resolved ? $ctx->user->id : null;
            $comment['resolvedByName'] = $resolved ? $ctx->user->name : null;
            $comment['resolvedAt'] = $resolved ? $now : null;
            $comment['updatedAt'] = $now;
            $comment['events'] = array_slice(array_merge(is_array($comment['events'] ?? null) ? $comment['events'] : [], [[
                'id' => Ids::new('dce'), 'type' => $resolved ? 'resolved' : 'reopened',
                'at' => $now, 'byId' => $ctx->user->id, 'byName' => $ctx->user->name,
                'summary' => $resolved ? 'Thread resolved.' : 'Thread reopened.',
            ]]), -100);
            $this->replaceComment($ctx->tenant->id, $comment);
        }
        $users = $this->userNames($ctx->tenant->id);
        $displayRevision = $this->displayRevisionFor($ctx, $drawer, $node);
        return ['comment' => $this->decorateComment($comment, $displayRevision, $users)];
    }

    /** @return array<string, mixed> */
    public function deleteComment(AuthContextDTO $ctx, string $commentId): array
    {
        $comment = $this->findComment($ctx->tenant->id, $commentId);
        if ($comment === null) {
            throw HttpException::notFound('Comment not found.', 'drawer_comment_not_found');
        }
        $node = $this->findNodeOrFail($ctx, (string) $comment['nodeId']);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node);
        $isAuthor = ($comment['authorId'] ?? null) === $ctx->user->id;
        $isManager = $nodePerms['manage'] || $nodePerms['edit'];
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if (!$isAuthor && !$isManager) {
            throw HttpException::forbidden('Only the comment author or a drawer editor/admin can delete this comment.');
        }
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        if (($comment['parentId'] ?? null) === null) {
            $this->store->mutateTenant($ctx->tenant->id, self::COMMENT_FILE, static function (array &$doc) use ($ctx, $commentId): void {
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $doc['items'] = array_values(array_filter($items, static fn (mixed $row): bool => !(is_array($row) && ($row['tenantId'] ?? null) === $ctx->tenant->id && (($row['id'] ?? null) === $commentId || ($row['parentId'] ?? null) === $commentId))));
            }, self::COMMENT_DOC);
        } else {
            $this->store->mutateTenant($ctx->tenant->id, self::COMMENT_FILE, static function (array &$doc) use ($ctx, $commentId): void {
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $doc['items'] = array_values(array_filter($items, static fn (mixed $row): bool => !(is_array($row) && ($row['tenantId'] ?? null) === $ctx->tenant->id && ($row['id'] ?? null) === $commentId)));
            }, self::COMMENT_DOC);
        }
        return ['deleted' => true, 'id' => $commentId];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportCommentsForTenant(string $tenantId): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::COMMENT_FILE, self::COMMENT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $drawerMap
     * @param array<string, string> $nodeMap
     * @param array<string, string> $revisionMap
     * @param array<string, string> $userMap
     */
    public function importComments(array $rows, string $tenantId, array $drawerMap, array $nodeMap, array $revisionMap, array $userMap, bool $dry = false): int
    {
        if ($this->store === null) {
            return 0;
        }
        $commentMap = [];
        foreach ($rows as $raw) {
            if (is_array($raw) && is_string($raw['id'] ?? null)) {
                $commentMap[$raw['id']] = Ids::new('dcm');
            }
        }
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null) || !isset($commentMap[$raw['id']])) {
                continue;
            }
            $mappedNode = $this->mapId($raw['nodeId'] ?? null, $nodeMap);
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            if ($mappedNode === null || $mappedDrawer === null) {
                continue;
            }
            $raw['id'] = $commentMap[$raw['id']];
            $raw['tenantId'] = $tenantId;
            $raw['drawerId'] = $mappedDrawer;
            $raw['nodeId'] = $mappedNode;
            $raw['revisionId'] = $this->mapId($raw['revisionId'] ?? null, $revisionMap);
            $raw['parentId'] = $this->mapId($raw['parentId'] ?? null, $commentMap);
            $raw['authorId'] = isset($raw['authorId']) && is_string($raw['authorId']) && isset($userMap[$raw['authorId']]) ? $userMap[$raw['authorId']] : null;
            $raw['resolvedBy'] = isset($raw['resolvedBy']) && is_string($raw['resolvedBy']) && isset($userMap[$raw['resolvedBy']]) ? $userMap[$raw['resolvedBy']] : null;
            if (is_array($raw['anchor'] ?? null)) {
                $anchorRev = $raw['anchor']['revisionId'] ?? null;
                $mappedAnchor = is_string($anchorRev) ? ($revisionMap[$anchorRev] ?? null) : null;
                if ($mappedAnchor === null) {
                    $raw['anchor'] = null;
                } else {
                    $raw['anchor']['revisionId'] = $mappedAnchor;
                }
            }
            $events = [];
            foreach ((is_array($raw['events'] ?? null) ? $raw['events'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['id'] = Ids::new('dce');
                $event['byId'] = isset($event['byId']) && is_string($event['byId']) && isset($userMap[$event['byId']]) ? $userMap[$event['byId']] : null;
                $events[] = $event;
            }
            $raw['events'] = $events;
            $count++;
            if (!$dry) {
                $this->saveComment($raw);
            }
        }
        return $count;
    }


    /** @return array<string, mixed> */
    public function listManifests(AuthContextDTO $ctx, string $nodeId): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type !== 'page') {
            throw HttpException::validation(['node' => 'Snapshot manifests are available on Markdown pages.']);
        }
        $canSeeDrafts = $this->nodeDraftAccess($nodePerms);
        if (!$canSeeDrafts && $node->publishedRevisionId === null) {
            throw HttpException::notFound('Document has not been published yet.', 'drawer_page_unpublished');
        }
        $manifests = [];
        foreach ($this->manifestsForNode($ctx->tenant->id, $node->id) as $manifest) {
            if (!$this->manifestVisibleTo($ctx, $manifest, $canSeeDrafts)) {
                continue;
            }
            $manifests[] = $this->manifestPayload($ctx, $manifest);
        }
        usort($manifests, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $operations = $this->access->nodeOperationMap($ctx, $drawer, $nodes, $node);
        $canManageManifest = (bool) ($operations['manifest_create'] ?? false);
        return [
            'nodeId' => $node->id,
            'drawerId' => $drawer->id,
            'revisionId' => $canSeeDrafts ? $node->currentRevisionId : $node->publishedRevisionId,
            'manifests' => $manifests,
            'total' => count($manifests),
            'permissions' => [
                'canCreate' => $canManageManifest,
                'canSign' => (bool) ($operations['manifest_sign'] ?? false),
                'canManage' => $canManageManifest,
                'canSeeDrafts' => $canSeeDrafts,
            ],
            'accessMap' => [
                'view' => (bool) ($operations['view'] ?? false),
                'manifest_create' => $canManageManifest,
                'manifest_sign' => (bool) ($operations['manifest_sign'] ?? false),
                'manifest_revoke' => (bool) ($operations['manifest_revoke'] ?? false),
                'manifest_verify' => (bool) ($operations['manifest_verify'] ?? false),
                'download' => (bool) ($operations['download'] ?? false),
            ],
        ];
    }

    /**
     * Ensure the restricted Doc Drawer used for governance assessment
     * evidence exists and that active governance participants can read it.
     * Called by the trusted Governance backend service; normal drawer ACLs
     * still restrict access to other users.
     *
     * @return array<string, mixed>
     */
    public function ensureGovernanceEvidenceDrawer(string $tenantId, string $actorId, string $actorName): array
    {
        $drawer = $this->repo->findDrawerByKey($tenantId, 'GOV');
        $now = Dates::now();
        $created = false;
        if ($drawer === null) {
            $drawer = new DrawerDTO(
                Ids::new('drw'), $tenantId, 'GOV', 'Governance evidence',
                'Restricted, audit-safe governance assessment snapshots, evidence files and approved snapshot manifests.',
                'restricted', $actorId, $now, $now, false, [], []
            );
            $created = true;
        }
        $changed = $created || $drawer->visibility !== 'restricted';
        $drawer->visibility = 'restricted';
        $drawer->archived = false;
        $existing = [];
        foreach ($drawer->access as $entry) {
            $key = (string) ($entry['principalType'] ?? '') . ':' . (string) ($entry['principalId'] ?? '');
            $existing[$key] = (string) ($entry['role'] ?? '');
        }
        $rolePrefs = DrawerPolicies::GOVERNANCE_ROLE_PREFERENCES;
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active) {
                continue;
            }
            $bestRole = null;
            $bestRank = 0;
            foreach ($rolePrefs as $roleId => [$drawerRole, $rank]) {
                if (in_array($roleId, $user->roles, true) && $rank > $bestRank) {
                    $bestRole = $drawerRole;
                    $bestRank = $rank;
                }
            }
            if ($bestRole === null) {
                continue;
            }
            $key = 'user:' . $user->id;
            if (!isset($existing[$key]) || $existing[$key] !== $bestRole) {
                $drawer->access = array_values(array_filter($drawer->access, static fn (array $e): bool => !(($e['principalType'] ?? '') === 'user' && ($e['principalId'] ?? '') === $user->id)));
                $drawer->access[] = ['principalType' => 'user', 'principalId' => $user->id, 'role' => $bestRole];
                $existing[$key] = $bestRole;
                $changed = true;
            }
        }
        $actorKey = 'user:' . $actorId;
        if (!isset($existing[$actorKey])) {
            $drawer->access[] = ['principalType' => 'user', 'principalId' => $actorId, 'role' => DrawerPolicies::ROLE_ADMIN];
            $changed = true;
        }
        if ($changed) {
            $drawer->updatedAt = $now;
            $drawer->accessEvents[] = [
                'id' => Ids::new('dae'),
                'type' => $created ? 'drawer_created' : 'drawer_access_updated',
                'at' => $now,
                'by' => $actorId,
                'byName' => $actorName,
                'scope' => 'drawer',
                'summary' => $created ? 'Governance evidence drawer created.' : 'Governance evidence drawer access synchronised.',
            ];
            if (count($drawer->accessEvents) > 100) {
                $drawer->accessEvents = array_slice($drawer->accessEvents, -100);
            }
            $this->repo->saveDrawer($drawer);
        }
        return [
            'id' => $drawer->id,
            'key' => $drawer->key,
            'name' => $drawer->name,
            'visibility' => $drawer->visibility,
            'created' => $created,
            'drawerLink' => '/drawer/drawers/' . rawurlencode($drawer->id),
        ];
    }

    /**
     * Store an evidence upload in the governance evidence drawer's
     * content-addressed blob store and register its immutable file metadata.
     *
     * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file
     * @return array<string, mixed>
     */
    public function storeGovernanceEvidenceFile(string $tenantId, string $actorId, string $actorName, array $file, string $title = ''): array
    {
        $drawerInfo = $this->ensureGovernanceEvidenceDrawer($tenantId, $actorId, $actorName);
        $drawer = $this->repo->findDrawer($tenantId, (string) $drawerInfo['id']);
        if ($drawer === null) {
            throw HttpException::conflict('Governance evidence drawer is unavailable.', 'governance_evidence_unavailable');
        }
        $spec = $this->validateUpload($file, false);
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        $sha = hash('sha256', $bytes);
        $this->storage->write($tenantId, $sha, $bytes);
        $record = new DrawerFileDTO(
            Ids::new('drf'), $tenantId, $drawer->id, null, $spec['filename'],
            $spec['contentType'], $spec['extension'], strlen($bytes), $sha, $actorId, $actorName, Dates::now()
        );
        $this->repo->saveFile($record);
        return [
            'id' => $record->id,
            'filename' => $record->filename,
            'mime' => $record->mime,
            'extension' => $record->extension,
            'sizeBytes' => $record->sizeBytes,
            'sha256' => $record->sha256,
            'title' => trim($title) !== '' ? trim($title) : $record->filename,
            'drawerId' => $drawer->id,
            'uploadedAt' => $record->createdAt,
        ];
    }

    /**
     * Write an immutable governance assessment snapshot into the restricted
     * GOV drawer. Each submission creates a new revision on the assessment's
     * evidence page (previous non-published revisions become superseded).
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function writeGovernanceEvidenceSnapshot(string $tenantId, array $spec, string $actorId, string $actorName): array
    {
        $drawerInfo = $this->ensureGovernanceEvidenceDrawer($tenantId, $actorId, $actorName);
        $drawer = $this->repo->findDrawer($tenantId, (string) $drawerInfo['id']);
        if ($drawer === null) {
            throw HttpException::conflict('Governance evidence drawer is unavailable.', 'governance_evidence_unavailable');
        }
        $now = Dates::now();
        $nodes = $this->repo->nodesForDrawer($tenantId, $drawer->id);
        $ensureFolder = function (string $title, ?string $parentId) use (&$nodes, $drawer, $tenantId, $now, $actorId): string {
            foreach ($nodes as $existing) {
                if ($existing->type === 'folder' && $existing->title === $title && $existing->parentId === $parentId) {
                    return $existing->id;
                }
            }
            $position = 1;
            foreach ($nodes as $existing) {
                if ($existing->parentId === $parentId) {
                    $position = max($position, $existing->position + 1);
                }
            }
            $folder = new DrawerNodeDTO(
                Ids::new('drn'), $tenantId, $drawer->id, $parentId, 'folder', $title, $position,
                true, null, null, $actorId, $now, $now, false
            );
            $this->repo->saveNode($folder);
            $nodes[] = $folder;
            return $folder->id;
        };
        $frameworkFolderId = $ensureFolder((string) ($spec['frameworkLabel'] ?? $spec['frameworkId'] ?? 'Governance'), null);
        $periodFolderId = $ensureFolder((string) ($spec['periodKey'] ?? gmdate('Y')), $frameworkFolderId);
        $nodeId = trim((string) ($spec['nodeId'] ?? ''));
        $node = $nodeId !== '' ? $this->repo->findNode($tenantId, $nodeId) : null;
        if ($node === null || $node->drawerId !== $drawer->id || $node->type !== 'page') {
            $title = trim((string) ($spec['nodeTitle'] ?? ($spec['reference'] ?? 'Assessment') . ' - ' . ($spec['title'] ?? 'Evidence snapshot')));
            if (mb_strlen($title) > 200) {
                $title = mb_substr($title, 0, 200);
            }
            $position = 1;
            foreach ($nodes as $existing) {
                if ($existing->parentId === $periodFolderId) {
                    $position = max($position, $existing->position + 1);
                }
            }
            $node = new DrawerNodeDTO(
                Ids::new('drn'), $tenantId, $drawer->id, $periodFolderId, 'page', $title, $position,
                true, null, null, $actorId, $now, $now, false
            );
            $this->repo->saveNode($node);
            $nodes[] = $node;
        }
        $markdown = $this->normalizeMarkdown((string) ($spec['markdown'] ?? ''));
        $existingRevisions = $this->repo->revisionsForNode($tenantId, $node->id);
        $next = 1;
        foreach ($existingRevisions as $rev) {
            $next = max($next, $rev->revisionNumber + 1);
            if ($rev->id === $node->currentRevisionId && !in_array($rev->status, ['published', 'superseded'], true)) {
                $rev->status = 'superseded';
                $rev->workflow[] = ['action' => 'superseded', 'byId' => $actorId, 'byName' => $actorName, 'at' => $now, 'note' => 'Newer governance evidence submission created.'];
                $this->repo->saveRevision($rev);
            }
        }
        $fileIds = [];
        if (preg_match_all('/drawer-file:\/\/([a-zA-Z0-9_]+)/', $markdown, $matches)) {
            $fileIds = array_values(array_unique($matches[1]));
        }
        $attachments = [];
        foreach ($fileIds as $fileId) {
            $file = $this->repo->findFile($tenantId, $fileId);
            if ($file !== null && $file->drawerId === $drawer->id) {
                $attachments[] = [
                    'id' => $file->id, 'filename' => $file->filename, 'mime' => $file->mime,
                    'sizeBytes' => $file->sizeBytes, 'sha256' => $file->sha256,
                ];
            }
        }
        usort($attachments, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        $message = trim((string) ($spec['message'] ?? 'Governance evidence snapshot'));
        if (mb_strlen($message) > 300) {
            $message = mb_substr($message, 0, 300);
        }
        $hash = DrawerManifestVerifier::revisionHash($node->title, $markdown, $attachments, []);
        $workflow = [[
            'action' => 'submitted',
            'byId' => $actorId,
            'byName' => $actorName,
            'at' => $now,
            'note' => (string) ($spec['reference'] ?? '') . ' evidence snapshot',
        ]];
        $revision = new DrawerRevisionDTO(
            Ids::new('drev'), $tenantId, $drawer->id, $node->id, $next, $node->currentRevisionId,
            $hash, $node->title, $markdown, $message, $attachments, $actorId, $actorName, $now, 'in_review', $workflow, []
        );
        $this->repo->saveRevision($revision);
        $node->currentRevisionId = $revision->id;
        $node->updatedAt = $now;
        $this->repo->saveNode($node);
        return [
            'drawerId' => $drawer->id,
            'drawerKey' => $drawer->key,
            'drawerLink' => '/drawer/drawers/' . rawurlencode($drawer->id),
            'folderId' => $periodFolderId,
            'nodeId' => $node->id,
            'nodeTitle' => $node->title,
            'revisionId' => $revision->id,
            'revisionNumber' => $revision->revisionNumber,
            'revisionHash' => $revision->hash,
            'attachments' => $attachments,
            'createdAt' => $now,
        ];
    }

    /**
     * Publish an approved governance evidence revision and register and verify
     * its immutable snapshot manifest.
     *
     * @return array<string, mixed>
     */
    public function finalizeGovernanceEvidenceSnapshot(string $tenantId, string $nodeId, string $revisionId, string $note, string $actorId, string $actorName): array
    {
        $node = $this->repo->findNode($tenantId, $nodeId);
        $revision = $this->repo->findRevision($tenantId, $revisionId);
        if ($node === null || $revision === null || $revision->nodeId !== $node->id) {
            throw HttpException::conflict('The governance evidence snapshot is missing.', 'governance_evidence_unavailable');
        }
        $drawer = $this->repo->findDrawer($tenantId, $node->drawerId);
        if ($drawer === null || $drawer->key !== 'GOV') {
            throw HttpException::conflict('The governance evidence drawer is missing.', 'governance_evidence_unavailable');
        }
        $now = Dates::now();
        if ($node->publishedRevisionId !== null && $node->publishedRevisionId !== $revision->id) {
            $old = $this->repo->findRevision($tenantId, $node->publishedRevisionId);
            if ($old !== null && $old->status === 'published') {
                $old->status = 'superseded';
                $old->workflow[] = ['action' => 'superseded', 'byId' => $actorId, 'byName' => $actorName, 'at' => $now, 'note' => 'Superseded by approved evidence.'];
                $this->repo->saveRevision($old);
            }
        }
        $revision->status = 'published';
        $revision->workflow[] = ['action' => 'approved', 'byId' => $actorId, 'byName' => $actorName, 'at' => $now, 'note' => $note, 'selfApproved' => false];
        $revision->workflow[] = ['action' => 'published', 'byId' => $actorId, 'byName' => $actorName, 'at' => $now, 'note' => $note];
        $this->repo->saveRevision($revision);
        $node->currentRevisionId = $revision->id;
        $node->publishedRevisionId = $revision->id;
        $node->updatedAt = $now;
        $this->repo->saveNode($node);
        $manifest = [
            'id' => Ids::new('dman'),
            'schema' => DrawerManifestVerifier::SCHEMA,
            'tenantId' => $tenantId,
            'drawerId' => $drawer->id,
            'nodeId' => $node->id,
            'nodeTitle' => $node->title,
            'revisionId' => $revision->id,
            'revisionStatus' => $revision->status,
            'revisionNumber' => $revision->revisionNumber,
            'revisionHash' => $revision->hash,
            'title' => $revision->title,
            'message' => $revision->message,
            'authorId' => $revision->authorId,
            'authorName' => $revision->authorName,
            'revisionCreatedAt' => $revision->createdAt,
            'attachments' => array_values($revision->attachments),
            'workflow' => array_values($revision->workflow),
            'connectorSnapshots' => array_values($revision->connectorSnapshots),
            'pdf' => null,
            'signatures' => [],
            'createdById' => $actorId,
            'createdByName' => $actorName,
            'createdAt' => $now,
            'revokedAt' => null,
            'revokedById' => null,
            'revokedByName' => null,
            'revokeReason' => null,
        ];
        $manifest['hash'] = DrawerManifestVerifier::hash($manifest);
        $manifest['signatures'] = $this->manifestAuditSignatures($tenantId, $manifest, $revision, $drawer);
        $this->saveManifestRow($manifest);
        $verification = $this->manifestVerification($tenantId, $manifest);
        if (($verification['active'] ?? false) !== true) {
            throw HttpException::conflict('The governance evidence manifest failed verification.', 'governance_evidence_unavailable');
        }
        return [
            'drawerId' => $drawer->id,
            'drawerKey' => $drawer->key,
            'drawerLink' => '/drawer/drawers/' . rawurlencode($drawer->id),
            'nodeId' => $node->id,
            'revisionId' => $revision->id,
            'manifestId' => $manifest['id'],
            'manifestHash' => $manifest['hash'],
            'manifestStatus' => $verification['status'] ?? 'active',
            'verified' => true,
            'signatures' => count($manifest['signatures']),
        ];
    }

    /** @return array<string, mixed>|null */
    public function governanceEvidenceManifest(string $tenantId, string $manifestId): ?array
    {
        $manifest = $this->findManifestRow($tenantId, $manifestId);
        if ($manifest === null) {
            return null;
        }
        $verification = $this->manifestVerification($tenantId, $manifest);
        $payload = $manifest;
        $payload['status'] = $verification['status'] ?? 'invalid';
        $payload['active'] = $verification['active'] ?? false;
        $payload['verification'] = $verification;
        return $payload;
    }

    /** @return array<string, mixed> */
    public function governanceEvidenceManifestBundle(string $tenantId, string $manifestId): array
    {
        $manifest = $this->findManifestRow($tenantId, $manifestId);
        if ($manifest === null) {
            throw HttpException::notFound('Governance evidence manifest not found.', 'governance_evidence_not_found');
        }
        $revision = $this->repo->findRevision($tenantId, (string) ($manifest['revisionId'] ?? ''));
        $verification = $this->manifestVerification($tenantId, $manifest);
        return [
            'schema' => 'tiny-tickets-governance-evidence-bundle-v1',
            'generatedAt' => Dates::now(),
            'manifest' => $manifest,
            'revision' => $revision !== null ? $this->manifestRevisionData($revision) : null,
            'verification' => $verification,
            'notes' => [
                'Verify the manifest content hash, referenced Drawer revision hash, attachment hashes and audit/crypto signatures.',
                'Corrections and revocations are new events/revisions; approved evidence snapshots are never edited in place.',
                'Use php bin/verify-drawer-manifest for offline verification of the manifest bundle.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function createManifest(AuthContextDTO $ctx, string $nodeId, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node, $nodes);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type !== 'page') {
            throw HttpException::validation(['node' => 'Snapshot manifests are available on Markdown pages.']);
        }
        if (!($nodePerms['publish'] || $nodePerms['manage'])) {
            throw HttpException::forbidden('Only drawer publishers or admins can create snapshot manifests.');
        }
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        $revisionId = trim((string) ($input['revisionId'] ?? ''));
        if ($revisionId === '') {
            $revisionId = (string) ($node->currentRevisionId ?? $node->publishedRevisionId ?? '');
        }
        $revision = $revisionId !== '' ? $this->repo->findRevision($ctx->tenant->id, $revisionId) : null;
        if ($revision === null || $revision->nodeId !== $node->id) {
            throw HttpException::notFound('Revision not found.', 'revision_not_found');
        }
        if (!in_array($revision->status, ['approved', 'published'], true)) {
            throw HttpException::conflict('Only approved or published revisions can be registered as a snapshot manifest.', 'drawer_manifest_not_eligible');
        }
        foreach ($this->manifestsForNode($ctx->tenant->id, $node->id) as $existing) {
            if (($existing['revisionId'] ?? null) === $revision->id) {
                throw HttpException::conflict('A snapshot manifest already exists for this revision.', 'drawer_manifest_exists');
            }
        }
        $pdf = $this->parseManifestPdf($input, $ctx->tenant->id, $node->title);
        $now = Dates::now();
        $manifest = [
            'id' => Ids::new('dman'),
            'schema' => DrawerManifestVerifier::SCHEMA,
            'tenantId' => $ctx->tenant->id,
            'drawerId' => $drawer->id,
            'nodeId' => $node->id,
            'nodeTitle' => $node->title,
            'revisionId' => $revision->id,
            'revisionStatus' => $revision->status,
            'revisionNumber' => $revision->revisionNumber,
            'revisionHash' => $revision->hash,
            'title' => $revision->title,
            'message' => $revision->message,
            'authorId' => $revision->authorId,
            'authorName' => $revision->authorName,
            'revisionCreatedAt' => $revision->createdAt,
            'attachments' => array_values($revision->attachments),
            'workflow' => array_values($revision->workflow),
            'connectorSnapshots' => array_values($revision->connectorSnapshots),
            'pdf' => $pdf['meta'],
            'signatures' => [],
            'createdById' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'revokedAt' => null,
            'revokedById' => null,
            'revokedByName' => null,
            'revokeReason' => null,
        ];
        $manifest['hash'] = DrawerManifestVerifier::hash($manifest);
        $manifest['signatures'] = $this->manifestAuditSignatures($ctx->tenant->id, $manifest, $revision, $drawer);
        if ($pdf['bytes'] !== null && $pdf['meta'] !== null) {
            $this->storage->write($ctx->tenant->id, (string) $pdf['meta']['sha256'], $pdf['bytes']);
        }
        $this->saveManifestRow($manifest);
        return $this->manifestPayload($ctx, $manifest);
    }

    /** @return array<string, mixed> */
    public function attachManifestPdf(AuthContextDTO $ctx, string $manifestId, array $input): array
    {
        [$manifest, $node, $drawer, $perms] = $this->manifestWriteContext($ctx, $manifestId);
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        if (!empty($manifest['revokedAt'])) {
            throw HttpException::conflict('A revoked manifest cannot be changed.', 'drawer_manifest_revoked');
        }
        if (is_array($manifest['pdf'] ?? null)) {
            throw HttpException::conflict('A PDF snapshot is already registered on this manifest.', 'drawer_manifest_pdf_exists');
        }
        foreach ((is_array($manifest['signatures'] ?? null) ? $manifest['signatures'] : []) as $signature) {
            if (($signature['type'] ?? '') === 'crypto') {
                throw HttpException::conflict('PDF snapshots must be attached before cryptographic signatures are added.', 'drawer_manifest_signed');
            }
        }
        $pdf = $this->parseManifestPdf($input, $ctx->tenant->id, (string) ($manifest['title'] ?? $node->title));
        if ($pdf['meta'] === null || $pdf['bytes'] === null) {
            throw HttpException::validation(['pdfBase64' => 'Choose a PDF snapshot to attach.']);
        }
        $revision = $this->repo->findRevision($ctx->tenant->id, (string) $manifest['revisionId']);
        if ($revision === null) {
            throw HttpException::notFound('Revision not found.', 'revision_not_found');
        }
        $manifest['pdf'] = $pdf['meta'];
        $manifest['hash'] = DrawerManifestVerifier::hash($manifest);
        $manifest['signatures'] = $this->manifestAuditSignatures($ctx->tenant->id, $manifest, $revision, $drawer);
        $this->storage->write($ctx->tenant->id, (string) $pdf['meta']['sha256'], $pdf['bytes']);
        $this->saveManifestRow($manifest);
        return $this->manifestPayload($ctx, $manifest);
    }

    /** @return array<string, mixed> */
    public function showManifest(AuthContextDTO $ctx, string $manifestId): array
    {
        [$manifest] = $this->manifestReadContext($ctx, $manifestId);
        return $this->manifestPayload($ctx, $manifest);
    }

    /** @return array<string, mixed> */
    public function addManifestSignature(AuthContextDTO $ctx, string $manifestId, array $input): array
    {
        [$manifest, $node, $drawer] = $this->manifestWriteContext($ctx, $manifestId);
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        if (!empty($manifest['revokedAt'])) {
            throw HttpException::conflict('A revoked manifest cannot be signed.', 'drawer_manifest_revoked');
        }
        $verification = $this->manifestVerification($ctx->tenant->id, $manifest);
        if (($verification['status'] ?? '') !== 'active') {
            throw HttpException::conflict('Only active manifests can be signed.', 'drawer_manifest_inactive');
        }
        $errors = [];
        $algorithm = strtoupper(trim((string) ($input['algorithm'] ?? 'ES256')));
        if ($algorithm !== 'ES256') {
            $errors['algorithm'] = 'Only detached ES256 (ECDSA P-256) signatures are supported.';
        }
        $signatureBase64 = trim((string) ($input['signatureBase64'] ?? ''));
        if ($signatureBase64 === '') {
            $errors['signatureBase64'] = 'Provide a base64 detached signature over the manifest hash.';
        } else {
            $decoded = base64_decode($signatureBase64, true);
            if ($decoded === false || $decoded === '' || (strlen($decoded) !== 64 && str_starts_with($decoded, "\x30") === false)) {
                $errors['signatureBase64'] = 'The detached signature must be base64 ECDSA P-256 (raw 64-byte or DER).';
            }
        }
        $publicKey = is_array($input['publicKeyJwk'] ?? null) ? $input['publicKeyJwk'] : null;
        $pem = DrawerManifestVerifier::publicKeyPemFromInput($input);
        if ($pem === null) {
            $errors['publicKeyJwk'] = 'Provide a valid EC P-256 public key JWK or PEM certificate/public key.';
        }
        $keyLabel = trim((string) ($input['keyLabel'] ?? 'Browser signing key'));
        if (mb_strlen($keyLabel) > 100) {
            $errors['keyLabel'] = 'Key label must be 100 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $probe = ['algorithm' => $algorithm, 'publicKeyPem' => $pem];
        if ($publicKey !== null) {
            $probe['publicKeyJwk'] = $publicKey;
        }
        if (!DrawerManifestVerifier::verifyCryptoSignature((string) $manifest['hash'], $signatureBase64, $probe)) {
            throw HttpException::validation(['signatureBase64' => 'The signature does not verify against the manifest hash.']);
        }
        $fingerprint = DrawerManifestVerifier::keyFingerprintFromInput(['publicKeyPem' => $pem]);
        $user = $this->users->findById($ctx->user->id) ?? $ctx->user;
        $roles = $this->drawerRoleLabelsForUser($user, $drawer);
        $signature = [
            'id' => Ids::new('dsig'),
            'type' => 'crypto',
            'algorithm' => $algorithm,
            'keyLabel' => $keyLabel !== '' ? $keyLabel : 'Signing key',
            'keyFingerprint' => $fingerprint,
            'publicKeyPem' => $pem,
            'publicKeyJwk' => $publicKey,
            'signatureBase64' => $signatureBase64,
            'signedHash' => (string) $manifest['hash'],
            'byId' => $ctx->user->id,
            'byName' => $ctx->user->name,
            'role' => $roles !== [] ? implode(', ', $roles) : 'Drawer publisher',
            'at' => Dates::now(),
            'revokedAt' => null,
            'revokedById' => null,
            'revokedByName' => null,
            'revokeReason' => null,
        ];
        $manifest['signatures'][] = $signature;
        $this->saveManifestRow($manifest);
        return $this->manifestPayload($ctx, $manifest);
    }

    /** @return array<string, mixed> */
    public function revokeManifestSignature(AuthContextDTO $ctx, string $manifestId, string $signatureId, array $input): array
    {
        [$manifest, $node, $drawer, $perms] = $this->manifestWriteContext($ctx, $manifestId);
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        $index = null;
        foreach ((is_array($manifest['signatures'] ?? null) ? $manifest['signatures'] : []) as $i => $signature) {
            if (($signature['id'] ?? null) === $signatureId) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            throw HttpException::notFound('Manifest signature not found.', 'drawer_manifest_signature_not_found');
        }
        $signature = $manifest['signatures'][$index];
        $isSigner = ($signature['byId'] ?? null) === $ctx->user->id;
        if (!$isSigner && !($perms['publish'] || $perms['manage'])) {
            throw HttpException::forbidden('Only the signer or a drawer publisher/admin can revoke a signature.');
        }
        if (!empty($signature['revokedAt'])) {
            return $this->manifestPayload($ctx, $manifest);
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw HttpException::validation(['reason' => 'Enter a revocation reason between 3 and 500 characters.']);
        }
        $manifest['signatures'][$index]['revokedAt'] = Dates::now();
        $manifest['signatures'][$index]['revokedById'] = $ctx->user->id;
        $manifest['signatures'][$index]['revokedByName'] = $ctx->user->name;
        $manifest['signatures'][$index]['revokeReason'] = $reason;
        $this->saveManifestRow($manifest);
        return $this->manifestPayload($ctx, $manifest);
    }

    /** @return array<string, mixed> */
    public function revokeManifest(AuthContextDTO $ctx, string $manifestId, array $input): array
    {
        [$manifest, $node, $drawer, $perms] = $this->manifestWriteContext($ctx, $manifestId);
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        if (!empty($manifest['revokedAt'])) {
            return $this->manifestPayload($ctx, $manifest);
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw HttpException::validation(['reason' => 'Enter a revocation reason between 3 and 500 characters.']);
        }
        $manifest['revokedAt'] = Dates::now();
        $manifest['revokedById'] = $ctx->user->id;
        $manifest['revokedByName'] = $ctx->user->name;
        $manifest['revokeReason'] = $reason;
        $this->saveManifestRow($manifest);
        return $this->manifestPayload($ctx, $manifest);
    }

    /** @return array<string, mixed> */
    public function verifyManifest(AuthContextDTO $ctx, string $manifestId): array
    {
        [$manifest] = $this->manifestReadContext($ctx, $manifestId);
        $payload = $this->manifestPayload($ctx, $manifest);
        return [
            'id' => $manifest['id'],
            'hash' => $manifest['hash'],
            'status' => $payload['status'],
            'verification' => $payload['verification'],
        ];
    }

    /** @return array<string, mixed> */
    public function manifestBundle(AuthContextDTO $ctx, string $manifestId): array
    {
        [$manifest] = $this->manifestReadContext($ctx, $manifestId);
        $revision = $this->repo->findRevision($ctx->tenant->id, (string) $manifest['revisionId']);
        $payload = $this->manifestPayload($ctx, $manifest);
        $bundle = [
            'schema' => 'tiny-tickets-drawer-manifest-bundle-v1',
            'exportedAt' => Dates::now(),
            'manifest' => $manifest,
            'revision' => $revision !== null ? $this->manifestRevisionData($revision) : null,
            'pdf' => is_array($manifest['pdf'] ?? null) ? array_merge($manifest['pdf'], [
                'downloadPath' => '/api/drawer/manifests/' . rawurlencode((string) $manifest['id']) . '/pdf',
            ]) : null,
            'verificationInstructions' => [
                'Recompute the manifest content hash over schema, revisionHash, revisionNumber, title, message, authorName, revisionCreatedAt, sorted attachment metadata, normalised workflow events, connectorSnapshots and PDF metadata.',
                'Compare the recomputed SHA-256 hash with manifest.hash and verify revision.hash against the referenced revision title, Markdown and attachment list.',
                'Verify every audit signature signedHash equals manifest.hash; audit signatures are identity audit records, not cryptographic signatures.',
                'Verify every non-revoked crypto ES256 signature over the lowercase hex manifest hash with the included public key (WebCrypto ECDSA P-256 / SHA-256).',
                'Download the registered PDF snapshot separately (or include it when verifying) and compare its SHA-256 and byte length with manifest.pdf.',
                'Run: php bin/verify-drawer-manifest <bundle.json> [--pdf=<snapshot.pdf>]',
            ],
            'verification' => $payload['verification'],
        ];
        return $bundle;
    }

    /** @return array{filename:string,mime:string,bytes:string,sha256:string,sizeBytes:int} */
    public function manifestPdf(AuthContextDTO $ctx, string $manifestId): array
    {
        [$manifest] = $this->manifestReadContext($ctx, $manifestId);
        if (!is_array($manifest['pdf'] ?? null)) {
            throw HttpException::notFound('No PDF snapshot is registered on this manifest.', 'drawer_manifest_pdf_missing');
        }
        $sha = (string) ($manifest['pdf']['sha256'] ?? '');
        $bytes = $sha !== '' ? $this->storage->read($ctx->tenant->id, $sha) : null;
        if ($bytes === null) {
            throw HttpException::notFound('The registered PDF snapshot is missing from storage.', 'drawer_manifest_pdf_missing');
        }
        if (!hash_equals($sha, hash('sha256', $bytes))) {
            throw HttpException::conflict('The registered PDF snapshot failed its integrity check.', 'drawer_manifest_pdf_integrity');
        }
        return [
            'filename' => (string) ($manifest['pdf']['filename'] ?? 'snapshot.pdf'),
            'mime' => 'application/pdf',
            'bytes' => $bytes,
            'sha256' => $sha,
            'sizeBytes' => strlen($bytes),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportManifestsForTenant(string $tenantId): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::MANIFEST_FILE, self::MANIFEST_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $drawerMap
     * @param array<string, string> $nodeMap
     * @param array<string, string> $revisionMap
     * @param array<string, string> $userMap
     * @param array<int, string> $warnings
     */
    public function importManifests(array $rows, string $tenantId, array $drawerMap, array $nodeMap, array $revisionMap, array $userMap, bool $dry = false, array &$warnings = []): int
    {
        if ($this->store === null) {
            return 0;
        }
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $mappedNode = $this->mapId($raw['nodeId'] ?? null, $nodeMap);
            $mappedDrawer = $this->mapId($raw['drawerId'] ?? null, $drawerMap);
            $mappedRevision = $this->mapId($raw['revisionId'] ?? null, $revisionMap);
            if ($mappedNode === null || $mappedDrawer === null || $mappedRevision === null) {
                continue;
            }
            $revision = $this->repo->findRevision($tenantId, $mappedRevision);
            if ($revision === null) {
                continue;
            }
            if (is_array($raw['pdf'] ?? null)) {
                $sha = (string) ($raw['pdf']['sha256'] ?? '');
                $bytes = $sha !== '' ? $this->storage->read($tenantId, $sha) : null;
                if ($bytes === null || !hash_equals($sha, hash('sha256', $bytes))) {
                    $warnings[] = sprintf('Skipped manifest %s because its PDF snapshot blob was missing or failed integrity validation.', (string) $raw['id']);
                    continue;
                }
            }
            $oldHash = (string) ($raw['hash'] ?? '');
            $raw['tenantId'] = $tenantId;
            $raw['drawerId'] = $mappedDrawer;
            $raw['nodeId'] = $mappedNode;
            $raw['revisionId'] = $mappedRevision;
            $raw['revisionHash'] = $revision->hash;
            $raw['revisionStatus'] = $revision->status;
            $raw['revisionNumber'] = $revision->revisionNumber;
            $raw['title'] = $revision->title;
            $raw['message'] = $revision->message;
            $raw['authorId'] = $this->mapId($revision->authorId, $userMap) ?? ($raw['authorId'] ?? null);
            $raw['authorName'] = $revision->authorName;
            $raw['revisionCreatedAt'] = $revision->createdAt;
            $raw['attachments'] = array_values($revision->attachments);
            $workflow = [];
            foreach ($revision->workflow as $event) {
                $event['byId'] = $this->mapId($event['byId'] ?? null, $userMap) ?? ($event['byId'] ?? null);
                $workflow[] = $event;
            }
            $raw['workflow'] = $workflow;
            $raw['createdById'] = $this->mapId($raw['createdById'] ?? null, $userMap) ?? ($raw['createdById'] ?? null);
            $raw['revokedById'] = $this->mapId($raw['revokedById'] ?? null, $userMap);
            $newHash = DrawerManifestVerifier::hash($raw);
            $raw['hash'] = $newHash;
            $signatures = [];
            foreach ((is_array($raw['signatures'] ?? null) ? $raw['signatures'] : []) as $signature) {
                if (!is_array($signature)) {
                    continue;
                }
                $type = (string) ($signature['type'] ?? '');
                if ($type === 'audit') {
                    $signature['id'] = Ids::new('dsig');
                    $signature['byId'] = $this->mapId($signature['byId'] ?? null, $userMap) ?? ($signature['byId'] ?? null);
                    $signature['signedHash'] = $newHash;
                    $signature['revokedById'] = $this->mapId($signature['revokedById'] ?? null, $userMap);
                    $signatures[] = $signature;
                } elseif ($type === 'crypto') {
                    $signature['id'] = Ids::new('dsig');
                    $signature['byId'] = $this->mapId($signature['byId'] ?? null, $userMap) ?? ($signature['byId'] ?? null);
                    $signature['signedHash'] = $newHash;
                    $signature['revokedById'] = $this->mapId($signature['revokedById'] ?? null, $userMap);
                    if ($oldHash === $newHash && DrawerManifestVerifier::verifyCryptoSignature($newHash, (string) ($signature['signatureBase64'] ?? ''), $signature)) {
                        $signatures[] = $signature;
                    } else {
                        $warnings[] = sprintf('Omitted a cryptographic signature on cloned manifest %s because the manifest content hash changed during import.', (string) $raw['id']);
                    }
                }
            }
            $raw['signatures'] = $signatures;
            $raw['id'] = Ids::new('dman');
            $count++;
            if (!$dry) {
                $this->saveManifestRow($raw);
            }
        }
        return $count;
    }

    private function manifestPdfInputBytes(array $input): ?string
    {
        if (is_string($input['pdfBytes'] ?? null)) {
            return $input['pdfBytes'];
        }
        if (is_string($input['pdfBase64'] ?? null)) {
            $encoded = trim($input['pdfBase64']);
            if ($encoded === '') {
                return null;
            }
            $decoded = base64_decode($encoded, true);
            if ($decoded === false) {
                throw HttpException::validation(['pdfBase64' => 'The PDF snapshot must be valid base64 data.']);
            }
            return $decoded;
        }
        return null;
    }

    /** @return array{meta:array<string,mixed>|null,bytes:string|null} */
    private function parseManifestPdf(array $input, string $tenantId, string $fallbackTitle): array
    {
        $bytes = $this->manifestPdfInputBytes($input);
        if ($bytes === null) {
            return ['meta' => null, 'bytes' => null];
        }
        if ($bytes === '') {
            throw HttpException::validation(['pdfBase64' => 'The PDF snapshot is empty.']);
        }
        $limits = $this->limits();
        if (strlen($bytes) > (int) $limits['effectiveMaxBytes']) {
            throw HttpException::validation(['pdfBase64' => sprintf('The PDF snapshot exceeds the %d byte upload limit.', (int) $limits['effectiveMaxBytes'])]);
        }
        if (!str_starts_with($bytes, '%PDF-')) {
            throw HttpException::validation(['pdfBase64' => 'The uploaded snapshot is not a PDF document.']);
        }
        $filename = trim((string) ($input['pdfFilename'] ?? $input['filename'] ?? ''));
        $filename = $filename !== '' ? basename(str_replace('\\', '/', $filename)) : '';
        $filename = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'snapshot.pdf';
        $filename = str_replace(['"', '/', '\\'], '_', trim($filename));
        if ($filename === '' || $filename === '.') {
            $filename = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $fallbackTitle), '-') . '.pdf';
        }
        if (!str_ends_with(strtolower($filename), '.pdf')) {
            $filename .= '.pdf';
        }
        if (strlen($filename) > 200) {
            $filename = substr($filename, 0, 196) . '.pdf';
        }
        return [
            'meta' => [
                'filename' => $filename,
                'mime' => 'application/pdf',
                'sizeBytes' => strlen($bytes),
                'sha256' => hash('sha256', $bytes),
            ],
            'bytes' => $bytes,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function manifestAuditSignatures(string $tenantId, array $manifest, DrawerRevisionDTO $revision, DrawerDTO $drawer): array
    {
        $rows = [];
        foreach ($revision->workflow as $event) {
            $action = (string) ($event['action'] ?? '');
            if (!in_array($action, ['approved', 'published'], true)) {
                continue;
            }
            $userId = (string) ($event['byId'] ?? '');
            $user = $userId !== '' ? $this->users->findById($userId) : null;
            $roles = $user !== null ? $this->drawerRoleLabelsForUser($user, $drawer) : [];
            if ($roles === [] && $user !== null) {
                foreach ($user->roles as $role) {
                    if (str_contains($role, 'doc_drawer')) {
                        $roles[] = ucfirst(str_replace('drawer_', '', substr($role, strrpos($role, ':') + 1)));
                    }
                }
            }
            $rows[] = [
                'id' => Ids::new('dsig'),
                'type' => 'audit',
                'action' => $action,
                'byId' => $userId !== '' ? $userId : null,
                'byName' => (string) ($event['byName'] ?? ''),
                'role' => $roles !== [] ? implode(', ', array_values(array_unique($roles))) : 'Drawer participant',
                'at' => (string) ($event['at'] ?? ''),
                'note' => (string) ($event['note'] ?? ''),
                'selfApproved' => (bool) ($event['selfApproved'] ?? false),
                'signedHash' => (string) $manifest['hash'],
                'revokedAt' => null,
                'revokedById' => null,
                'revokedByName' => null,
                'revokeReason' => null,
            ];
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    private function manifestPayload(AuthContextDTO $ctx, array $manifest): array
    {
        $verification = $this->manifestVerification($ctx->tenant->id, $manifest);
        $payload = $manifest;
        $payload['status'] = $verification['status'];
        $payload['active'] = $verification['active'];
        $payload['verification'] = $verification;
        return $payload;
    }

    /** @return array<string, mixed> */
    private function manifestVerification(string $tenantId, array $manifest): array
    {
        $revision = $this->repo->findRevision($tenantId, (string) ($manifest['revisionId'] ?? ''));
        $pdfBytes = null;
        if (is_array($manifest['pdf'] ?? null)) {
            $sha = (string) ($manifest['pdf']['sha256'] ?? '');
            if ($sha !== '') {
                $pdfBytes = $this->storage->read($tenantId, $sha);
            }
        }
        $revisionData = $revision !== null ? $this->manifestRevisionData($revision) : null;
        return DrawerManifestVerifier::verifyRecord($manifest, $revisionData, $pdfBytes, true);
    }

    /** @return array<string, mixed> */
    private function manifestRevisionData(DrawerRevisionDTO $revision): array
    {
        return [
            'id' => $revision->id,
            'tenantId' => $revision->tenantId,
            'drawerId' => $revision->drawerId,
            'nodeId' => $revision->nodeId,
            'revisionNumber' => $revision->revisionNumber,
            'parentRevisionId' => $revision->parentRevisionId,
            'hash' => $revision->hash,
            'title' => $revision->title,
            'markdown' => $revision->markdown,
            'message' => $revision->message,
            'attachments' => array_values($revision->attachments),
            'authorId' => $revision->authorId,
            'authorName' => $revision->authorName,
            'createdAt' => $revision->createdAt,
            'status' => $revision->status,
            'workflow' => array_values($revision->workflow),
            'connectorSnapshots' => array_values($revision->connectorSnapshots),
        ];
    }

    private function manifestVisibleTo(AuthContextDTO $ctx, array $manifest, bool $canSeeDrafts): bool
    {
        $revision = $this->repo->findRevision($ctx->tenant->id, (string) ($manifest['revisionId'] ?? ''));
        if ($revision === null) {
            return false;
        }
        return $canSeeDrafts || in_array($revision->status, ['published', 'superseded'], true);
    }

    /** @return array{0:array<string,mixed>,1:DrawerDTO} */
    private function manifestReadContext(AuthContextDTO $ctx, string $manifestId): array
    {
        $manifest = $this->findManifestRow($ctx->tenant->id, $manifestId);
        if ($manifest === null) {
            throw HttpException::notFound('Snapshot manifest not found.', 'drawer_manifest_not_found');
        }
        $node = $this->findNodeOrFail($ctx, (string) $manifest['nodeId']);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $perms = $this->requireNodeVisible($ctx, $drawer, $node);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if (!$this->manifestVisibleTo($ctx, $manifest, $this->nodeDraftAccess($perms))) {
            throw HttpException::notFound('Snapshot manifest not found.', 'drawer_manifest_not_found');
        }
        return [$manifest, $drawer, $node, $perms];
    }

    /** @return array{0:array<string,mixed>,1:DrawerNodeDTO,2:DrawerDTO,3:array<string,bool>} */
    private function manifestWriteContext(AuthContextDTO $ctx, string $manifestId): array
    {
        $manifest = $this->findManifestRow($ctx->tenant->id, $manifestId);
        if ($manifest === null) {
            throw HttpException::notFound('Snapshot manifest not found.', 'drawer_manifest_not_found');
        }
        $node = $this->findNodeOrFail($ctx, (string) $manifest['nodeId']);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $perms = $this->requireNodeVisible($ctx, $drawer, $node, $nodes);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if (!$this->access->canNodeOperation($ctx, $drawer, $nodes, $node, 'manifest_create')) {
            throw HttpException::forbidden('Only drawer publishers or admins can manage snapshot manifests.');
        }
        return [$manifest, $node, $drawer, $perms];
    }

    /** @return array<int, array<string, mixed>> */
    private function manifestsForNode(string $tenantId, string $nodeId): array
    {
        if ($this->store === null) {
            return [];
        }
        $out = [];
        foreach ($this->exportManifestsForTenant($tenantId) as $row) {
            if (($row['nodeId'] ?? null) === $nodeId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function findManifestRow(string $tenantId, string $id): ?array
    {
        if ($this->store === null) {
            return null;
        }
        $doc = $this->store->readTenant($tenantId, self::MANIFEST_FILE, self::MANIFEST_DOC);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        return null;
    }

    private function saveManifestRow(array $manifest): void
    {
        if ($this->store === null) {
            throw HttpException::conflict('Snapshot manifest storage is unavailable.', 'drawer_manifest_storage_unavailable');
        }
        $id = (string) ($manifest['id'] ?? '');
        $tenantId = (string) ($manifest['tenantId'] ?? '');
        $this->store->mutateTenant($tenantId, self::MANIFEST_FILE, static function (array &$doc) use ($id, $tenantId, $manifest): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $existing) {
                if (is_array($existing) && ($existing['tenantId'] ?? null) === $tenantId && ($existing['id'] ?? null) === $id) {
                    $items[$index] = $manifest;
                    $doc['items'] = array_values($items);
                    return;
                }
            }
            $items[] = $manifest;
            $doc['items'] = array_values($items);
        }, self::MANIFEST_DOC);
    }

    /** @return array<int, array<string, mixed>> */
    private function commentsForNode(string $tenantId, string $nodeId): array
    {
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::COMMENT_FILE, self::COMMENT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['nodeId'] ?? null) === $nodeId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function findComment(string $tenantId, string $id): ?array
    {
        if ($this->store === null) {
            return null;
        }
        $doc = $this->store->readTenant($tenantId, self::COMMENT_FILE, self::COMMENT_DOC);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        return null;
    }

    private function saveComment(array $comment): void
    {
        if ($this->store === null) {
            return;
        }
        $this->store->mutateTenant((string) $comment['tenantId'], self::COMMENT_FILE, static function (array &$doc) use ($comment): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && ($existing['tenantId'] ?? null) === ($comment['tenantId'] ?? null) && ($existing['id'] ?? null) === ($comment['id'] ?? null)) {
                    $doc['items'][$index] = $comment;
                    return;
                }
            }
            $doc['items'][] = $comment;
        }, self::COMMENT_DOC);
    }

    private function replaceComment(string $tenantId, array $comment): void
    {
        $this->saveComment($comment);
    }

    private function displayRevisionFor(AuthContextDTO $ctx, DrawerDTO $drawer, DrawerNodeDTO $node): ?DrawerRevisionDTO
    {
        $revisions = $this->repo->revisionsForNode($ctx->tenant->id, $node->id);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $canSeeDrafts = $this->nodeDraftAccess($this->access->nodePermissions($ctx, $drawer, $nodes, $node));
        if ($canSeeDrafts) {
            foreach ($revisions as $revision) {
                if ($revision->id === $node->currentRevisionId) {
                    return $revision;
                }
            }
            return $revisions[0] ?? null;
        }
        foreach ($revisions as $revision) {
            if ($revision->id === $node->publishedRevisionId) {
                return $revision;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $comment @param array<string, string> $users @return array<string, mixed> */
    private function decorateComment(array $comment, ?DrawerRevisionDTO $displayRevision, array $users): array
    {
        $comment['authorName'] = (string) ($comment['authorName'] ?? ($users[(string) ($comment['authorId'] ?? '')] ?? 'Unknown'));
        $comment['resolvedByName'] = isset($comment['resolvedByName']) && $comment['resolvedByName'] !== null && $comment['resolvedByName'] !== ''
            ? (string) $comment['resolvedByName']
            : (isset($comment['resolvedBy']) && is_string($comment['resolvedBy']) ? ($users[$comment['resolvedBy']] ?? null) : null);
        $anchor = is_array($comment['anchor'] ?? null) ? $comment['anchor'] : null;
        $orphaned = false;
        if ($anchor !== null) {
            $quote = (string) ($anchor['quote'] ?? '');
            if ($quote === '' || $displayRevision === null) {
                $orphaned = true;
            } else {
                $orphaned = !str_contains($displayRevision->markdown, $quote);
            }
        }
        $comment['anchor'] = $anchor;
        $comment['orphaned'] = $orphaned;
        $comment['isInline'] = $anchor !== null;
        $comment['isResolved'] = (bool) ($comment['resolved'] ?? false);
        return $comment;
    }

    /** @return array<string, string> */
    private function userNames(string $tenantId): array
    {
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $out[$user->id] = $user->name;
        }
        return $out;
    }

    /** @param array<string, mixed> $raw @param array<string, string> $map */
    private function mapId(mixed $id, array $map): ?string
    {
        return is_string($id) && isset($map[$id]) ? $map[$id] : null;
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
        if ($this->drawerArchive !== null && ($this->access->canManageDrawers($ctx) || $ctx->can('core:governance.manage') || $ctx->can('core:governance.view'))) {
            $activeIds = array_column($rows, 'id');
            foreach ($this->drawerArchive->listArchived($ctx->tenant->id) as $package) {
                $drawerId = (string) ($package['drawerId'] ?? $package['id'] ?? '');
                if ($drawerId === '' || in_array($drawerId, $activeIds, true)) {
                    continue;
                }
                $rows[] = [
                    'id' => $drawerId,
                    'key' => (string) ($package['key'] ?? ''),
                    'name' => (string) ($package['name'] ?? ''),
                    'description' => (string) ($package['description'] ?? ''),
                    'visibility' => 'tenant',
                    'archived' => true,
                    'storageStage' => 'stage1',
                    'archiveEntryId' => (string) ($package['archiveEntryId'] ?? ''),
                    'archiveYear' => (string) ($package['archiveYear'] ?? ''),
                    'archivedAt' => (string) ($package['archivedAt'] ?? ''),
                    'createdBy' => '',
                    'isOwner' => false,
                    'isMember' => false,
                    'createdAt' => '',
                    'updatedAt' => '',
                    'tree' => [],
                    'nodes' => [],
                    'recentPages' => [],
                    'counts' => is_array($package['counts'] ?? null) ? $package['counts'] : [],
                    'permissions' => [
                        'canEdit' => false,
                        'canManage' => $this->access->canManageDrawers($ctx) || $ctx->can('core:governance.manage'),
                        'canViewRestricted' => false,
                        'canReview' => false,
                        'canPublish' => false,
                    ],
                    'accessMap' => [
                        'view' => true,
                        'edit' => false,
                        'review' => false,
                        'publish' => false,
                        'manage' => $this->access->canManageDrawers($ctx) || $ctx->can('core:governance.manage'),
                        'restore' => $this->access->canManageDrawers($ctx) || $ctx->can('core:governance.manage'),
                        'download' => true,
                    ],
                    'access' => [],
                    'accessEvents' => [],
                    'effectiveAccess' => [],
                    'warnings' => [],
                    'adminCoverage' => null,
                    'limits' => $this->limits(),
                ];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['key'], $b['key']));
        return [
            'drawers' => $rows,
            'total' => count($rows),
            'permissions' => [
                'canManage' => $this->access->canManageDrawers($ctx),
                'canEditAny' => $this->access->canEditAnyDrawer($ctx),
            ],
            'accessMap' => [
                'manage_drawers' => $this->access->canManageDrawers($ctx),
                'edit_any' => $this->access->canEditAnyDrawer($ctx),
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
        $teamId = $this->teamId($ctx, $input['teamId'] ?? null, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $drawer = new DrawerDTO(Ids::new('drw'), $ctx->tenant->id, $key, $name, $description, $visibility, $ctx->user->id, $now, $now, false, [
            ['principalType' => 'user', 'principalId' => $ctx->user->id, 'role' => DrawerPolicies::ROLE_ADMIN],
        ], [], $teamId);
        $this->appendAccessEvent($drawer, $ctx, 'drawer_access_updated', 'Drawer created with owner admin access.', ['scope' => 'drawer', 'entryCount' => 1, 'teamId' => $teamId]);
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
        $previousTeamId = $drawer->teamId;
        if (array_key_exists('teamId', $input)) {
            $drawer->teamId = $this->teamId($ctx, $input['teamId'], $drawer, $errors);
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
        if ($previousTeamId !== $drawer->teamId) {
            $this->appendAccessEvent($drawer, $ctx, 'drawer_team_updated', $drawer->teamId === null ? 'Drawer team ownership cleared.' : 'Drawer team ownership updated.', ['teamId' => $drawer->teamId]);
        }
        $this->repo->saveDrawer($drawer);
        return $this->detail($ctx, $drawer);
    }

    /** @param array<string, string> $errors */
    private function teamId(AuthContextDTO $ctx, mixed $raw, ?DrawerDTO $existing, array &$errors): ?string
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return null;
        }
        if (!is_string($raw) && !is_int($raw)) {
            $errors['teamId'] = 'Select a valid team.';
            return $existing?->teamId;
        }
        $teamId = trim((string) $raw);
        $group = $this->groups?->find($ctx->tenant->id, $teamId);
        if ($group === null || (!$group->active && $existing?->teamId !== $teamId)) {
            $errors['teamId'] = 'Select an active team from this tenant.';
            return $existing?->teamId;
        }
        return $teamId;
    }

    /** @return array<string, mixed> */
    public function archiveDrawer(AuthContextDTO $ctx, string $id): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $id);
        $this->access->requireManage($ctx, $drawer);
        if (!$drawer->archived) {
            $drawer->archived = true;
            $drawer->updatedAt = Dates::now();
            $this->appendAccessEvent($drawer, $ctx, 'drawer_archived', sprintf('Drawer "%s" archived (read-only).', $drawer->name), ['archived' => true]);
            $this->repo->saveDrawer($drawer);
        }
        return $this->detail($ctx, $drawer);
    }

    /** @return array<string, mixed> */
    public function restoreDrawer(AuthContextDTO $ctx, string $id): array
    {
        $drawer = $this->repo->findDrawer($ctx->tenant->id, $id);
        if ($drawer !== null) {
            $this->access->requireManage($ctx, $drawer);
            if ($drawer->archived) {
                $drawer->archived = false;
                $drawer->updatedAt = Dates::now();
                $this->appendAccessEvent($drawer, $ctx, 'drawer_restored', sprintf('Drawer "%s" restored from archive.', $drawer->name), ['archived' => false]);
                $this->repo->saveDrawer($drawer);
            }
            return $this->detail($ctx, $drawer);
        }
        if (!$this->access->canManageDrawers($ctx) && !$ctx->can('core:governance.manage')) {
            throw HttpException::forbidden('You do not have permission to restore archived drawers.');
        }
        if ($this->drawerArchive === null) {
            throw HttpException::notFound('Drawer not found.', 'drawer_not_found');
        }
        $this->drawerArchive->restore($ctx->tenant->id, $id, false);
        $restored = $this->repo->findDrawer($ctx->tenant->id, $id);
        if ($restored === null) {
            throw HttpException::notFound('Drawer not found after archive restore.', 'drawer_not_found');
        }
        $restored->updatedAt = Dates::now();
        $this->appendAccessEvent($restored, $ctx, 'drawer_restored_from_archive', sprintf('Drawer "%s" restored from near-line archive.', $restored->name), ['archived' => $restored->archived, 'storageStage' => 'active']);
        $this->repo->saveDrawer($restored);
        return $this->detail($ctx, $restored);
    }

    /** @return array<string, mixed> */
    public function setNodeArchived(AuthContextDTO $ctx, string $id, bool $archived): array
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $this->requireNodePermission($ctx, $drawer, $node, 'edit', 'You do not have permission to archive this document.', $nodes);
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
        foreach ($nodes as $candidate) {
            if (isset($ids[$candidate->id])) {
                $this->requireNodePermission($ctx, $drawer, $candidate, 'edit', 'You do not have permission to archive this document or its descendants.', $nodes);
            }
        }
        $now = Dates::now();
        foreach ($nodes as $candidate) {
            if (isset($ids[$candidate->id]) && $candidate->archived !== $archived) {
                $candidate->archived = $archived;
                $candidate->updatedAt = $now;
                $this->repo->saveNode($candidate);
            }
        }
        $this->appendAccessEvent($drawer, $ctx, $archived ? 'node_archived' : 'node_restored', sprintf('Node "%s" %s.', $node->title, $archived ? 'archived' : 'restored from archive'), [
            'scope' => 'node', 'nodeId' => $node->id, 'nodeTitle' => $node->title, 'archived' => $archived, 'affected' => count($ids),
        ]);
        $drawer->updatedAt = $now;
        $this->repo->saveDrawer($drawer);
        return ['node' => ['id' => $node->id, 'type' => $node->type, 'title' => $node->title, 'archived' => $archived], 'affected' => count($ids), 'drawerId' => $drawer->id];
    }

    /** @return array<string, mixed> */
    public function updateAccess(AuthContextDTO $ctx, string $id, array $input): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $id);
        $this->access->requireManage($ctx, $drawer);
        $raw = $input['access'] ?? null;
        if (!is_array($raw)) {
            throw HttpException::validation(['access' => 'Access entries must be a list.']);
        }
        $allowedRoles = array_keys($this->access->rolePermissions());
        $users = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $users[$user->id] = $user->name;
        }
        $groups = [];
        if ($this->groups !== null) {
            foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
                $groups[$group->id] = $group->name;
            }
        }
        $clean = [];
        $seen = [];
        foreach ($raw as $index => $entry) {
            if (!is_array($entry)) {
                throw HttpException::validation(['access' => sprintf('Access row %d is invalid.', $index + 1)]);
            }
            $type = (string) ($entry['principalType'] ?? '');
            $principalId = trim((string) ($entry['principalId'] ?? ''));
            $role = (string) ($entry['role'] ?? '');
            if (!in_array($type, ['user', 'group', 'directory_group'], true)) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select user, group or directory group.', $index + 1)]);
            }
            if (!in_array($role, $allowedRoles, true)) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select a valid drawer role.', $index + 1)]);
            }
            if ($principalId === '' || ($type === 'directory_group' && mb_strlen($principalId) > 500)) {
                throw HttpException::validation(['access' => sprintf('Access row %d: choose or enter a principal.', $index + 1)]);
            }
            if ($type === 'user' && !isset($users[$principalId])) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select a user from this tenant.', $index + 1)]);
            }
            if ($type === 'group' && !isset($groups[$principalId])) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select a support group from this tenant.', $index + 1)]);
            }
            $key = $type . '|' . mb_strtolower($principalId) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            if (count($clean) > 200) {
                throw HttpException::validation(['access' => 'A maximum of 200 drawer access entries is supported.']);
            }
        }
        $drawer->access = $clean;
        $drawer->updatedAt = Dates::now();
        $this->appendAccessEvent($drawer, $ctx, 'drawer_access_updated', sprintf('Drawer access updated with %d entr%s.', count($clean), count($clean) === 1 ? 'y' : 'ies'), [
            'scope' => 'drawer', 'entryCount' => count($clean),
        ]);
        $this->repo->saveDrawer($drawer);
        return $this->detail($ctx, $drawer);
    }

    /** @return array<int, array<string, mixed>> */
    private function resolvedAccess(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        return $this->resolvedEntries($ctx, $drawer->access);
    }

    /**
     * @param array<int, array<string, mixed>> $entries
     * @return array<int, array<string, mixed>>
     */
    private function resolvedEntries(AuthContextDTO $ctx, array $entries): array
    {
        $roles = $this->access->rolePermissions();
        $out = [];
        foreach ($entries as $entry) {
            $type = (string) ($entry['principalType'] ?? '');
            $id = (string) ($entry['principalId'] ?? '');
            $role = (string) ($entry['role'] ?? '');
            $out[] = [
                'principalType' => $type,
                'principalId' => $id,
                'role' => $role,
                'permissions' => $roles[$role] ?? [],
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function nodeAccessView(AuthContextDTO $ctx, string $nodeId): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireManage($ctx, $drawer);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        return $this->nodeAccessPayload($ctx, $drawer, $node, $nodes);
    }

    /** @return array<string, mixed> */
    public function updateNodeAccess(AuthContextDTO $ctx, string $nodeId, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireManage($ctx, $drawer);
        if ($drawer->archived || $node->archived) {
            throw HttpException::conflict('Archived drawers and nodes are read-only.', 'drawer_archived');
        }
        if (!in_array($node->type, ['folder', 'page'], true)) {
            throw HttpException::validation(['node' => 'Node access overrides apply to folders and pages only.']);
        }
        if (!array_key_exists('access', $input) && !array_key_exists('inheritAccess', $input)) {
            throw HttpException::validation(['access' => 'Provide access entries or inheritAccess.']);
        }
        $raw = $input['access'] ?? $node->access;
        if (!is_array($raw)) {
            throw HttpException::validation(['access' => 'Node access entries must be a list.']);
        }
        $allowedRoles = array_keys($this->access->rolePermissions());
        $users = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $users[$user->id] = $user;
        }
        $groups = [];
        if ($this->groups !== null) {
            foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
                $groups[$group->id] = $group;
            }
        }
        $roleMap = $this->rolePermissionsByRole();
        $clean = [];
        $seen = [];
        foreach ($raw as $index => $entry) {
            if (!is_array($entry)) {
                throw HttpException::validation(['access' => sprintf('Access row %d is invalid.', $index + 1)]);
            }
            $type = (string) ($entry['principalType'] ?? '');
            $principalId = trim((string) ($entry['principalId'] ?? ''));
            $role = (string) ($entry['role'] ?? '');
            if (!in_array($type, ['user', 'group', 'directory_group'], true)) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select user, group or directory group.', $index + 1)]);
            }
            if (!in_array($role, $allowedRoles, true)) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select a valid drawer role.', $index + 1)]);
            }
            if ($principalId === '' || ($type === 'directory_group' && mb_strlen($principalId) > 500)) {
                throw HttpException::validation(['access' => sprintf('Access row %d: choose or enter a principal.', $index + 1)]);
            }
            $user = null;
            if ($type === 'user') {
                $user = $users[$principalId] ?? null;
                if ($user === null) {
                    throw HttpException::validation(['access' => sprintf('Access row %d: select a user from this tenant.', $index + 1)]);
                }
            }
            if ($type === 'group' && !isset($groups[$principalId])) {
                throw HttpException::validation(['access' => sprintf('Access row %d: select a support group from this tenant.', $index + 1)]);
            }
            $ceiling = $this->access->permissionsForPrincipal($drawer, $type, $principalId, $user, $roleMap);
            foreach ($this->access->roleShortPermissions($role) as $permissionKey) {
                if (empty($ceiling[$permissionKey])) {
                    throw HttpException::validation(['access' => sprintf('Access row %d: node overrides are restrict-only and cannot grant %s beyond the drawer role for this principal.', $index + 1, $role)]);
                }
            }
            $key = $type . '|' . mb_strtolower($principalId) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            if (count($clean) > 200) {
                throw HttpException::validation(['access' => 'A maximum of 200 node access entries is supported.']);
            }
        }
        $previousInherit = $node->inheritAccess;
        $inheritAccess = array_key_exists('inheritAccess', $input) ? Input::bool($input['inheritAccess'], $node->inheritAccess) : $node->inheritAccess;
        $entriesChanged = $clean !== $node->access;
        $inheritChanged = $inheritAccess !== $previousInherit;
        $now = Dates::now();
        $node->access = $clean;
        $node->inheritAccess = $inheritAccess;
        $node->updatedAt = $now;
        $this->repo->saveNode($node);
        if ($inheritChanged) {
            $this->appendAccessEvent($drawer, $ctx, 'node_inheritance_changed', sprintf('Node "%s" access inheritance %s.', $node->title, $inheritAccess ? 'restored to parent/drawer' : 'broken from parent'), [
                'scope' => 'node', 'nodeId' => $node->id, 'nodeTitle' => $node->title, 'inheritAccess' => $inheritAccess,
            ]);
        }
        if ($entriesChanged || !$inheritChanged) {
            $this->appendAccessEvent($drawer, $ctx, 'node_access_updated', sprintf('Node "%s" restrict-only allowlist updated with %d entr%s.', $node->title, count($clean), count($clean) === 1 ? 'y' : 'ies'), [
                'scope' => 'node', 'nodeId' => $node->id, 'nodeTitle' => $node->title, 'entryCount' => count($clean), 'inheritAccess' => $inheritAccess,
            ]);
        }
        $drawer->updatedAt = $now;
        $this->repo->saveDrawer($drawer);
        return $this->nodeAccessPayload($ctx, $drawer, $node, $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id));
    }

    /** @return array<string, mixed> */
    private function nodeAccessPayload(AuthContextDTO $ctx, DrawerDTO $drawer, DrawerNodeDTO $node, array $nodes): array
    {
        $preview = $this->drawerAccessPreview($ctx, $drawer, $nodes, $node);
        $events = array_values(array_filter($drawer->accessEvents, static fn (array $event): bool => ($event['scope'] ?? '') === 'node' && ($event['nodeId'] ?? null) === $node->id));
        return [
            'node' => [
                'id' => $node->id, 'drawerId' => $node->drawerId, 'parentId' => $node->parentId,
                'type' => $node->type, 'title' => $node->title, 'restricted' => $node->restricted,
                'inheritAccess' => $node->inheritAccess, 'accessCount' => count($node->access),
            ],
            'drawer' => [
                'id' => $drawer->id, 'key' => $drawer->key, 'name' => $drawer->name,
                'visibility' => $drawer->visibility, 'archived' => $drawer->archived,
            ],
            'inheritAccess' => $node->inheritAccess,
            'access' => $this->resolvedEntries($ctx, $node->access),
            'effectiveAccess' => $preview['users'],
            'warnings' => $preview['warnings'],
            'adminCoverage' => $preview['adminCoverage'],
            'events' => array_slice(array_reverse($events), 0, 100),
            'permissions' => ['canManage' => $this->access->canManage($ctx, $drawer->id)],
        ];
    }

    /** @return array<string, string[]> */
    private function rolePermissionsByRole(): array
    {
        $map = [];
        foreach ($this->config->roleIds() as $roleId) {
            $map[$roleId] = $this->config->permissionsForRole($roleId);
        }
        return $map;
    }

    /**
     * Effective access preview for every active tenant user at drawer or node
     * scope, plus restricted-drawer admin coverage warnings.
     *
     * @param DrawerNodeDTO[] $nodes
     * @return array{users:array<int,array<string,mixed>>,warnings:string[],adminCoverage:array<string,mixed>}
     */
    private function drawerAccessPreview(AuthContextDTO $ctx, DrawerDTO $drawer, array $nodes, ?DrawerNodeDTO $node = null): array
    {
        $roleMap = $this->rolePermissionsByRole();
        $users = $this->users->forTenant($ctx->tenant->id);
        usort($users, static fn ($a, $b): int => strnatcasecmp($a->name, $b->name));
        $rows = [];
        $directAdmins = 0;
        foreach ($users as $user) {
            if (!$user->active || $user->accountType === 'service') {
                continue;
            }
            $drawerPerms = $this->access->permissionsForUser($user, $drawer, $roleMap);
            $effective = $node !== null
                ? $this->access->nodePermissionsForUser($user, $drawer, $nodes, $node, $roleMap)
                : $drawerPerms;
            $tenantAdmin = in_array(\TinyTickets\Support\Roles::TENANT_ADMIN, $user->roles, true)
                || in_array(\TinyTickets\Support\Roles::MASTER, $user->roles, true);
            $directManage = $this->hasDirectDrawerManage($user, $drawer);
            if ($directManage) {
                $directAdmins++;
            }
            $roles = $this->drawerRoleLabelsForUser($user, $drawer);
            $rows[] = [
                'userId' => $user->id,
                'userName' => $user->name,
                'email' => $user->email,
                'active' => $user->active,
                'tenantAdminOverride' => $tenantAdmin,
                'directDrawerAdmin' => $directManage,
                'roles' => $roles,
                'permissions' => $effective,
                'drawerPermissions' => $drawerPerms,
                'blockedByNode' => $node !== null && $drawerPerms['view'] && !$effective['view'],
                'directoryGroupsCount' => count($user->directoryGroups),
                'directoryGroupsSyncedAt' => $user->directoryGroupsSyncedAt,
                'directoryGroupsSyncError' => $user->directoryGroupsSyncError,
            ];
        }
        $warnings = [];
        if ($drawer->visibility === 'restricted') {
            $warnings[] = $directAdmins === 0
                ? 'This restricted drawer has no active drawer admin. Tenant administrators retain break-glass access.'
                : ($directAdmins === 1 ? 'Only one active drawer admin is mapped. Add a backup drawer admin; tenant administrators retain break-glass access.' : '');
        }
        $warnings = array_values(array_filter($warnings));
        return [
            'users' => $rows,
            'warnings' => $warnings,
            'adminCoverage' => [
                'activeDrawerAdmins' => $directAdmins,
                'tenantAdminBreakGlass' => true,
                'ownerId' => $drawer->createdBy,
            ],
        ];
    }

    private function hasDirectDrawerManage(\TinyTickets\Dto\UserDTO $user, DrawerDTO $drawer): bool
    {
        $roleMap = $this->rolePermissionsByRole();
        foreach ($user->assignments as $assignment) {
            $matchesDrawer = $assignment->scopeType === \TinyTickets\Dto\RoleAssignmentDTO::SCOPE_DRAWER && $assignment->scopeId === $drawer->id;
            $matchesTeam = $drawer->teamId !== null && $drawer->teamId !== '' && $assignment->scopeType === \TinyTickets\Dto\RoleAssignmentDTO::SCOPE_TEAM && $assignment->scopeId === $drawer->teamId;
            if (!$matchesDrawer && !$matchesTeam) {
                continue;
            }
            $perms = $roleMap[$assignment->role] ?? [];
            if (in_array('*', $perms, true) || in_array(DrawerPolicies::CORE_OPERATION_PERMISSIONS['manage'], $perms, true)) {
                return true;
            }
        }
        foreach ($drawer->access as $entry) {
            if ((string) ($entry['role'] ?? '') === DrawerPolicies::ROLE_ADMIN && $this->principalMatchesUser($user, (string) ($entry['principalType'] ?? ''), (string) ($entry['principalId'] ?? ''))) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] */
    private function drawerRoleLabelsForUser(\TinyTickets\Dto\UserDTO $user, DrawerDTO $drawer): array
    {
        $labels = [];
        foreach ($user->assignments as $assignment) {
            $matchesDrawer = $assignment->scopeType === \TinyTickets\Dto\RoleAssignmentDTO::SCOPE_DRAWER && $assignment->scopeId === $drawer->id;
            $matchesTeam = $drawer->teamId !== null && $drawer->teamId !== '' && $assignment->scopeType === \TinyTickets\Dto\RoleAssignmentDTO::SCOPE_TEAM && $assignment->scopeId === $drawer->teamId;
            if (($matchesDrawer || $matchesTeam) && str_contains($assignment->role, 'doc_drawer')) {
                $labels[] = DrawerPolicies::roleLabel($assignment->role);
            }
        }
        foreach ($drawer->access as $entry) {
            $role = (string) ($entry['role'] ?? '');
            if ($role !== '' && $this->principalMatchesUser($user, (string) ($entry['principalType'] ?? ''), (string) ($entry['principalId'] ?? ''))) {
                $labels[] = DrawerPolicies::roleLabel($role);
            }
        }
        $labels = array_values(array_unique($labels));
        sort($labels);
        return $labels;
    }

    private function principalMatchesUser(\TinyTickets\Dto\UserDTO $user, string $type, string $principalId): bool
    {
        $principalId = trim($principalId);
        if ($principalId === '') {
            return false;
        }
        if ($type === 'user') {
            return $user->id === $principalId;
        }
        if ($type === 'group') {
            return in_array($principalId, $user->groupIds, true);
        }
        if ($type === 'directory_group') {
            return $this->access->directoryGroupMatches($principalId, $user->directoryGroups);
        }
        return false;
    }

    /** @param array<string, mixed> $extra */
    private function appendAccessEvent(DrawerDTO $drawer, AuthContextDTO $ctx, string $type, string $summary, array $extra = []): void
    {
        $drawer->accessEvents[] = array_merge([
            'id' => Ids::new('dae'),
            'type' => $type,
            'at' => Dates::now(),
            'by' => $ctx->user->id,
            'byName' => $ctx->user->name,
            'scope' => 'drawer',
            'summary' => $summary,
        ], $extra);
        if (count($drawer->accessEvents) > 100) {
            $drawer->accessEvents = array_slice($drawer->accessEvents, -100);
        }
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
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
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
        $template = null;
        $templateId = trim((string) ($input['templateId'] ?? ''));
        if ($templateId !== '') {
            if ($type !== 'page') {
                $errors['templateId'] = 'Page templates can only be used when creating a page.';
            } else {
                $template = $this->templateFor($ctx->tenant->id, $templateId);
                if ($template === null) {
                    $errors['templateId'] = 'Select a valid page template.';
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($parentId !== null) {
            $parentNode = $this->findNodeIn($nodes, $parentId);
            if ($parentNode !== null) {
                $this->requireNodePermission($ctx, $drawer, $parentNode, 'edit', 'You do not have permission to create content inside this parent.', $nodes);
            }
        }
        $now = Dates::now();
        $position = 1;
        foreach ($nodes as $node) {
            if ($node->parentId === $parentId) {
                $position = max($position, $node->position + 1);
            }
        }
        $pageMarkdown = null;
        if ($type === 'page') {
            $pageMarkdown = $template !== null ? $this->renderTemplateMarkdown($template, $title) : (string) ($input['markdown'] ?? '');
            $this->assertDrawioEmbedsValid($pageMarkdown);
            $this->assertConnectorEmbedsValid($pageMarkdown);
        }
        $node = new DrawerNodeDTO(
            Ids::new('drn'), $ctx->tenant->id, $drawer->id, $parentId, $type, $title, $position,
            Input::bool($input['restricted'] ?? false, false), null, null, $ctx->user->id, $now, $now, false
        );
        $this->repo->saveNode($node);
        if ($type === 'page') {
            $markdown = (string) $pageMarkdown;
            $message = trim((string) ($input['message'] ?? ''));
            if ($message === '' && $template !== null) {
                $message = 'Created from template: ' . $template['label'];
            } elseif ($message === '') {
                $message = 'Initial version';
            }
            $revision = $this->createRevision($ctx, $drawer, $node, $title, $markdown, $message);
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
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type === 'page' && !$this->nodeDraftAccess($nodePerms) && $node->publishedRevisionId === null) {
            throw HttpException::notFound('Document has not been published yet.', 'drawer_page_unpublished');
        }
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function updateNode(AuthContextDTO $ctx, string $id, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $this->requireNodePermission($ctx, $drawer, $node, 'edit', 'You do not have permission to edit this document.', $nodes);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        $errors = [];
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if (mb_strlen($title) < 1 || mb_strlen($title) > 200) {
                $errors['title'] = 'Title must be between 1 and 200 characters.';
            } else {
                $node->title = $title;
            }
        }
        $restrictedBefore = $node->restricted;
        if (array_key_exists('restricted', $input)) {
            $node->restricted = Input::bool($input['restricted'], $node->restricted);
        }
        $newParent = null;
        if (array_key_exists('parentId', $input)) {
            $parentId = $this->nullableString($input['parentId']);
            if ($parentId !== null) {
                $parent = $this->findNodeIn($nodes, $parentId);
                if ($parent === null || $parent->archived || $parent->id === $node->id || !in_array($parent->type, ['folder', 'page'], true)) {
                    $errors['parentId'] = 'Select a valid parent folder or page in this drawer.';
                } elseif ($this->isDescendant($nodes, $parentId, $node->id)) {
                    $errors['parentId'] = 'A page or folder cannot be moved inside itself.';
                } else {
                    $newParent = $parent;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($newParent !== null) {
            $this->requireNodePermission($ctx, $drawer, $newParent, 'edit', 'You do not have permission to move content into this parent.', $nodes);
            $node->parentId = $newParent->id;
        } elseif (array_key_exists('parentId', $input)) {
            $node->parentId = null;
        }
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        if ($restrictedBefore !== $node->restricted) {
            $this->appendAccessEvent($drawer, $ctx, 'node_access_updated', sprintf('Node "%s" visibility updated: %s.', $node->title, $node->restricted ? 'restricted' : 'tenant-wide read'), [
                'scope' => 'node', 'nodeId' => $node->id, 'nodeTitle' => $node->title, 'restricted' => $node->restricted,
            ]);
            $drawer->updatedAt = Dates::now();
            $this->repo->saveDrawer($drawer);
        }
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    public function deleteNode(AuthContextDTO $ctx, string $id): int
    {
        $node = $this->findNodeOrFail($ctx, $id);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $this->requireNodePermission($ctx, $drawer, $node, 'edit', 'You do not have permission to delete this document.', $nodes);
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
        foreach ($nodes as $candidate) {
            if (isset($ids[$candidate->id])) {
                $this->requireNodePermission($ctx, $drawer, $candidate, 'edit', 'You do not have permission to delete this document or its descendants.', $nodes);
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
        $this->requireNodePermission($ctx, $drawer, $node, 'edit', 'You do not have permission to edit this document.');
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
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
        $this->assertDrawioEmbedsValid($markdown);
        $this->assertConnectorEmbedsValid($markdown);
        $message = trim((string) ($input['message'] ?? ''));
        if (mb_strlen($message) > 300) {
            throw HttpException::validation(['message' => 'Revision message must be 300 characters or fewer.']);
        }
        $restrictedBefore = $node->restricted;
        if (array_key_exists('restricted', $input)) {
            $node->restricted = Input::bool($input['restricted'], $node->restricted);
        }
        $currentRevision = $node->currentRevisionId !== null ? $this->repo->findRevision($ctx->tenant->id, $node->currentRevisionId) : null;
        if ($currentRevision !== null && $currentRevision->status === 'in_review') {
            throw HttpException::conflict('This revision is in review. Withdraw it before editing.', 'revision_in_review');
        }
        $revision = $this->createRevision($ctx, $drawer, $node, $title, $markdown, $message);
        $node->title = $title;
        $node->currentRevisionId = $revision->id;
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        if ($restrictedBefore !== $node->restricted) {
            $this->appendAccessEvent($drawer, $ctx, 'node_access_updated', sprintf('Node "%s" visibility updated: %s.', $node->title, $node->restricted ? 'restricted' : 'tenant-wide read'), [
                'scope' => 'node', 'nodeId' => $node->id, 'nodeTitle' => $node->title, 'restricted' => $node->restricted,
            ]);
            $drawer->updatedAt = Dates::now();
            $this->repo->saveDrawer($drawer);
        }
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function workflow(AuthContextDTO $ctx, string $nodeId, array $input): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->access->requireView($ctx, $drawer);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node, $nodes);
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        if ($node->type !== 'page') {
            throw HttpException::validation(['node' => 'Workflow actions apply to Markdown pages.']);
        }
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        $revisionId = trim((string) ($input['revisionId'] ?? ''));
        $revision = null;
        if ($revisionId !== '') {
            $revision = $this->repo->findRevision($ctx->tenant->id, $revisionId);
            if ($revision === null || $revision->nodeId !== $node->id) {
                throw HttpException::notFound('Revision not found.', 'revision_not_found');
            }
        } elseif ($node->currentRevisionId !== null) {
            $revision = $this->repo->findRevision($ctx->tenant->id, $node->currentRevisionId);
        }
        if ($revision === null) {
            throw HttpException::conflict('This page has no revision to process.', 'revision_missing');
        }
        if ($node->currentRevisionId !== $revision->id) {
            throw HttpException::conflict('Only the current revision can be submitted, reviewed or published.', 'revision_not_current');
        }
        $note = trim((string) ($input['note'] ?? ''));
        if (mb_strlen($note) > 2000) {
            throw HttpException::validation(['note' => 'Note must be 2000 characters or fewer.']);
        }
        $now = Dates::now();
        $event = static function (string $eventAction, AuthContextDTO $ctx, string $note = '', bool $selfApproved = false) use (&$revision, $now): void {
            $row = ['action' => $eventAction, 'byId' => $ctx->user->id, 'byName' => $ctx->user->name, 'at' => $now, 'note' => $note];
            if ($eventAction === 'approved') {
                $row['selfApproved'] = $selfApproved;
            }
            $revision->workflow[] = $row;
        };
        switch ($action) {
            case 'submit':
                if (!$nodePerms['edit']) {
                    throw HttpException::forbidden('You do not have permission to submit revisions in this document.');
                }
                if (!in_array($revision->status, ['draft', 'changes_requested'], true)) {
                    throw HttpException::conflict('Only draft or changes-requested revisions can be submitted for review.', 'revision_not_submittable');
                }
                $revision->status = 'in_review';
                $event('submitted', $ctx, $note);
                break;
            case 'withdraw':
                if (!$nodePerms['edit']) {
                    throw HttpException::forbidden('You do not have permission to withdraw revisions in this document.');
                }
                if ($revision->status !== 'in_review') {
                    throw HttpException::conflict('Only revisions in review can be withdrawn.', 'revision_not_in_review');
                }
                if ($revision->authorId !== $ctx->user->id && !$nodePerms['manage']) {
                    throw HttpException::forbidden('Only the author or a drawer admin can withdraw this submission.');
                }
                $revision->status = 'draft';
                $event('withdrawn', $ctx, $note);
                break;
            case 'approve':
                if ($revision->status !== 'in_review') {
                    throw HttpException::conflict('Only revisions in review can be approved.', 'revision_not_in_review');
                }
                $verdict = $this->access->approvalVerdict($ctx, $drawer, $nodes, $node, $revision->authorId);
                if (!$verdict['authorized']) {
                    throw HttpException::forbidden($node->restricted
                        ? 'Restricted content requires approval by a drawer admin (or higher tenant-wide admin).'
                        : 'Approval requires a publisher or drawer admin.');
                }
                if ($verdict['self'] && $verdict['blocked']) {
                    throw HttpException::forbidden($verdict['strict']
                        ? 'This workspace enforces strict four-eyes approvals; another eligible approver must approve this revision.'
                        : 'Another eligible publisher or drawer admin must approve this revision.');
                }
                $selfApproved = $verdict['self'] && $verdict['soleApprover'];
                $revision->status = 'approved';
                $event('approved', $ctx, $note, $selfApproved);
                break;
            case 'reject':
                if ($revision->status !== 'in_review') {
                    throw HttpException::conflict('Only revisions in review can be rejected.', 'revision_not_in_review');
                }
                if (!$nodePerms['review'] && !$nodePerms['manage']) {
                    throw HttpException::forbidden('You do not have permission to review revisions in this drawer.');
                }
                if (mb_strlen($note) < 3) {
                    throw HttpException::validation(['note' => 'Enter a short reason for requesting changes.']);
                }
                $revision->status = 'changes_requested';
                $event('changes_requested', $ctx, $note);
                break;
            case 'publish':
                if ($revision->status !== 'approved') {
                    throw HttpException::conflict('A revision must be approved before it can be published.', 'revision_not_approved');
                }
                if (!$nodePerms['publish'] && !$nodePerms['manage']) {
                    throw HttpException::forbidden('You do not have permission to publish revisions in this drawer.');
                }
                if ($node->publishedRevisionId !== null && $node->publishedRevisionId !== $revision->id) {
                    $oldPublished = $this->repo->findRevision($ctx->tenant->id, $node->publishedRevisionId);
                    if ($oldPublished !== null && $oldPublished->status === 'published') {
                        $oldPublished->status = 'superseded';
                        $oldPublished->workflow[] = ['action' => 'superseded', 'byId' => $ctx->user->id, 'byName' => $ctx->user->name, 'at' => $now, 'note' => ''];
                        $this->repo->saveRevision($oldPublished);
                    }
                }
                $revision->status = 'published';
                $event('published', $ctx, $note);
                $node->publishedRevisionId = $revision->id;
                break;
            default:
                throw HttpException::validation(['action' => 'Select submit, approve, reject, publish or withdraw.']);
        }
        $this->repo->saveRevision($revision);
        $node->updatedAt = $now;
        $this->repo->saveNode($node);
        if ($revision->status === 'published') {
            $this->events?->emit($ctx, 'doc_drawer', 'drawer.page.published', [
                'drawerId' => $drawer->id,
                'nodeId' => $node->id,
                'revisionId' => $revision->id,
                'title' => $node->title,
            ], 'drawer.page.published:' . $revision->id);
        }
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
        $nodePerms = $this->requireNodeVisible($ctx, $drawer, $node);
        $revision = $this->repo->findRevision($ctx->tenant->id, $revisionId);
        if ($revision === null || $revision->nodeId !== $node->id) {
            throw HttpException::notFound('Revision not found.', 'revision_not_found');
        }
        if (!$this->nodeDraftAccess($nodePerms) && !in_array($revision->status, ['published', 'superseded'], true)) {
            throw HttpException::notFound('Revision not found.', 'revision_not_found');
        }
        return $this->revisionPayload($revision);
    }

    /** @return array<string, mixed> */
    public function uploadImage(AuthContextDTO $ctx, string $drawerId, array $file, array $input = []): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $drawerId);
        $this->access->requireEdit($ctx, $drawer);
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        $spec = $this->validateUpload($file, true);
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        $fileDto = $this->storeFile($ctx, $drawer, null, $bytes, $spec);
        $nodeId = $this->nullableString($input['nodeId'] ?? null);
        if ($nodeId !== null) {
            $node = $this->repo->findNode($ctx->tenant->id, $nodeId);
            if ($node !== null && $node->drawerId === $drawer->id) {
                $this->requireNodePermission($ctx, $drawer, $node, 'edit', 'You do not have permission to attach images to this document.');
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
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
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
            $this->requireNodePermission($ctx, $drawer, $parent, 'edit', 'You do not have permission to add files inside this parent.', $nodes);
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
        $this->events?->emit($ctx, 'doc_drawer', 'drawer.file.uploaded', [
            'drawerId' => $drawer->id,
            'nodeId' => $node->id,
            'fileId' => $fileDto->id,
            'sha256' => $fileDto->sha256,
            'version' => 1,
        ], 'drawer.file.uploaded:' . $fileDto->id);
        return $this->nodeDetail($ctx, $node, $drawer);
    }

    /** @return array<string, mixed> */
    public function uploadFileVersion(AuthContextDTO $ctx, string $nodeId, array $file): array
    {
        $node = $this->findNodeOrFail($ctx, $nodeId);
        $drawer = $this->findDrawerOrFail($ctx, $node->drawerId);
        $this->requireNodePermission($ctx, $drawer, $node, 'edit', 'You do not have permission to update this file.');
        if ($drawer->archived) {
            throw HttpException::conflict('Archived drawers are read-only.', 'drawer_archived');
        }
        if ($node->archived || $node->type !== 'file') {
            throw HttpException::validation(['node' => 'Select a file node to upload a new version.']);
        }
        $spec = $this->validateUpload($file, false);
        $bytes = (string) file_get_contents((string) $file['tmp_name']);
        $fileDto = $this->storeFile($ctx, $drawer, $node->id, $bytes, $spec);
        $node->currentFileId = $fileDto->id;
        $node->updatedAt = Dates::now();
        $this->repo->saveNode($node);
        $this->events?->emit($ctx, 'doc_drawer', 'drawer.file.uploaded', [
            'drawerId' => $drawer->id,
            'nodeId' => $node->id,
            'fileId' => $fileDto->id,
            'sha256' => $fileDto->sha256,
        ], 'drawer.file.uploaded:' . $fileDto->id);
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
    public function drawerDiagram(AuthContextDTO $ctx, string $fileId): array
    {
        $payload = $this->fileContent($ctx, $fileId);
        $file = $payload['file'];
        if (strtolower($file->extension) !== 'drawio') {
            throw HttpException::validation(['file' => 'Select a .drawio diagram file to render.']);
        }
        $bytes = $payload['bytes'];
        $limits = $this->limits();
        if (strlen($bytes) > $limits['maxDiagramBytes']) {
            throw new HttpException(422, 'drawer_diagram_too_large', sprintf('The draw.io diagram exceeds the %d byte render limit.', (int) $limits['maxDiagramBytes']));
        }
        try {
            $rendered = DrawioRenderer::render($bytes);
        } catch (\RuntimeException $e) {
            throw new HttpException(422, 'drawer_diagram_invalid', 'Unable to render draw.io diagram: ' . $e->getMessage());
        }
        return [
            'fileId' => $file->id,
            'filename' => $file->filename,
            'sha256' => $file->sha256,
            'svg' => $rendered['svg'],
            'width' => $rendered['width'],
            'height' => $rendered['height'],
            'title' => $rendered['title'],
            'pageCount' => $rendered['pageCount'],
            'cellCount' => $rendered['cellCount'],
            'warnings' => $rendered['warnings'],
        ];
    }

    /** @return array<string, mixed> */
    public function listDrawerDiagrams(AuthContextDTO $ctx, string $drawerId): array
    {
        $drawer = $this->findDrawerOrFail($ctx, $drawerId);
        $this->access->requireView($ctx, $drawer);
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $diagrams = [];
        foreach ($nodes as $node) {
            if ($node->archived || $node->type !== 'file' || $node->currentFileId === null) {
                continue;
            }
            $perms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
            if (!$perms['view']) {
                continue;
            }
            $file = $this->repo->findFile($ctx->tenant->id, $node->currentFileId);
            if ($file === null || strtolower($file->extension) !== 'drawio') {
                continue;
            }
            $diagrams[] = [
                'nodeId' => $node->id,
                'fileId' => $file->id,
                'title' => $node->title,
                'filename' => $file->filename,
                'sha256' => $file->sha256,
                'sizeBytes' => $file->sizeBytes,
                'restricted' => $node->restricted,
                'updatedAt' => $node->updatedAt,
            ];
        }
        usort($diagrams, static fn (array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
        return ['drawerId' => $drawer->id, 'drawer' => ['id' => $drawer->id, 'key' => $drawer->key, 'name' => $drawer->name], 'diagrams' => $diagrams, 'total' => count($diagrams)];
    }

    /** @return array<string, mixed> */
    private function detail(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $nodes = $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $visible = [];
        $nodeAccessMaps = [];
        $restrictedAccess = $this->access->canViewRestricted($ctx, $drawer->id);
        $canEdit = $this->access->canEdit($ctx, $drawer->id);
        $canManage = $this->access->canManage($ctx, $drawer->id);
        foreach ($nodes as $node) {
            if ($node->archived) {
                continue;
            }
            $nodePerms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
            if (!$nodePerms['view']) {
                continue;
            }
            if ($node->type === 'page' && !$this->nodeDraftAccess($nodePerms) && $node->publishedRevisionId === null) {
                continue;
            }
            $visible[] = $node;
            $nodeAccessMaps[$node->id] = $this->access->nodeAccessMap($ctx, $drawer, $nodes, $node);
        }
        $pages = array_values(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'page'));
        usort($pages, static fn (DrawerNodeDTO $a, DrawerNodeDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        $recent = array_map(fn (DrawerNodeDTO $node): array => $this->nodeSummary($node, $nodeAccessMaps[$node->id] ?? null), array_slice($pages, 0, 8));
        $archivedNodes = [];
        foreach ($nodes as $node) {
            if (!$node->archived) {
                continue;
            }
            $nodePerms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
            if ($nodePerms['view']) {
                $archivedNodes[] = $this->nodeSummary($node, $this->access->nodeAccessMap($ctx, $drawer, $nodes, $node));
            }
        }
        usort($archivedNodes, static fn (array $a, array $b): int => strnatcasecmp((string) $a['title'], (string) $b['title']));
        $accessPreview = $canManage ? $this->drawerAccessPreview($ctx, $drawer, $nodes) : null;
        return [
            'id' => $drawer->id,
            'key' => $drawer->key,
            'name' => $drawer->name,
            'description' => $drawer->description,
            'visibility' => $drawer->visibility,
            'archived' => $drawer->archived,
            'createdBy' => $drawer->createdBy,
            'teamId' => $drawer->teamId,
            'teamName' => $drawer->teamId !== null ? $this->groups?->find($ctx->tenant->id, $drawer->teamId)?->name : null,
            'isOwner' => $this->access->isOwner($ctx, $drawer),
            'isMember' => $this->access->isMember($ctx, $drawer),
            'createdAt' => $drawer->createdAt,
            'updatedAt' => $drawer->updatedAt,
            'tree' => $this->buildTree($visible, $nodeAccessMaps),
            'nodes' => array_map(fn (DrawerNodeDTO $node): array => $this->nodeSummary($node, $nodeAccessMaps[$node->id] ?? null), $visible),
            'archivedNodes' => array_slice($archivedNodes, 0, 200),
            'recentPages' => $recent,
            'counts' => [
                'pages' => count(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'page')),
                'folders' => count(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'folder')),
                'files' => count(array_filter($visible, static fn (DrawerNodeDTO $n): bool => $n->type === 'file')),
            ],
            'permissions' => [
                'canEdit' => $canEdit,
                'canManage' => $canManage,
                'canViewRestricted' => $restrictedAccess,
                'canReview' => $this->access->canReview($ctx, $drawer->id),
                'canPublish' => $this->access->canPublish($ctx, $drawer->id),
            ],
            'accessMap' => $this->access->drawerAccessMap($ctx, $drawer),
            'access' => $canManage ? $this->resolvedAccess($ctx, $drawer) : [],
            'accessEvents' => $canManage ? array_slice(array_reverse($drawer->accessEvents), 0, 100) : [],
            'effectiveAccess' => $accessPreview['users'] ?? [],
            'warnings' => $accessPreview['warnings'] ?? [],
            'adminCoverage' => $accessPreview['adminCoverage'] ?? null,
            'limits' => $this->limits(),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(AuthContextDTO $ctx, DrawerDTO $drawer): array
    {
        $detail = $this->detail($ctx, $drawer);
        unset($detail['nodes'], $detail['recentPages'], $detail['limits'], $detail['effectiveAccess'], $detail['accessEvents']);
        return $detail;
    }

    /** @return array<int, array<string, mixed>> */
    private function buildTree(array $nodes, array $accessByNode = []): array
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
        $build = function (string $parentId) use (&$build, $byParent, $accessByNode): array {
            $out = [];
            foreach ($byParent[$parentId] ?? [] as $node) {
                $row = $this->nodeSummary($node, $accessByNode[$node->id] ?? null);
                $row['children'] = $build($node->id);
                $out[] = $row;
            }
            return $out;
        };
        return $build('');
    }

    /** @param array<string, bool>|null $accessMap @return array<string, mixed> */
    private function nodeSummary(DrawerNodeDTO $node, ?array $accessMap = null): array
    {
        $row = [
            'id' => $node->id, 'drawerId' => $node->drawerId, 'parentId' => $node->parentId,
            'type' => $node->type, 'title' => $node->title, 'position' => $node->position,
            'restricted' => $node->restricted, 'currentRevisionId' => $node->currentRevisionId,
            'publishedRevisionId' => $node->publishedRevisionId,
            'currentFileId' => $node->currentFileId, 'updatedAt' => $node->updatedAt,
            'archived' => $node->archived,
            'inheritAccess' => $node->inheritAccess,
            'hasAccessOverride' => $node->access !== [] || !$node->inheritAccess,
        ];
        if ($accessMap !== null) {
            $row['accessMap'] = $accessMap;
        }
        return $row;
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
        $nodePerms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
        $base = $this->nodeSummary($node);
        $base['breadcrumbs'] = $breadcrumbs;
        $base['children'] = [];
        foreach ($nodes as $candidate) {
            if ($candidate->parentId === $node->id && !$candidate->archived) {
                $childPerms = $this->access->nodePermissions($ctx, $drawer, $nodes, $candidate);
                if ($childPerms['view']) {
                    $base['children'][] = $this->nodeSummary($candidate);
                }
            }
        }
        $base['accessMap'] = $this->access->nodeAccessMap($ctx, $drawer, $nodes, $node);
        $drawerCanManage = $this->access->canManage($ctx, $drawer->id);
        $canEdit = $nodePerms['edit'] && !$drawer->archived;
        $canManage = $nodePerms['manage'];
        $canReview = $nodePerms['review'];
        $canPublish = $nodePerms['publish'];
        $canSeeDrafts = $this->nodeDraftAccess($nodePerms);
        $workflow = [
            'canSubmit' => false, 'canWithdraw' => false, 'canApprove' => false,
            'canReject' => false, 'canPublish' => false, 'status' => null,
        ];
        $detail = [
            'node' => $base,
            'accessMap' => $base['accessMap'],
            'drawer' => [
                'id' => $drawer->id, 'key' => $drawer->key, 'name' => $drawer->name,
                'visibility' => $drawer->visibility, 'archived' => $drawer->archived,
            ],
            'permissions' => [
                'canEdit' => $canEdit,
                'canManage' => $canManage,
                'canReview' => $canReview,
                'canPublish' => $canPublish,
                'canSubmit' => false,
                'canWithdraw' => false,
                'canApprove' => false,
                'canReject' => false,
            ],
            'limits' => $this->limits(),
        ];
        if ($drawerCanManage) {
            $preview = $this->drawerAccessPreview($ctx, $drawer, $nodes, $node);
            $detail['access'] = $this->resolvedEntries($ctx, $node->access);
            $detail['inheritAccess'] = $node->inheritAccess;
            $detail['effectiveAccess'] = $preview['users'];
            $detail['warnings'] = $preview['warnings'];
            $detail['adminCoverage'] = $preview['adminCoverage'];
            $nodeEvents = array_values(array_filter($drawer->accessEvents, static fn (array $event): bool => ($event['scope'] ?? '') === 'node' && ($event['nodeId'] ?? null) === $node->id));
            $detail['accessEvents'] = array_slice(array_reverse($nodeEvents), 0, 100);
        }
        if ($node->type === 'page') {
            $revisions = $this->repo->revisionsForNode($ctx->tenant->id, $node->id);
            $current = null;
            $published = null;
            foreach ($revisions as $revision) {
                if ($revision->id === $node->currentRevisionId) {
                    $current = $revision;
                }
                if ($revision->id === $node->publishedRevisionId) {
                    $published = $revision;
                }
            }
            if ($canSeeDrafts) {
                if ($current === null && $revisions !== []) {
                    $current = $revisions[0];
                }
            }
            $display = $canSeeDrafts ? ($current ?? $published) : $published;
            if ($display === null) {
                $display = $revisions[0] ?? null;
            }
            $detail['revision'] = $display !== null ? $this->revisionPayload($display, true) : null;
            $detail['publishedRevision'] = $published !== null ? $this->revisionPayload($published, false) : null;
            $detail['canSave'] = $canEdit && $display !== null && $display->status !== 'in_review';
            $visibleRevisions = $canSeeDrafts
                ? $revisions
                : array_values(array_filter($revisions, static fn (DrawerRevisionDTO $r): bool => in_array($r->status, ['published', 'superseded'], true)));
            $detail['revisions'] = array_map(fn (DrawerRevisionDTO $r): array => $this->revisionPayload($r, false) + [
                'isCurrent' => $r->id === ($current?->id),
                'isPublished' => $r->id === ($published?->id),
                'isDraft' => $r->id === ($current?->id) && $r->status !== 'published',
            ], $visibleRevisions);
            $detail['permissions']['canCreateManifest'] = ($nodePerms['publish'] || $nodePerms['manage'])
                && !$drawer->archived
                && array_filter($revisions, static fn (DrawerRevisionDTO $r): bool => in_array($r->status, ['approved', 'published'], true)) !== [];
            $visibleManifests = [];
            foreach ($this->manifestsForNode($ctx->tenant->id, $node->id) as $manifestRow) {
                if ($this->manifestVisibleTo($ctx, $manifestRow, $canSeeDrafts)) {
                    $visibleManifests[] = $this->manifestPayload($ctx, $manifestRow);
                }
            }
            usort($visibleManifests, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
            $detail['manifests'] = $visibleManifests;
            if ($canSeeDrafts && $current !== null) {
                $detail['permissions']['canSubmit'] = $canEdit && in_array($current->status, ['draft', 'changes_requested'], true);
                $detail['permissions']['canWithdraw'] = $canEdit && $current->status === 'in_review' && ($current->authorId === $ctx->user->id || $canManage);
                $approvalVerdict = $current->status === 'in_review'
                    ? $this->access->approvalVerdict($ctx, $drawer, $nodes, $node, $current->authorId)
                    : null;
                $detail['permissions']['canApprove'] = $approvalVerdict !== null
                    && $approvalVerdict['authorized']
                    && !($approvalVerdict['self'] && $approvalVerdict['blocked']);
                $detail['permissions']['selfApprovalSole'] = $approvalVerdict !== null
                    && $approvalVerdict['self'] && $approvalVerdict['soleApprover'];
                $detail['permissions']['selfApprovalBlocked'] = $approvalVerdict !== null
                    && $approvalVerdict['self'] && $approvalVerdict['blocked'];
                $detail['permissions']['canReject'] = $current->status === 'in_review' && ($canReview || $canManage);
                $detail['permissions']['canPublish'] = $current->status === 'approved' && ($canPublish || $canManage);
                $workflow = [
                    'canSubmit' => $detail['permissions']['canSubmit'],
                    'canWithdraw' => $detail['permissions']['canWithdraw'],
                    'canApprove' => $detail['permissions']['canApprove'],
                    'canReject' => $detail['permissions']['canReject'],
                    'canPublish' => $detail['permissions']['canPublish'],
                    'status' => $current->status,
                ];
            } elseif ($display !== null) {
                $workflow['status'] = $display->status;
            }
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
        foreach (['submit' => 'canSubmit', 'withdraw' => 'canWithdraw', 'approve' => 'canApprove', 'reject' => 'canReject', 'publish' => 'canPublish', 'manage' => 'canManage', 'edit' => 'canEdit', 'review' => 'canReview'] as $operation => $permissionKey) {
            $detail['accessMap'][$operation] = (bool) ($detail['permissions'][$permissionKey] ?? false);
        }
        $detail['workflow'] = $workflow;
        return $detail;
    }

    /** @return array<string, mixed> */
    private function revisionPayload(DrawerRevisionDTO $revision, bool $includeMarkdown = true): array
    {
        $approval = null;
        foreach ($revision->workflow as $event) {
            if (($event['action'] ?? '') === 'approved') {
                $approval = [
                    'byId' => $event['byId'] ?? null,
                    'byName' => $event['byName'] ?? null,
                    'at' => $event['at'] ?? null,
                    'note' => $event['note'] ?? '',
                    'selfApproved' => (bool) ($event['selfApproved'] ?? false),
                ];
            }
        }
        $row = [
            'id' => $revision->id, 'nodeId' => $revision->nodeId, 'revisionNumber' => $revision->revisionNumber,
            'parentRevisionId' => $revision->parentRevisionId, 'hash' => $revision->hash,
            'title' => $revision->title, 'message' => $revision->message, 'authorId' => $revision->authorId,
            'authorName' => $revision->authorName, 'createdAt' => $revision->createdAt,
            'status' => $revision->status, 'attachments' => $revision->attachments,
            'workflow' => array_values($revision->workflow),
            'connectorSnapshots' => array_values($revision->connectorSnapshots),
            'approval' => $approval,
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

    private function assertDrawioEmbedsValid(string $markdown): void
    {
        $parsed = DrawioRenderer::parseEmbeds($markdown);
        if ($parsed['errors'] !== []) {
            throw HttpException::validation(['markdown' => $parsed['errors'][0]]);
        }
    }

    private function assertConnectorEmbedsValid(string $markdown): void
    {
        $parsed = DrawerConnectorService::parseConnectorEmbeds($markdown);
        if ($parsed['errors'] !== []) {
            throw HttpException::validation(['markdown' => $parsed['errors'][0]]);
        }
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
        $fileIds = array_values(array_unique(array_merge($fileIds, DrawioRenderer::embedFileIds($markdown))));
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
        $connectorSnapshots = $this->connectors !== null ? $this->connectors->snapshotEmbeds($ctx, $markdown, $node->id) : [];
        $hash = DrawerManifestVerifier::revisionHash($title, $markdown, $attachments, $connectorSnapshots);
        $revision = new DrawerRevisionDTO(
            Ids::new('drev'), $ctx->tenant->id, $drawer->id, $node->id, $next, $parentRevisionId,
            $hash, $title, $markdown, mb_substr($message, 0, 300), $attachments, $ctx->user->id, $ctx->user->name, Dates::now(), 'draft', [], $connectorSnapshots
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
        if ($extension === 'drawio') {
            if (strlen($bytes) > $limits['maxDiagramBytes']) {
                throw HttpException::validation(['file' => sprintf('The draw.io diagram exceeds the %d byte diagram limit.', (int) $limits['maxDiagramBytes'])]);
            }
            try {
                DrawioRenderer::render($bytes);
            } catch (\RuntimeException $e) {
                throw HttpException::validation(['file' => 'The file is not a valid draw.io diagram: ' . $e->getMessage()]);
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

    /** @param array{view:bool,edit:bool,review:bool,publish:bool,manage:bool} $perms */
    private function nodeDraftAccess(array $perms): bool
    {
        return $perms['edit'] || $perms['review'] || $perms['publish'] || $perms['manage'];
    }

    /**
     * @param DrawerNodeDTO[]|null $nodes
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    private function requireNodeVisible(AuthContextDTO $ctx, DrawerDTO $drawer, DrawerNodeDTO $node, ?array $nodes = null): array
    {
        $nodes ??= $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $perms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
        if (!$perms['view']) {
            throw HttpException::forbidden($node->restricted
                ? 'You do not have permission to view this restricted document.'
                : 'You do not have permission to view this document.');
        }
        return $perms;
    }

    /**
     * @param DrawerNodeDTO[]|null $nodes
     * @return array{view:bool,edit:bool,review:bool,publish:bool,manage:bool}
     */
    private function requireNodePermission(AuthContextDTO $ctx, DrawerDTO $drawer, DrawerNodeDTO $node, string $permission, string $message, ?array $nodes = null): array
    {
        $nodes ??= $this->repo->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $perms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
        if (empty($perms[$permission])) {
            throw HttpException::forbidden($message);
        }
        return $perms;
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
