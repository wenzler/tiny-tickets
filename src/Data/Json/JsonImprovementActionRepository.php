<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ImprovementActionRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ImprovementActionDTO;

final class JsonImprovementActionRepository implements ImprovementActionRepositoryInterface
{
    private const FILE = 'improvement_actions.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ImprovementActionDTO::fromArray($item);
            }
        }
        usort($out, static function (ImprovementActionDTO $a, ImprovementActionDTO $b): int {
            $rank = ['open' => 0, 'in_progress' => 1, 'done' => 2, 'cancelled' => 3];
            return [$rank[$a->status] ?? 9, $a->dueDate ?? '9999-12-31', $a->id] <=> [$rank[$b->status] ?? 9, $b->dueDate ?? '9999-12-31', $b->id];
        });
        return $out;
    }

    public function find(string $tenantId, string $id): ?ImprovementActionDTO
    {
        foreach ($this->forTenant($tenantId) as $action) {
            if ($action->id === $id) {
                return $action;
            }
        }
        return null;
    }

    public function save(ImprovementActionDTO $action): void
    {
        $this->store->mutateTenant($action->tenantId, self::FILE, static function (array &$doc) use ($action): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $action->id) {
                    $doc['items'][$index] = $action->toArray();
                    return;
                }
            }
            $doc['items'][] = $action->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id): void {
            $doc['items'] = array_values(array_filter(
                $doc['items'] ?? [],
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id && ($item['tenantId'] ?? null) === $tenantId)
            ));
        }, self::DEFAULT_DOC);
    }
}
