<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\AttachmentDTO;

final class JsonAttachmentRepository implements AttachmentRepositoryInterface
{
    private const FILE = 'attachments.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    public function __construct(private readonly StorageInterface $store) {}

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = AttachmentDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forEntity(string $tenantId, string $entityType, string $entityId): array
    {
        $out = [];
        foreach ($this->forTenant($tenantId) as $attachment) {
            if ($attachment->entityType === $entityType && $attachment->entityId === $entityId) {
                $out[] = $attachment;
            }
        }
        usort($out, static fn(AttachmentDTO $a, AttachmentDTO $b): int => [$a->uploadedAt, $a->id] <=> [$b->uploadedAt, $b->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?AttachmentDTO
    {
        foreach ($this->forTenant($tenantId) as $attachment) {
            if ($attachment->id === $id) {
                return $attachment;
            }
        }
        return null;
    }

    public function save(AttachmentDTO $attachment): void
    {
        $this->store->mutateTenant($attachment->tenantId, self::FILE, static function (array &$doc) use ($attachment): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $idx => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $attachment->id) {
                    $doc['items'][$idx] = $attachment->toArray();
                    return;
                }
            }
            $doc['items'][] = $attachment->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id): void {
            $items = [];
            foreach (($doc['items'] ?? []) as $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId && ($item['id'] ?? null) === $id) {
                    continue;
                }
                $items[] = $item;
            }
            $doc['items'] = $items;
        }, self::DEFAULT_DOC);
    }
}
