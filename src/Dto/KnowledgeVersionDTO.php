<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

final class KnowledgeVersionDTO
{
    /** @param string[] $assetIds @param string[] $tags */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $articleId,
        public int $version,
        public string $title,
        public string $summary,
        public string $body,
        public string $category,
        public string $audience,
        public array $assetIds,
        public array $tags,
        public ?string $ownerId,
        public int $reviewIntervalDays,
        public ?string $reviewDueAt,
        public string $status,
        public string $source,
        public ?string $note,
        public ?string $createdById,
        public string $createdAt,
    ) {}

    public static function fromArticle(
        string $id,
        KnowledgeArticleDTO $article,
        int $version,
        string $source,
        ?string $createdById,
        string $createdAt,
        ?string $note = null,
    ): self {
        return new self(
            $id,
            $article->tenantId,
            $article->id,
            $version,
            $article->title,
            $article->summary,
            $article->body,
            $article->category,
            $article->audience,
            array_values($article->assetIds),
            array_values($article->tags),
            $article->ownerId,
            $article->reviewIntervalDays,
            $article->reviewDueAt,
            $article->status,
            $source,
            $note,
            $createdById,
            $createdAt,
        );
    }

    public static function fromArray(array $d): self
    {
        $l = static function ($raw): array {
            $out = [];
            foreach (($raw ?? []) as $v) {
                if (is_string($v) && $v !== '' && !in_array($v, $out, true)) {
                    $out[] = $v;
                }
            }
            return $out;
        };
        $n = static fn (string $k): ?string => isset($d[$k]) && is_string($d[$k]) && $d[$k] !== '' ? $d[$k] : null;
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['articleId'] ?? ''),
            max(1, (int) ($d['version'] ?? 1)),
            (string) ($d['title'] ?? ''),
            (string) ($d['summary'] ?? ''),
            (string) ($d['body'] ?? ''),
            (string) ($d['category'] ?? 'other'),
            ($d['audience'] ?? '') === 'end_user' ? 'end_user' : 'internal',
            $l($d['assetIds'] ?? []),
            $l($d['tags'] ?? []),
            $n('ownerId'),
            max(0, min(3650, (int) ($d['reviewIntervalDays'] ?? 90))),
            $n('reviewDueAt'),
            (string) ($d['status'] ?? 'draft'),
            (string) ($d['source'] ?? 'update'),
            $n('note'),
            $n('createdById'),
            (string) ($d['createdAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'articleId' => $this->articleId,
            'version' => $this->version,
            'title' => $this->title,
            'summary' => $this->summary,
            'body' => $this->body,
            'category' => $this->category,
            'audience' => $this->audience,
            'assetIds' => array_values($this->assetIds),
            'tags' => array_values($this->tags),
            'ownerId' => $this->ownerId,
            'reviewIntervalDays' => $this->reviewIntervalDays,
            'reviewDueAt' => $this->reviewDueAt,
            'status' => $this->status,
            'source' => $this->source,
            'note' => $this->note,
            'createdById' => $this->createdById,
            'createdAt' => $this->createdAt,
        ];
    }
}
