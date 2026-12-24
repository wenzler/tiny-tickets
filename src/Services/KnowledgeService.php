<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\KnowledgeFeedbackRepositoryInterface;
use TinyTickets\Contracts\KnowledgeRepositoryInterface;
use TinyTickets\Contracts\KnowledgeSearchProviderInterface;
use TinyTickets\Contracts\KnowledgeVersionRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\KnowledgeFeedbackDTO;
use TinyTickets\Dto\KnowledgeVersionDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

final class KnowledgeService
{
    private const FEEDBACK_TOKEN_TTL_SECONDS = 30 * 24 * 3600;
    private const COMMENTS_MAX = 1000;

    public function __construct(
        private readonly KnowledgeRepositoryInterface $articles,
        private readonly SequenceRepositoryInterface $sequences,
        private readonly AssetRepositoryInterface $assets,
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
        private readonly ?CategoryService $categories = null,
        private readonly AuthorizationService $authorization,
        private readonly ?AppEventService $events = null,
        private readonly ?KnowledgeFeedbackRepositoryInterface $feedback = null,
        private readonly ?KnowledgeVersionRepositoryInterface $versions = null,
        private readonly ?TicketRepositoryInterface $tickets = null,
        private readonly ?KnowledgeSearchProviderInterface $search = null,
    ) {}

    private function allows(AuthContextDTO $ctx, string $operation, ?KnowledgeArticleDTO $article = null): bool
    {
        return $this->authorization->can(
            $ctx,
            'knowledge_article',
            $operation,
            $article !== null ? KnowledgePolicies::articleObject($article) : null
        );
    }

    private function articleVisible(AuthContextDTO $ctx, KnowledgeArticleDTO $article): bool
    {
        return $this->authorization->isVisible($ctx, 'knowledge_article', KnowledgePolicies::articleObject($article), 'read');
    }

    private function searchProvider(): KnowledgeSearchProviderInterface
    {
        return $this->search ?? new LocalKnowledgeSearchProvider();
    }

    /** @return array{state:string,overdue:bool,dueSoon:bool,daysUntilDue:?int} */
    public static function reviewStateFor(KnowledgeArticleDTO $article, ?string $now = null, int $dueSoonDays = 14): array
    {
        if ($article->status !== 'published' || $article->reviewDueAt === null) {
            return ['state' => 'none', 'overdue' => false, 'dueSoon' => false, 'daysUntilDue' => null];
        }
        $now ??= Dates::now();
        $ms = Dates::diffMs($now, $article->reviewDueAt);
        $overdue = $ms < 0;
        $dueSoon = !$overdue && $ms <= max(0, $dueSoonDays) * 86400000;
        return [
            'state' => $overdue ? 'overdue' : ($dueSoon ? 'due_soon' : 'ok'),
            'overdue' => $overdue,
            'dueSoon' => $dueSoon,
            'daysUntilDue' => (int) floor($ms / 86400000),
        ];
    }

    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        if (!$this->allows($ctx, 'read')) {
            throw HttpException::forbidden('You do not have permission to view knowledge articles.');
        }
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $status = trim((string) ($params['status'] ?? ''));
        $category = trim((string) ($params['category'] ?? ''));
        $audience = trim((string) ($params['audience'] ?? ''));
        $tag = mb_strtolower(trim((string) ($params['tag'] ?? '')));
        $assetId = trim((string) ($params['assetId'] ?? ''));
        $reviewFilter = trim((string) ($params['reviewStatus'] ?? ''));
        $mine = in_array((string) ($params['mine'] ?? ''), ['1', 'me', 'true'], true);
        $now = Dates::now();
        $feedbackRows = $this->feedback?->forTenant($ctx->tenant->id) ?? [];
        $feedbackByArticle = [];
        foreach ($feedbackRows as $row) {
            $feedbackByArticle[$row->articleId][] = $row;
        }
        $linkedCounts = $this->linkedIncidentCounts($ctx->tenant->id);
        $versionCounts = [];
        if ($this->versions !== null) {
            foreach ($this->versions->forTenant($ctx->tenant->id) as $version) {
                $versionCounts[$version->articleId] = ($versionCounts[$version->articleId] ?? 0) + 1;
            }
        }

