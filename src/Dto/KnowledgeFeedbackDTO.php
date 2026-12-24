<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

final class KnowledgeFeedbackDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $articleId,
        public string $source,
        public bool $helpful,
        public ?string $comment,
        public ?string $submittedById,
        public ?string $submittedByName,
        public ?string $submitterRole,
        public ?string $tokenHash,
        public string $createdAt,
    ) {}

    public static function fromArray(array $d): self
    {
        $n = static fn (string $k): ?string => isset($d[$k]) && is_string($d[$k]) && $d[$k] !== '' ? $d[$k] : null;
        $source = (string) ($d['source'] ?? 'staff');
        if (!in_array($source, ['staff', 'requester', 'public_token'], true)) {
            $source = 'staff';
        }
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['articleId'] ?? ''),
            $source,
            (bool) ($d['helpful'] ?? false),
            $n('comment'),
            $n('submittedById'),
            $n('submittedByName'),
            $n('submitterRole'),
            $n('tokenHash'),
            (string) ($d['createdAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'articleId' => $this->articleId,
            'source' => $this->source,
            'helpful' => $this->helpful,
            'comment' => $this->comment,
            'submittedById' => $this->submittedById,
            'submittedByName' => $this->submittedByName,
            'submitterRole' => $this->submitterRole,
            'tokenHash' => $this->tokenHash,
            'createdAt' => $this->createdAt,
        ];
    }
}
