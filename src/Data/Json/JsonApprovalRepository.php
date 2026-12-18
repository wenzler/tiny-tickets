<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ApprovalRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ApprovalDTO;

final class JsonApprovalRepository implements ApprovalRepositoryInterface
{
    private const FILE = 'approvals.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ApprovalDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forParent(string $tenantId, string $parentType, string $parentId): array
    {
        $out = array_values(array_filter($this->forTenant($tenantId), static fn (ApprovalDTO $a): bool => $a->parentType === $parentType && $a->parentId === $parentId));
        usort($out, static fn (ApprovalDTO $a, ApprovalDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?ApprovalDTO
    {
        foreach ($this->forTenant($tenantId) as $approval) {
            if ($approval->id === $id) return $approval;
        }
        return null;
    }

    public function save(ApprovalDTO $approval): void
    {
        $this->store->mutateTenant($approval->tenantId, self::FILE, static function (array &$doc) use ($approval): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $i => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $approval->id) {
                    $doc['items'][$i] = $approval->toArray();
                    return;
                }
            }
            $doc['items'][] = $approval->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($id): void {
            $doc['items'] = array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], static fn ($item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)));
        }, self::DEFAULT_DOC);
    }
}
