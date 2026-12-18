<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\MailQueueDTO;

final class JsonMailQueueRepository implements MailQueueRepositoryInterface
{
    private const FILE = 'mail_queues.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = MailQueueDTO::fromArray($item);
            }
        }
        usort($out, static fn (MailQueueDTO $a, MailQueueDTO $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?MailQueueDTO
    {
        foreach ($this->forTenant($tenantId) as $queue) {
            if ($queue->id === $id) {
                return $queue;
            }
        }
        return null;
    }

    public function findByEmail(string $tenantId, string $email): ?MailQueueDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->forTenant($tenantId) as $queue) {
            if (strtolower($queue->email) === $email) {
                return $queue;
            }
        }
        return null;
    }

    public function save(MailQueueDTO $queue): void
    {
        $this->store->mutateTenant($queue->tenantId, self::FILE, static function (array &$doc) use ($queue): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $queue->id) {
                    $doc['items'][$index] = $queue->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $queue->toArray();
            }
        }, self::DEFAULT_DOC);
    }
}
