<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * An ordered routing rule. A null/empty condition is a wildcard. Keywords are
 * matched case-insensitively against the title and description; with `all`,
 * at least one keyword must occur (OR within the keyword list).
 */
final class RoutingRuleDTO
{
    /** @param string[] $keywords */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $description,
        public int $order,
        public bool $active,
        public string $match,
        public ?string $category,
        public ?string $priority,
        public ?string $channel,
        public array $keywords,
        public string $groupId,
        public string $strategy,
        public string $createdById,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $keywords = [];
        foreach (($data['keywords'] ?? []) as $keyword) {
            if (is_string($keyword) && trim($keyword) !== '') {
                $keywords[] = trim($keyword);
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            (int) ($data['order'] ?? 100),
            (bool) ($data['active'] ?? true),
            (string) ($data['match'] ?? 'all'),
            isset($data['category']) && $data['category'] !== '' ? (string) $data['category'] : null,
            isset($data['priority']) && $data['priority'] !== '' ? (string) $data['priority'] : null,
            isset($data['channel']) && $data['channel'] !== '' ? (string) $data['channel'] : null,
            $keywords,
            (string) ($data['groupId'] ?? ''),
            (string) ($data['strategy'] ?? 'round_robin'),
            (string) ($data['createdById'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'description' => $this->description,
            'order' => $this->order,
            'active' => $this->active,
            'match' => $this->match,
            'category' => $this->category,
            'priority' => $this->priority,
            'channel' => $this->channel,
            'keywords' => array_values($this->keywords),
            'groupId' => $this->groupId,
            'strategy' => $this->strategy,
            'createdById' => $this->createdById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
