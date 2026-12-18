<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\TaskRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\TaskDTO;

final class JsonTaskRepository implements TaskRepositoryInterface
{
    private const FILE = 'tasks.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = TaskDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forParent(string $tenantId, string $parentType, string $parentId): array
    {
        $out = array_values(array_filter($this->forTenant($tenantId), static fn (TaskDTO $t): bool => $t->parentType === $parentType && $t->parentId === $parentId));
        usort($out, static fn (TaskDTO $a, TaskDTO $b): int => [$a->order, $a->createdAt, $a->id] <=> [$b->order, $b->createdAt, $b->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?TaskDTO
    {
        foreach ($this->forTenant($tenantId) as $task) {
            if ($task->id === $id) return $task;
        }
        return null;
    }

    public function save(TaskDTO $task): void
    {
        $this->store->mutateTenant($task->tenantId, self::FILE, static function (array &$doc) use ($task): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $i => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $task->id) {
                    $doc['items'][$i] = $task->toArray();
                    return;
                }
            }
            $doc['items'][] = $task->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($id): void {
            $doc['items'] = array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], static fn ($item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)));
        }, self::DEFAULT_DOC);
    }
}
