<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\FeedbackDTO;

final class JsonFeedbackRepository implements FeedbackRepositoryInterface
{
    private const FILE = 'feedback.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = FeedbackDTO::fromArray($item);
            }
        }
        usort($out, static fn (FeedbackDTO $a, FeedbackDTO $b): int => [$b->createdAt, $b->id] <=> [$a->createdAt, $a->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?FeedbackDTO
    {
        foreach ($this->forTenant($tenantId) as $feedback) {
            if ($feedback->id === $id) {
                return $feedback;
            }
        }
        return null;
    }

    public function findForTicket(string $tenantId, string $ticketId): ?FeedbackDTO
    {
        foreach ($this->forTenant($tenantId) as $feedback) {
            if ($feedback->ticketId === $ticketId) {
                return $feedback;
            }
        }
        return null;
    }

    public function save(FeedbackDTO $feedback): void
    {
        $this->store->mutateTenant($feedback->tenantId, self::FILE, static function (array &$doc) use ($feedback): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $feedback->id) {
                    $doc['items'][$index] = $feedback->toArray();
                    return;
                }
            }
            $doc['items'][] = $feedback->toArray();
        }, self::DEFAULT_DOC);
    }
}
