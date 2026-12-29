<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\ObjectDefinition;

/** Tenant-scoped JSON records for generic AppModel method handlers. */
final class AppModelRecordStore
{
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function fileFor(AppModelDefinition $model, ObjectDefinition $object): string
    {
        if ($object->storage !== null && trim($object->storage) !== '') {
            $file = trim($object->storage);
            if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,80}\.json$/', $file) !== 1) {
                throw new \RuntimeException('Invalid AppModel object storage document: ' . $file);
            }
            return $file;
        }
        $suffix = preg_replace('/[^a-z0-9_]+/', '_', strtolower($object->id)) ?? 'object';
        $suffix = trim($suffix, '_');
        return 'appmodel_' . $model->appId . '_' . ($suffix !== '' ? $suffix : md5($object->id)) . '.json';
    }

    /** @return array<int,array<string,mixed>> */
    public function rows(string $tenantId, AppModelDefinition $model, ObjectDefinition $object): array
    {
        $doc = $this->store->readTenant($tenantId, $this->fileFor($model, $object), self::DEFAULT_DOC);
        $out = [];
        foreach (is_array($doc['items'] ?? null) ? $doc['items'] : [] as $row) {
            if (is_array($row)) {
                if (!isset($row['tenantId'])) {
                    $row['tenantId'] = $tenantId;
                }
                if ($row['tenantId'] === $tenantId) {
                    $out[] = $row;
                }
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public function find(string $tenantId, AppModelDefinition $model, ObjectDefinition $object, string $id): ?array
    {
        foreach ($this->rows($tenantId, $model, $object) as $row) {
            if ((string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $record */
    public function save(string $tenantId, AppModelDefinition $model, ObjectDefinition $object, array $record): array
    {
        $record['tenantId'] = $tenantId;
        $file = $this->fileFor($model, $object);
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($record): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $id = (string) ($record['id'] ?? '');
            $found = false;
            foreach ($items as $index => $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                    $items[$index] = $record;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $items[] = $record;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
        return $record;
    }

    public function delete(string $tenantId, AppModelDefinition $model, ObjectDefinition $object, string $id): bool
    {
        $deleted = false;
        $this->store->mutateTenant($tenantId, $this->fileFor($model, $object), static function (array &$doc) use ($id, &$deleted): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                    $deleted = true;
                    continue;
                }
                $kept[] = $row;
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return $deleted;
    }
}
