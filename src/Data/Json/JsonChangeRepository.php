<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Support\JsonArchiveStore;

final class JsonChangeRepository implements ChangeRepositoryInterface
{
    private const FILE = 'changes.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?JsonArchiveStore $archive = null,
    ) {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ChangeDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function find(string $tenantId, string $id): ?ChangeDTO
    {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($tenantId, 'tiny_tickets'))) {
            $row = $this->store->findCollectionRow($tenantId, self::FILE, $id);
            if ($row !== null) {
                return ChangeDTO::fromArray($row);
            }
            $archived = $this->store->findArchivedRow($tenantId, 'changes', $id);
            if ($archived !== null) {
                $change = ChangeDTO::fromArray($archived);
                $change->archived = true;
                return $change;
            }
            return null;
        }
        foreach ($this->forTenant($tenantId) as $change) {
            if ($change->id === $id) {
                return $change;
            }
        }
        if ($this->archive !== null) {
            $found = $this->archive->find('changes', $tenantId, $id);
            if ($found !== null) {
                $change = ChangeDTO::fromArray($found);
                $change->archived = true;
                return $change;
            }
        }
        return null;
    }

    public function save(ChangeDTO $change): void
    {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($change->tenantId, 'tiny_tickets'))) {
            $this->store->saveCollectionRow($change->tenantId, self::FILE, $change->toArray());
            return;
        }
        $this->store->mutateTenant($change->tenantId, self::FILE, static function (array &$doc) use ($change): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $change->id) {
                    $doc['items'][$index] = $change->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $change->toArray();
            }
        }, self::DEFAULT_DOC);
    }
}