        $visible = [];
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
            if ($tag !== '' && !in_array($tag, array_map('mb_strtolower', $a->tags), true)) {
                continue;
            }
            if ($assetId !== '' && !in_array($assetId, $a->assetIds, true)) {
                continue;
            }
            if ($reviewFilter !== '') {
                $review = self::reviewStateFor($a, $now);
                if ($reviewFilter === 'due' && !($review['overdue'] || $review['dueSoon'])) {
                    continue;
                }
                if (in_array($reviewFilter, ['overdue', 'stale'], true) && !$review['overdue']) {
                    continue;
                }
                if ($reviewFilter === 'due_soon' && !$review['dueSoon']) {
                    continue;
                }
                if ($reviewFilter === 'ok' && $review['state'] !== 'ok') {
                    continue;
                }
                if ($reviewFilter === 'none' && $review['state'] !== 'none') {
                    continue;
                }
            }
            $visible[] = $a;
        }

        $rankedScores = [];
        if ($search !== '') {
            $ranked = $this->searchProvider()->rank($visible, ['query' => $search]);
            $rankedArticles = [];
            foreach ($ranked as $hit) {
                $id = $hit['article']->id;
                $rankedScores[$id] = $hit['score'];
                $rankedArticles[] = $hit['article'];
            }
            $visible = $rankedArticles;
        }

        $rows = [];
        foreach ($visible as $a) {
            $row = $this->transform(
                $ctx,
                $a,
                false,
                $feedbackByArticle[$a->id] ?? [],
                $linkedCounts[$a->id] ?? 0,
                $versionCounts[$a->id] ?? 0,
                $now
            );
            if (isset($rankedScores[$a->id])) {
                $row['relevanceScore'] = $rankedScores[$a->id];
            }
            $rows[] = $row;
        }
        if ($search === '') {
            usort($rows, static fn ($a, $b) => strcmp($b['updatedAt'], $a['updatedAt']));
        }
        $counts = ['total' => count($rows)];
        foreach (['draft', 'in_review', 'published', 'archived'] as $s) {
            $counts[$s] = count(array_filter($rows, static fn ($x) => $x['status'] === $s));
        }
        $counts['reviewDue'] = count(array_filter($rows, static fn ($x) => ($x['reviewOverdue'] ?? false) || ($x['reviewDueSoon'] ?? false)));
        $counts['staleReviews'] = count(array_filter($rows, static fn ($x) => (bool) ($x['reviewOverdue'] ?? false)));
        $counts['dueSoon'] = count(array_filter($rows, static fn ($x) => (bool) ($x['reviewDueSoon'] ?? false)));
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
        $feedbackRows = $this->feedback?->forArticle($ctx->tenant->id, $a->id) ?? [];
        $linked = $this->linkedIncidentCounts($ctx->tenant->id)[$a->id] ?? 0;
        $versionCount = $this->versions !== null ? count($this->versions->forArticle($ctx->tenant->id, $a->id)) : 0;
        return $this->transform($ctx, $a, true, $feedbackRows, $linked, $versionCount);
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
            $clean['audience'],
            $clean['ownerId'],
            $clean['reviewIntervalDays'],
            null,
            null,
        );
        $this->event($a, 'knowledge_created', $ctx, 'Knowledge draft created.');
        $this->articles->save($a);
        $this->snapshotVersion($a, 'created', $ctx);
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
        $reviewIntervalChanged = $a->reviewIntervalDays !== $clean['reviewIntervalDays'];
        $a->title = $clean['title'];
        $a->summary = $clean['summary'];
        $a->body = $clean['body'];
        $a->category = $clean['category'];
        $a->audience = $clean['audience'];
        $a->assetIds = $clean['assetIds'];
        $a->tags = $clean['tags'];
        $a->ownerId = $clean['ownerId'];
        $a->reviewIntervalDays = $clean['reviewIntervalDays'];
        $now = Dates::now();
        if ($a->status === 'published' && ($reviewIntervalChanged || $a->reviewDueAt === null)) {
            $base = $a->lastReviewedAt ?? $a->publishedAt ?? $now;
            $a->reviewDueAt = $this->computeReviewDue($a->reviewIntervalDays, $base);
        }
        $a->updatedAt = $now;
        $this->event($a, 'knowledge_updated', $ctx, 'Knowledge article updated.');
        $this->articles->save($a);
        $this->snapshotVersion($a, 'update', $ctx);
        return $a;
    }

    public function action(AuthContextDTO $ctx, string $id, array $input): KnowledgeArticleDTO
    {
        $a = $this->findOrFail($ctx, $id);
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        $now = Dates::now();
        $snapshotSource = null;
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
                $a->reviewDueAt = $this->computeReviewDue($a->reviewIntervalDays, $now);
                $this->event($a, 'knowledge_published', $ctx, 'Article published.');
                $snapshotSource = 'published';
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
            case 'mark_reviewed':
                if (!$this->allows($ctx, 'mark_reviewed', $a)) {
                    throw HttpException::forbidden('You do not have permission to mark this article reviewed.');
                }
                if ($a->status === 'archived') {
                    throw HttpException::conflict('Archived articles cannot be marked reviewed.', 'knowledge_not_editable');
                }
                $a->lastReviewedAt = $now;
                $a->reviewDueAt = $this->computeReviewDue($a->reviewIntervalDays, $now);
                $this->event($a, 'knowledge_reviewed', $ctx, 'Article review recorded.');
                break;
            default:
                throw HttpException::validation(['action' => 'Select a valid knowledge action.']);
        }
        $a->updatedAt = $now;
        $this->articles->save($a);
        if ($snapshotSource !== null) {
            $this->snapshotVersion($a, $snapshotSource, $ctx);
        }
        if ($action === 'publish') {
            $this->events?->emit($ctx, 'tiny_tickets', 'knowledge.published', [
                'knowledgeArticleId' => $a->id,
                'reference' => $a->reference,
                'title' => $a->title,
                'status' => $a->status,
                'category' => $a->category,
                'audience' => $a->audience,
            ], 'knowledge.published:' . $a->id . ':' . $a->updatedAt);
        }
        return $a;
    }

    /** @return array<string, mixed> */
    public function versions(AuthContextDTO $ctx, string $id): array
    {
        $a = $this->findOrFail($ctx, $id);
        if (!$this->allows($ctx, 'view_versions', $a)) {
            throw HttpException::forbidden('You do not have permission to view article versions.');
        }
        $rows = $this->versions?->forArticle($ctx->tenant->id, $a->id) ?? [];
        return ['items' => array_map(static fn (KnowledgeVersionDTO $v): array => $v->toArray(), $rows), 'total' => count($rows)];
    }

    public function restoreVersion(AuthContextDTO $ctx, string $id, int $versionNumber): KnowledgeArticleDTO
    {
        $a = $this->findOrFail($ctx, $id);
        if (!$this->allows($ctx, 'restore_version', $a)) {
            throw HttpException::forbidden('You do not have permission to restore article versions.');
        }
        $snapshot = $this->versions?->find($ctx->tenant->id, $a->id, $versionNumber);
        if ($snapshot === null) {
            throw HttpException::notFound('Article version not found.', 'knowledge_version_not_found');
        }
        $a->title = $snapshot->title;
        $a->summary = $snapshot->summary;
        $a->body = $snapshot->body;
        $a->category = $snapshot->category;
        $a->audience = $snapshot->audience;
        $a->assetIds = $snapshot->assetIds;
        $a->tags = $snapshot->tags;
        $a->ownerId = $snapshot->ownerId ?? $a->ownerId;
        $a->reviewIntervalDays = $snapshot->reviewIntervalDays;
        $a->status = 'draft';
        $a->reviewerId = null;
        $a->publishedAt = null;
        $a->archivedAt = null;
        $a->reviewDueAt = null;
        $a->lastReviewedAt = null;
        $now = Dates::now();
        $a->updatedAt = $now;
        $this->event($a, 'knowledge_restored', $ctx, sprintf('Article restored from version %d as a new draft.', $versionNumber));
        $this->articles->save($a);
        $this->snapshotVersion($a, 'restored', $ctx, 'Restored from version ' . $versionNumber);
        return $a;
    }

    /** @return array<string, mixed> */
    public function submitFeedback(AuthContextDTO $ctx, string $id, array $input): array
    {
        $a = $this->findOrFail($ctx, $id);
        if (!$this->allows($ctx, 'feedback', $a) || !$this->articleVisible($ctx, $a)) {
            throw HttpException::forbidden('You do not have permission to give feedback on this article.');
        }
        if ($a->status !== 'published') {
            throw HttpException::conflict('Only published articles can receive feedback.', 'knowledge_not_published');
        }
        $clean = $this->validateFeedbackInput($input);
        if ($this->feedback !== null) {
            foreach ($this->feedback->forArticle($ctx->tenant->id, $a->id) as $existing) {
                if ($existing->submittedById !== null && $existing->submittedById === $ctx->user->id) {
                    throw HttpException::conflict('You have already submitted feedback for this article.', 'knowledge_feedback_exists');
                }
            }
        }
        $staff = $ctx->can('app:tiny_tickets:knowledge.viewAll') || $ctx->can('app:tiny_tickets:knowledge.manage')
            || $ctx->can('app:tiny_tickets:knowledge.create') || $ctx->can('app:tiny_tickets:knowledge.publish');
        $entry = new KnowledgeFeedbackDTO(
            Ids::new('kbf'),
            $ctx->tenant->id,
            $a->id,
            $staff ? 'staff' : 'requester',
            $clean['helpful'],
            $clean['comment'],
            $ctx->user->id,
            $ctx->user->name,
            $ctx->user->primaryRole(),
            null,
            Dates::now(),
        );
        $this->feedback?->save($entry);
        return [
            'submitted' => true,
            'helpful' => $entry->helpful,
            'summary' => $this->feedbackSummary($this->feedback?->forArticle($ctx->tenant->id, $a->id) ?? []),
        ];
    }

    /** @return array<string, mixed> */
    public function feedbackSummaryForArticle(AuthContextDTO $ctx, string $id): array
    {
        $a = $this->findOrFail($ctx, $id);
        if (!$this->allows($ctx, 'feedback', $a) || !$this->articleVisible($ctx, $a)) {
            throw HttpException::forbidden('You do not have permission to view article feedback.');
        }
        $rows = $this->feedback?->forArticle($ctx->tenant->id, $a->id) ?? [];
        $includeComments = $ctx->can('app:tiny_tickets:knowledge.viewAll') || $ctx->can('app:tiny_tickets:knowledge.manage');
        return $this->feedbackSummary($rows, $includeComments);
    }

    /** @return array<string, mixed> */
    public function publicFeedbackView(string $token): array
    {
        [$article, $tokenHash] = $this->resolveFeedbackToken($token);
        $rows = $this->feedback?->forArticle($article->tenantId, $article->id) ?? [];
        $already = false;
        foreach ($rows as $row) {
            if ($row->tokenHash !== null && hash_equals($row->tokenHash, $tokenHash)) {
                $already = true;
                break;
            }
        }
        return [
            'reference' => $article->reference,
            'title' => $article->title,
            'summary' => $article->summary,
            'body' => $article->body,
            'category' => $article->category,
            'tags' => $article->tags,
            'alreadySubmitted' => $already,
            'feedbackSummary' => $this->feedbackSummary($rows),
        ];
    }

    /** @return array<string, mixed> */
    public function submitPublicFeedback(string $token, array $input): array
    {
        [$article, $tokenHash] = $this->resolveFeedbackToken($token);
        $clean = $this->validateFeedbackInput($input);
        $rows = $this->feedback?->forArticle($article->tenantId, $article->id) ?? [];
        foreach ($rows as $existing) {
            if ($existing->tokenHash !== null && hash_equals($existing->tokenHash, $tokenHash)) {
                throw HttpException::conflict('Feedback has already been submitted for this link.', 'knowledge_feedback_exists');
            }
        }
        $entry = new KnowledgeFeedbackDTO(
            Ids::new('kbf'),
            $article->tenantId,
            $article->id,
            'public_token',
            $clean['helpful'],
            $clean['comment'],
            null,
            null,
            null,
            $tokenHash,
            Dates::now(),
        );
        $this->feedback?->save($entry);
        $rows[] = $entry;
        return [
            'submitted' => true,
            'helpful' => $entry->helpful,
            'feedbackSummary' => $this->feedbackSummary($rows),
        ];
    }

    /** @return array{items:array<int,array<string,mixed>>} */
    public function suggestions(AuthContextDTO $ctx, array $params = []): array
    {
        if (!$this->allows($ctx, 'read')) {
            throw HttpException::forbidden('You do not have permission to view knowledge suggestions.');
        }
        $criteria = [
            'query' => trim((string) ($params['query'] ?? '')),
            'title' => trim((string) ($params['title'] ?? '')),
            'description' => trim((string) ($params['description'] ?? '')),
            'category' => trim((string) ($params['category'] ?? '')),
            'subcategory' => trim((string) ($params['subcategory'] ?? '')),
            'assetIds' => Input::stringList($params['assetIds'] ?? []),
            'tags' => Input::stringList($params['tags'] ?? []),
            'limit' => max(1, min(20, (int) ($params['limit'] ?? 5))),
        ];
        $ticketId = trim((string) ($params['ticketId'] ?? ''));
        if ($ticketId !== '') {
            $ticket = $this->tickets?->find($ctx->tenant->id, $ticketId);
            if ($ticket === null || !$this->authorization->can($ctx, 'incident', 'read', IncidentPolicies::ticketObject($ticket))) {
                throw HttpException::notFound('Incident not found.', 'ticket_not_found');
            }
            $criteria['title'] = $ticket->title;
            $criteria['description'] = $ticket->description;
            $criteria['category'] = $ticket->category;
            $criteria['subcategory'] = (string) ($ticket->subcategory ?? '');
            $criteria['assetIds'] = array_values(array_unique(array_merge($criteria['assetIds'], $ticket->assetIds)));
        }
        $candidates = array_values(array_filter(
            $this->articles->forTenant($ctx->tenant->id),
            fn (KnowledgeArticleDTO $a): bool => $a->status === 'published' && $a->archivedAt === null && $this->articleVisible($ctx, $a)
        ));
        $ranked = $this->searchProvider()->rank($candidates, $criteria);
        $feedbackRows = $this->feedback?->forTenant($ctx->tenant->id) ?? [];
        $feedbackByArticle = [];
        foreach ($feedbackRows as $row) {
            $feedbackByArticle[$row->articleId][] = $row;
        }
        $linkedCounts = $this->linkedIncidentCounts($ctx->tenant->id);
        $items = [];
        foreach ($ranked as $hit) {
            $row = $this->transform(
                $ctx,
                $hit['article'],
                false,
                $feedbackByArticle[$hit['article']->id] ?? [],
                $linkedCounts[$hit['article']->id] ?? 0,
                0
            );
            $row['relevanceScore'] = $hit['score'];
            $row['matchedOn'] = $hit['matched'];
            $items[] = $row;
        }
        return ['items' => $items];
    }

    /** @return array{tenantId:string,dueSoonDays:int,counts:array<string,int>,items:array<int,array<string,mixed>>} */
    public function reviewForTenant(string $tenantId, int $dueSoonDays = 14): array
    {
        $dueSoonDays = max(1, min(365, $dueSoonDays));
        $now = Dates::now();
        $counts = ['total' => 0, 'published' => 0, 'overdue' => 0, 'dueSoon' => 0, 'unscheduled' => 0, 'ok' => 0];
        $items = [];
        foreach ($this->articles->forTenant($tenantId) as $a) {
            $counts['total']++;
            if ($a->status === 'published') {
                $counts['published']++;
            }
            $state = self::reviewStateFor($a, $now, $dueSoonDays);
            if ($a->status === 'published' && $state['state'] === 'none') {
                $counts['unscheduled']++;
            } elseif ($state['overdue']) {
                $counts['overdue']++;
            } elseif ($state['dueSoon']) {
                $counts['dueSoon']++;
            } elseif ($state['state'] === 'ok') {
                $counts['ok']++;
            }
            if ($a->status !== 'published' || $state['state'] === 'none') {
                continue;
            }
            if (!$state['overdue'] && !$state['dueSoon']) {
                continue;
            }
            $items[] = [
                'id' => $a->id,
                'reference' => $a->reference,
                'title' => $a->title,
                'category' => $a->category,
                'audience' => $a->audience,
                'status' => $a->status,
                'ownerId' => $a->ownerId,
                'reviewDueAt' => $a->reviewDueAt,
                'lastReviewedAt' => $a->lastReviewedAt,
                'reviewState' => $state['state'],
                'daysUntilDue' => $state['daysUntilDue'],
            ];
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) $a['reviewDueAt'], (string) $b['reviewDueAt']));
        return ['tenantId' => $tenantId, 'dueSoonDays' => $dueSoonDays, 'counts' => $counts, 'items' => $items];
    }

    /** @return array{total:int,helpful:int,notHelpful:int,helpfulPercent:?float,comments:int} */
    public function feedbackStatsForTenant(string $tenantId): array
    {
        return $this->feedbackSummary($this->feedback?->forTenant($tenantId) ?? []);
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): KnowledgeArticleDTO
    {
        $a = $this->articles->find($ctx->tenant->id, $id);
        if ($a === null) {
            throw HttpException::notFound('Article not found.', 'knowledge_not_found');
        }
        return $a;
    }

    /** @return array<string,mixed> */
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
        $ownerId = trim((string) ($raw['ownerId'] ?? ''));
        if ($ownerId === '') {
            $ownerId = $existing?->ownerId ?? $ctx->user->id;
        }
        $owner = $this->users->findById($ownerId);
        $ownerAllowed = $owner !== null && $owner->active && (
            $owner->tenantId === $ctx->tenant->id
            || ($ctx->isMasterAdmin() && $owner->id === $ctx->user->id)
        );
        if (!$ownerAllowed) {
            $errors['ownerId'] = 'Select an active article owner from this tenant.';
        }
        $rawInterval = $raw['reviewIntervalDays'] ?? 90;
        if ($rawInterval === '' || $rawInterval === null) {
            $rawInterval = 90;
        }
        if (!is_numeric($rawInterval) || (int) $rawInterval < 0 || (int) $rawInterval > 3650) {
            $errors['reviewIntervalDays'] = 'Enter a review cadence between 0 and 3650 days.';
            $reviewIntervalDays = 90;
        } else {
            $reviewIntervalDays = (int) $rawInterval;
        }
        return [
            'title' => $title,
            'summary' => $summary,
            'body' => $body,
            'category' => $category,
            'audience' => $audience,
            'assetIds' => $assetIds,
            'tags' => array_values(array_unique($tags)),
            'ownerId' => $ownerId,
            'reviewIntervalDays' => $reviewIntervalDays,
        ];
    }

    /** @return array{helpful:bool,comment:?string} */
    private function validateFeedbackInput(array $input): array
    {
        $errors = [];
        if (!array_key_exists('helpful', $input)) {
            $errors['helpful'] = 'Select whether this article was helpful.';
            $helpful = false;
        } else {
            $raw = $input['helpful'];
            if (!is_bool($raw) && !in_array($raw, [0, 1, '0', '1', 'true', 'false'], true)) {
                $errors['helpful'] = 'Select whether this article was helpful.';
            }
            $helpful = Input::bool($raw, false);
        }
        $comment = null;
        if (array_key_exists('comment', $input) && $input['comment'] !== null) {
            if (!is_string($input['comment'])) {
                $errors['comment'] = 'Enter a valid comment.';
            } else {
                $trimmed = trim($input['comment']);
                if (mb_strlen($trimmed) > self::COMMENTS_MAX) {
                    $errors['comment'] = 'Feedback comment must be ' . self::COMMENTS_MAX . ' characters or fewer.';
                }
                $comment = $trimmed !== '' ? $trimmed : null;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return ['helpful' => $helpful, 'comment' => $comment];
    }

    private function computeReviewDue(int $intervalDays, string $baseAt): ?string
    {
        return $intervalDays > 0 ? Dates::addDays($baseAt, $intervalDays) : null;
    }

    private function snapshotVersion(KnowledgeArticleDTO $a, string $source, AuthContextDTO $ctx, ?string $note = null): void
    {
        if ($this->versions === null) {
            return;
        }
        $version = new KnowledgeVersionDTO(
            Ids::new('kbv'),
            $a->tenantId,
            $a->id,
            $this->versions->nextVersion($a->tenantId, $a->id),
            $a->title,
            $a->summary,
            $a->body,
            $a->category,
            $a->audience,
            array_values($a->assetIds),
            array_values($a->tags),
            $a->ownerId,
            $a->reviewIntervalDays,
            $a->reviewDueAt,
            $a->status,
            $source,
            $note,
            $ctx->user->id,
            Dates::now(),
        );
        $this->versions->save($version);
    }

    private function feedbackTokenFor(KnowledgeArticleDTO $a, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + self::FEEDBACK_TOKEN_TTL_SECONDS;
        $nonce = bin2hex(random_bytes(8));
        $payload = self::base64UrlEncode(implode('|', [$a->tenantId, $a->id, (string) $expiresAt, $nonce]));
        $signature = hash_hmac('sha256', $payload, $this->users->appSecret());
        return $payload . '.' . $signature;
    }

    /** @return array{0:KnowledgeArticleDTO,1:string} */
    private function resolveFeedbackToken(string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw HttpException::notFound('This knowledge feedback link is invalid or has expired.', 'invalid_knowledge_feedback_token');
        }
        [$payload, $signature] = $parts;
        try {
            $expected = hash_hmac('sha256', $payload, $this->users->appSecret());
        } catch (\Throwable) {
            throw HttpException::notFound('This knowledge feedback link is invalid or has expired.', 'invalid_knowledge_feedback_token');
        }
        if (!hash_equals($expected, $signature)) {
            throw HttpException::notFound('This knowledge feedback link is invalid or has expired.', 'invalid_knowledge_feedback_token');
        }
        $segments = explode('|', self::base64UrlDecode($payload));
        if (count($segments) !== 4 || $segments[0] === '' || $segments[1] === '' || !ctype_digit($segments[2])) {
            throw HttpException::notFound('This knowledge feedback link is invalid or has expired.', 'invalid_knowledge_feedback_token');
        }
        if ((int) $segments[2] < time()) {
            throw new HttpException(410, 'knowledge_feedback_expired', 'This knowledge feedback link has expired.');
        }
        $article = $this->articles->find($segments[0], $segments[1]);
        if ($article === null || $article->status !== 'published' || $article->archivedAt !== null || $article->audience !== 'end_user') {
            throw HttpException::notFound('This knowledge feedback link is invalid or has expired.', 'invalid_knowledge_feedback_token');
        }
        return [$article, hash('sha256', trim($token))];
    }

    /** @param KnowledgeFeedbackDTO[] $rows @return array<string,mixed> */
    private function feedbackSummary(array $rows, bool $includeComments = false): array
    {
        $total = count($rows);
        $helpful = 0;
        $commentCount = 0;
        $comments = [];
        foreach ($rows as $row) {
            if ($row->helpful) {
                $helpful++;
            }
            if ($row->comment !== null && $row->comment !== '') {
                $commentCount++;
                if ($includeComments) {
                    $comments[] = [
                        'id' => $row->id,
                        'helpful' => $row->helpful,
                        'comment' => $row->comment,
                        'submittedByName' => $row->submittedByName,
                        'submitterRole' => $row->submitterRole,
                        'source' => $row->source,
                        'createdAt' => $row->createdAt,
                    ];
                }
            }
        }
        usort($comments, static fn (array $a, array $b): int => strcmp($b['createdAt'], $a['createdAt']));
        $summary = [
            'total' => $total,
            'helpful' => $helpful,
            'notHelpful' => $total - $helpful,
            'helpfulPercent' => $total > 0 ? round(($helpful / $total) * 100, 1) : null,
            'comments' => $includeComments ? array_slice($comments, 0, 20) : $commentCount,
        ];
        return $summary;
    }

    /** @return array<string,int> */
    private function linkedIncidentCounts(string $tenantId): array
    {
        if ($this->tickets === null) {
            return [];
        }
        $counts = [];
        $result = $this->tickets->search(new TicketFilterDTO(tenantId: $tenantId, scope: 'all', archiveScope: 'include'), 0, 1_000_000);
        foreach ($result->items as $ticket) {
            foreach (array_unique($ticket->knowledgeArticleIds) as $articleId) {
                $counts[$articleId] = ($counts[$articleId] ?? 0) + 1;
            }
        }
        return $counts;
    }

    /** @param KnowledgeFeedbackDTO[]|null $feedbackRows */
    private function transform(AuthContextDTO $ctx, KnowledgeArticleDTO $a, bool $detail = false, ?array $feedbackRows = null, ?int $linkedCount = null, ?int $versionCount = null, ?string $now = null): array
    {
        $assets = [];
        foreach ($a->assetIds as $id) {
            $x = $this->assets->find($a->tenantId, $id);
            if ($x !== null) {
                $assets[] = ['id' => $x->id, 'ciNumber' => $x->ciNumber, 'name' => $x->name, 'type' => $x->type];
            }
        }
        $feedbackRows ??= $this->feedback?->forArticle($a->tenantId, $a->id) ?? [];
        $includeComments = $detail && ($ctx->can('app:tiny_tickets:knowledge.viewAll') || $ctx->can('app:tiny_tickets:knowledge.manage'));
        $linkedCount ??= $this->linkedIncidentCounts($a->tenantId)[$a->id] ?? 0;
        $versionCount ??= $this->versions !== null ? count($this->versions->forArticle($a->tenantId, $a->id)) : 0;
        $review = self::reviewStateFor($a, $now);
        $ownerName = null;
        if ($a->ownerId !== null) {
            $owner = $this->users->findById($a->ownerId);
            if ($owner !== null && $owner->tenantId === $a->tenantId) {
                $ownerName = $owner->name;
            }
        }
        $access = $this->authorization->accessMap($ctx, 'knowledge_article', KnowledgePolicies::articleObject($a), KnowledgePolicies::ACCESS_OPERATIONS);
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
            'ownerId' => $a->ownerId,
            'ownerName' => $ownerName,
            'reviewIntervalDays' => $a->reviewIntervalDays,
            'reviewDueAt' => $a->reviewDueAt,
            'lastReviewedAt' => $a->lastReviewedAt,
            'reviewState' => $review['state'],
            'reviewOverdue' => $review['overdue'],
            'reviewDueSoon' => $review['dueSoon'],
            'daysUntilDue' => $review['daysUntilDue'],
            'feedbackSummary' => $this->feedbackSummary($feedbackRows, $includeComments),
            'linkedIncidentCount' => $linkedCount,
            'versionCount' => $versionCount,
            'publishedAt' => $a->publishedAt,
            'archivedAt' => $a->archivedAt,
            'createdAt' => $a->createdAt,
            'updatedAt' => $a->updatedAt,
            'access' => $access,
        ];
        if ($detail) {
            $d['body'] = $a->body;
            $d['events'] = array_map(fn ($e) => $e->toArray(), $a->events);
            if ($a->status === 'published' && $a->audience === 'end_user' && $a->archivedAt === null) {
                try {
                    $d['feedbackToken'] = $this->feedbackTokenFor($a);
                } catch (\Throwable) {
                    $d['feedbackToken'] = null;
                }
            }
        }
        return $d;
    }

    private function event(KnowledgeArticleDTO $a, string $type, AuthContextDTO $ctx, string $msg, array $meta = []): void
    {
        $a->events[] = new TimelineEventDTO(
            Ids::new('evt'),
            $type,
            Dates::now(),
            $ctx->user->id,
            $ctx->user->name,
            TimelineEventDTO::VISIBILITY_INTERNAL,
            $msg,
            $meta
        );
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $padded = str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
