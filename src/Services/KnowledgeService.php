<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\KnowledgeRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

final class KnowledgeService
{
    public function __construct(
        private readonly KnowledgeRepositoryInterface $articles,
        private readonly SequenceRepositoryInterface $sequences,
        private readonly AssetRepositoryInterface $assets,
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
        private readonly ?CategoryService $categories = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {}

    private function allows(AuthContextDTO $ctx, string $operation, ?KnowledgeArticleDTO $article = null): bool
    {
        if ($this->authorization === null) {
            return match ($operation) {
                'read' => $ctx->canAny(['app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:knowledge.viewPublished', 'app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage']),
                'create' => $ctx->can('app:tiny_tickets:knowledge.create') || $ctx->can('app:tiny_tickets:knowledge.manage'),
                'manage' => $article !== null && $this->legacyCanManage($ctx, $article),
                'publish_capability' => $ctx->can('app:tiny_tickets:knowledge.publish'),
                'archive_capability' => $ctx->can('app:tiny_tickets:knowledge.archive'),
                default => false,
            };
        }
        return $this->authorization->can(
            $ctx,
            'knowledge_article',
            $operation,
            $article !== null ? KnowledgePolicies::articleObject($article) : null
        );
    }

    private function legacyCanManage(AuthContextDTO $ctx, KnowledgeArticleDTO $article): bool
    {
        if ($ctx->can('app:tiny_tickets:knowledge.manage')) {
            return true;
        }
        return $ctx->can('app:tiny_tickets:knowledge.create')
            && $article->authorId === $ctx->user->id
            && in_array($article->status, ['draft', 'in_review'], true);
    }

    private function articleVisible(AuthContextDTO $ctx, KnowledgeArticleDTO $article): bool
    {
        if ($this->authorization === null) {
            return $ctx->can('app:tiny_tickets:knowledge.viewAll')
                || $article->status === 'published'
                || $article->authorId === $ctx->user->id;
        }
        return $this->authorization->isVisible($ctx, 'knowledge_article', KnowledgePolicies::articleObject($article), 'read');
    }

    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        if (!$this->allows($ctx, 'read')) {
            throw HttpException::forbidden('You do not have permission to view knowledge articles.');
        }
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $status = (string) ($params['status'] ?? '');
        $category = (string) ($params['category'] ?? '');
        $audience = (string) ($params['audience'] ?? '');
        $mine = in_array((string) ($params['mine'] ?? ''), ['1', 'me', 'true'], true);
        $rows = [];
        foreach ($this->articles->forTenant($ctx->tenant->id) as $a) {
            if (!$this->articleVisible($ctx, $a)) {
                continue;
            }
            if ($mine && $a->authorId !== $ctx->user->id) {
                continue;
            }
            if ($status !== '' && $a->status !== $status) {
                continue;
            }
            if ($category !== '' && $a->category !== $category) {
                continue;
            }
            if ($audience !== '' && $a->audience !== $audience) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower($a->title . ' ' . $a->summary . ' ' . $a->body . ' ' . implode(' ', $a->tags)), $search)) {
                continue;
            }
            $rows[] = $this->transform($ctx, $a);
        }
        usort($rows, fn ($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
        $counts = ['total' => count($rows)];
        foreach (['draft', 'in_review', 'published', 'archived'] as $s) {
            $counts[$s] = count(array_filter($rows, fn ($x) => $x['status'] === $s));
        }
        return ['items' => $rows, 'counts' => $counts];
    }

    public function show(AuthContextDTO $ctx, string $id): array
    {
        if (!$this->allows($ctx, 'read')) {
            throw HttpException::forbidden('You do not have permission to view knowledge articles.');
        }
        $a = $this->findOrFail($ctx, $id);
        if (!$this->articleVisible($ctx, $a)) {
            throw HttpException::notFound('Article not found.', 'knowledge_not_found');
        }
        return $this->transform($ctx, $a, true);
    }

    public function create(AuthContextDTO $ctx, array $input): KnowledgeArticleDTO
    {
        if (!$this->allows($ctx, 'create')) {
            throw HttpException::forbidden('You do not have permission to create knowledge articles.');
        }
        $errors = [];
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $a = new KnowledgeArticleDTO(
            Ids::new('kb'),
            $ctx->tenant->id,
            $this->sequences->nextKnowledgeNumber($ctx->tenant->id),
            $clean['title'],
            $clean['summary'],
            $clean['body'],
            $clean['category'],
            'draft',
            $clean['assetIds'],
            $clean['tags'],
            $ctx->user->id,
            null,
            null,
            null,
            [],
            $now,
            $now,
            $clean['audience']
        );
        $this->event($a, 'knowledge_created', $ctx, 'Knowledge draft created.');
        $this->articles->save($a);
        return $a;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): KnowledgeArticleDTO
    {
        $a = $this->findOrFail($ctx, $id);
        if (!$this->allows($ctx, 'manage', $a)) {
            throw HttpException::forbidden('You do not have permission to edit this article.');
        }
        if ($a->status === 'archived') {
            throw HttpException::conflict('Archived articles cannot be edited.', 'knowledge_not_editable');
        }
        $raw = array_merge($a->toArray(), $input);
        $errors = [];
        $clean = $this->validate($ctx, $raw, $a, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $a->title = $clean['title'];
        $a->summary = $clean['summary'];
        $a->body = $clean['body'];
        $a->category = $clean['category'];
        $a->audience = $clean['audience'];
        $a->assetIds = $clean['assetIds'];
        $a->tags = $clean['tags'];
        $a->updatedAt = Dates::now();
        $this->event($a, 'knowledge_updated', $ctx, 'Knowledge article updated.');
        $this->articles->save($a);
        return $a;
    }

    public function action(AuthContextDTO $ctx, string $id, array $input): KnowledgeArticleDTO
    {
        $a = $this->findOrFail($ctx, $id);
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        $now = Dates::now();
        switch ($action) {
            case 'submit_review':
                if (!$this->allows($ctx, 'manage', $a)) {
                    throw HttpException::forbidden('You cannot submit this article for review.');
                }
                if (!in_array($a->status, ['draft', 'in_review'], true)) {
                    throw HttpException::conflict('Only drafts can be submitted for review.', 'knowledge_invalid_transition');
                }
                $a->status = 'in_review';
                $a->reviewerId = isset($input['reviewerId']) && is_string($input['reviewerId']) && $input['reviewerId'] !== '' ? $input['reviewerId'] : null;
                $this->event($a, 'knowledge_in_review', $ctx, 'Article submitted for review.');
                break;
            case 'publish':
                if (!$this->allows($ctx, 'publish_capability')) {
                    throw HttpException::forbidden('Only knowledge managers can publish articles.');
                }
                if (!in_array($a->status, ['draft', 'in_review'], true)) {
                    throw HttpException::conflict('Only draft or in-review articles can be published.', 'knowledge_invalid_transition');
                }
                $a->status = 'published';
                $a->publishedAt = $now;
                $a->archivedAt = null;
                $this->event($a, 'knowledge_published', $ctx, 'Article published.');
                break;
            case 'archive':
                if (!$this->allows($ctx, 'archive_capability')) {
                    throw HttpException::forbidden('Only knowledge managers can archive articles.');
                }
                if ($a->status === 'archived') {
                    throw HttpException::conflict('Article is already archived.', 'knowledge_invalid_transition');
                }
                $a->status = 'archived';
                $a->archivedAt = $now;
                $this->event($a, 'knowledge_archived', $ctx, 'Article archived.');
                break;
            case 'reopen':
                if (!$this->allows($ctx, 'manage', $a)) {
                    throw HttpException::forbidden('You cannot reopen this article.');
                }
                if ($a->status !== 'archived') {
                    throw HttpException::conflict('Only archived articles can be reopened.', 'knowledge_invalid_transition');
                }
                $a->status = 'draft';
                $a->archivedAt = null;
                $this->event($a, 'knowledge_reopened', $ctx, 'Article returned to draft.');
                break;
            default:
                throw HttpException::validation(['action' => 'Select a valid knowledge action.']);
        }
        $a->updatedAt = $now;
        $this->articles->save($a);
        return $a;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): KnowledgeArticleDTO
    {
        $a = $this->articles->find($ctx->tenant->id, $id);
        if ($a === null) {
            throw HttpException::notFound('Article not found.', 'knowledge_not_found');
        }
        return $a;
    }

    private function validate(AuthContextDTO $ctx, array $raw, ?KnowledgeArticleDTO $existing, array &$errors): array
    {
        $title = trim((string) ($raw['title'] ?? ''));
        $summary = trim((string) ($raw['summary'] ?? ''));
        $body = trim((string) ($raw['body'] ?? ''));
        if (mb_strlen($title) < 5 || mb_strlen($title) > 160) {
            $errors['title'] = 'Title must be between 5 and 160 characters.';
        }
        if (mb_strlen($body) < 20) {
            $errors['body'] = 'Body must be at least 20 characters.';
        }
        if (mb_strlen($summary) > 500) {
            $errors['summary'] = 'Summary must be 500 characters or fewer.';
        }
        $category = trim((string) ($raw['category'] ?? 'other'));
        if ($this->categories !== null
            ? !$this->categories->isValid($ctx->tenant->id, 'knowledge', $category)
            : !in_array($category, array_column($this->config->all()['knowledgeCategories'] ?? [], 'id'), true)) {
            $errors['category'] = 'Select a valid knowledge category.';
        }
        $audience = trim((string) ($raw['audience'] ?? 'internal'));
        if (!in_array($audience, ['internal', 'end_user'], true)) {
            $errors['audience'] = 'Select a valid knowledge audience.';
        }
        $assetIds = Input::stringList($raw['assetIds'] ?? []);
        foreach ($assetIds as $id) {
            if ($this->assets->find($ctx->tenant->id, $id) === null) {
                $errors['assetIds'] = 'One or more configuration items do not exist in this tenant.';
                break;
            }
        }
        $tags = [];
        $rawTags = $raw['tags'] ?? [];
        if (is_string($rawTags)) {
            $rawTags = preg_split('/[\s,]+/', $rawTags) ?? [];
        }
        foreach ((array) $rawTags as $t) {
            if (is_string($t) && trim($t) !== '') {
                $tags[] = mb_substr(trim($t), 0, 40);
            }
        }
        if ($tags === [] && $summary === '') {
            $tags = [];
        }
        return [
            'title' => $title,
            'summary' => $summary,
            'body' => $body,
            'category' => $category,
            'audience' => $audience,
            'assetIds' => $assetIds,
            'tags' => array_values(array_unique($tags)),
        ];
    }

    private function transform(AuthContextDTO $ctx, KnowledgeArticleDTO $a, bool $detail = false): array
    {
        $assets = [];
        foreach ($a->assetIds as $id) {
            $x = $this->assets->find($a->tenantId, $id);
            if ($x !== null) {
                $assets[] = ['id' => $x->id, 'ciNumber' => $x->ciNumber, 'name' => $x->name, 'type' => $x->type];
            }
        }
        $access = $this->authorization !== null
            ? $this->authorization->accessMap($ctx, 'knowledge_article', KnowledgePolicies::articleObject($a), KnowledgePolicies::ACCESS_OPERATIONS)
            : ['read' => $this->articleVisible($ctx, $a), 'manage' => $this->legacyCanManage($ctx, $a), 'update' => $this->legacyCanManage($ctx, $a) && $a->status !== 'archived', 'submit_review' => false, 'publish' => false, 'archive' => false, 'reopen' => false, 'upload_attachment' => false, 'delete_attachment' => false];
        $d = [
            'id' => $a->id,
            'reference' => $a->reference,
            'title' => $a->title,
            'summary' => $a->summary,
            'category' => $a->category,
            'status' => $a->status,
            'audience' => $a->audience,
            'assetIds' => $a->assetIds,
            'assets' => $assets,
            'tags' => $a->tags,
            'authorId' => $a->authorId,
            'publishedAt' => $a->publishedAt,
            'archivedAt' => $a->archivedAt,
            'createdAt' => $a->createdAt,
            'updatedAt' => $a->updatedAt,
            'access' => $access,
        ];
        if ($detail) {
            $d['body'] = $a->body;
            $d['events'] = array_map(fn ($e) => $e->toArray(), $a->events);
            $d['permissions'] = [
                'canEdit' => (bool) ($access['update'] ?? false),
                'canPublish' => (bool) ($access['publish'] ?? false),
            ];
        }
        return $d;
    }

    private function event(KnowledgeArticleDTO $a, string $type, AuthContextDTO $ctx, string $msg): void
    {
        $a->events[] = new TimelineEventDTO(
            Ids::new('evt'),
            $type,
            Dates::now(),
            $ctx->user->id,
            $ctx->user->name,
            TimelineEventDTO::VISIBILITY_INTERNAL,
            $msg,
            []
        );
    }
}
