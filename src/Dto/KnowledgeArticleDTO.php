<?php
declare(strict_types=1);
namespace TinyTickets\Dto;
final class KnowledgeArticleDTO
{
    /** @param string[] $assetIds @param string[] $tags @param TimelineEventDTO[] $events */
    public function __construct(
        public string $id, public string $tenantId, public string $reference,
        public string $title, public string $summary, public string $body,
        public string $category, public string $status, public array $assetIds,
        public array $tags, public string $authorId, public ?string $reviewerId,
        public ?string $publishedAt, public ?string $archivedAt, public array $events,
        public string $createdAt, public string $updatedAt,
        public string $audience = 'internal',
        public ?string $ownerId = null,
        public int $reviewIntervalDays = 90,
        public ?string $reviewDueAt = null,
        public ?string $lastReviewedAt = null,
    ) {}

    public static function fromArray(array $d): self
    {
        $ev = [];
        foreach (($d['events'] ?? []) as $e) {
            if (is_array($e)) {
                $ev[] = TimelineEventDTO::fromArray($e);
            }
        }
        $n = static fn ($k) => isset($d[$k]) && $d[$k] !== '' ? (string) $d[$k] : null;
        $l = static function ($raw): array {
            $o = [];
            foreach (($raw ?? []) as $v) {
                if (is_string($v) && $v !== '' && !in_array($v, $o, true)) {
                    $o[] = $v;
                }
            }
            return $o;
        };
        $audience = ($d['audience'] ?? '') === 'end_user' ? 'end_user' : 'internal';
        $interval = array_key_exists('reviewIntervalDays', $d) ? (int) $d['reviewIntervalDays'] : 90;
        if ($interval < 0 || $interval > 3650) {
            $interval = 90;
        }
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['reference'] ?? ''),
            (string) ($d['title'] ?? ''),
            (string) ($d['summary'] ?? ''),
            (string) ($d['body'] ?? ''),
            (string) ($d['category'] ?? 'other'),
            (string) ($d['status'] ?? 'draft'),
            $l($d['assetIds'] ?? []),
            $l($d['tags'] ?? []),
            (string) ($d['authorId'] ?? ''),
            $n('reviewerId'),
            $n('publishedAt'),
            $n('archivedAt'),
            $ev,
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
            $audience,
            $n('ownerId'),
            $interval,
            $n('reviewDueAt'),
            $n('lastReviewedAt'),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'reference' => $this->reference,
            'title' => $this->title,
            'summary' => $this->summary,
            'body' => $this->body,
            'category' => $this->category,
            'status' => $this->status,
            'audience' => $this->audience,
            'assetIds' => array_values($this->assetIds),
            'tags' => array_values($this->tags),
            'authorId' => $this->authorId,
            'reviewerId' => $this->reviewerId,
            'ownerId' => $this->ownerId,
            'reviewIntervalDays' => $this->reviewIntervalDays,
            'reviewDueAt' => $this->reviewDueAt,
            'lastReviewedAt' => $this->lastReviewedAt,
            'publishedAt' => $this->publishedAt,
            'archivedAt' => $this->archivedAt,
            'events' => array_map(fn ($e) => $e->toArray(), $this->events),
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
