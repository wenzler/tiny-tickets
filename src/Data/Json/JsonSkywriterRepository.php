<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\PlatformControlClientInterface;
use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterSiteDTO;

/**
 * JSON persistence for Skywriter. Fleet sites are written to the platform
 * control document `skywriter_fleet.json`; tenant operations/observations live
 * in app-routed tenant documents under apps/skywriter/.
 */
final class JsonSkywriterRepository implements SkywriterRepositoryInterface
{
    public const FLEET_FILE = 'skywriter_fleet.json';
    public const OPERATIONS_FILE = 'skywriter_operations.json';
    public const OBSERVATIONS_FILE = 'skywriter_observations.json';
    public const CALLBACK_RECEIPTS_FILE = 'skywriter_callback_receipts.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PlatformControlClientInterface $platformControl,
    ) {
    }

    public function sites(): array
    {
        $doc = $this->platformControl->readControl(self::FLEET_FILE, self::DEFAULT_DOC);
        $sites = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (is_array($item) && ($item['id'] ?? '') !== '') {
                $sites[] = SkywriterSiteDTO::fromArray($item);
            }
        }
        usort($sites, static fn (SkywriterSiteDTO $a, SkywriterSiteDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $sites;
    }

    public function findSite(string $id): ?SkywriterSiteDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->sites() as $site) {
            if ($site->id === $id) {
                return $site;
            }
        }
        return null;
    }

    public function saveSite(SkywriterSiteDTO $site): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($site): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $site->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $site->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function deleteSite(string $id): void
    {
        $this->platformControl->mutateControl(self::FLEET_FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }

    public function operationsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::OPERATIONS_FILE, self::DEFAULT_DOC);
        $operations = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? $tenantId) === $tenantId) {
                $operations[] = SkywriterOperationDTO::fromArray($item);
            }
        }
        usort($operations, static fn (SkywriterOperationDTO $a, SkywriterOperationDTO $b): int => strcmp(
            $b->createdAt . '|' . $b->id,
            $a->createdAt . '|' . $a->id
        ));
        return $operations;
    }

    public function findOperation(string $tenantId, string $id): ?SkywriterOperationDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->operationsForTenant($tenantId) as $operation) {
            if ($operation->id === $id) {
                return $operation;
            }
        }
        return null;
    }

    public function findOperationByIdempotencyKey(string $tenantId, string $idempotencyKey): ?SkywriterOperationDTO
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            return null;
        }
        foreach ($this->operationsForTenant($tenantId) as $operation) {
            if ($operation->idempotencyKey !== '' && hash_equals($operation->idempotencyKey, $idempotencyKey)) {
                return $operation;
            }
        }
        return null;
    }

    public function saveOperation(SkywriterOperationDTO $operation): void
    {
        $this->store->mutateTenant($operation->tenantId, self::OPERATIONS_FILE, static function (array &$doc) use ($operation): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $operation->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $operation->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function observationsForTenant(string $tenantId, array $filters = []): array
    {
        $doc = $this->store->readTenant($tenantId, self::OBSERVATIONS_FILE, self::DEFAULT_DOC);
        $observations = [];
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (!is_array($item) || ($item['tenantId'] ?? $tenantId) !== $tenantId) {
                continue;
            }
            foreach (['siteId', 'resourceType', 'resourceId', 'operationId', 'state'] as $field) {
                $want = isset($filters[$field]) && is_scalar($filters[$field]) ? trim((string) $filters[$field]) : '';
                if ($want !== '' && (string) ($item[$field] ?? '') !== $want) {
                    continue 2;
                }
            }
            $observations[] = SkywriterObservationDTO::fromArray($item);
        }
        usort($observations, static fn (SkywriterObservationDTO $a, SkywriterObservationDTO $b): int => strcmp(
            $b->observedAt . '|' . $b->id,
            $a->observedAt . '|' . $a->id
        ));
        return $observations;
    }

    public function findObservation(string $tenantId, string $id): ?SkywriterObservationDTO
    {
        $id = trim($id);
        if ($id === '') {
            return null;
        }
        foreach ($this->observationsForTenant($tenantId) as $observation) {
            if ($observation->id === $id) {
                return $observation;
            }
        }
        return null;
    }

    public function findLatestObservationForResource(string $tenantId, string $resourceType, string $resourceId): ?SkywriterObservationDTO
    {
        $rows = $this->observationsForTenant($tenantId, [
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
        ]);
        return $rows[0] ?? null;
    }

    public function saveObservation(SkywriterObservationDTO $observation): void
    {
        $this->store->mutateTenant($observation->tenantId, self::OBSERVATIONS_FILE, static function (array &$doc) use ($observation): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $row = $observation->toArray();
            $replaced = false;
            foreach ($items as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $observation->id) {
                    $items[$index] = $row;
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $row;
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    public function findCallbackReceipt(string $tenantId, string $scope, string $idempotencyKey): ?array
    {
        $scope = trim($scope);
        $idempotencyKey = trim($idempotencyKey);
        if ($scope === '' || $idempotencyKey === '') {
            return null;
        }
        $doc = $this->store->readTenant($tenantId, self::CALLBACK_RECEIPTS_FILE, self::DEFAULT_DOC);
        foreach ((is_array($doc['items'] ?? null) ? $doc['items'] : []) as $item) {
            if (!is_array($item) || ($item['tenantId'] ?? $tenantId) !== $tenantId) {
                continue;
            }
            if ((string) ($item['scope'] ?? '') === $scope && hash_equals((string) ($item['idempotencyKey'] ?? ''), $idempotencyKey)) {
                $result = is_array($item['result'] ?? null) ? $item['result'] : [];
                return [
                    'id' => (string) ($item['id'] ?? ''),
                    'scope' => $scope,
                    'idempotencyKey' => $idempotencyKey,
                    'payloadHash' => (string) ($item['payloadHash'] ?? ''),
                    'correlationId' => isset($item['correlationId']) ? (string) $item['correlationId'] : null,
                    'result' => $result,
                    'receivedAt' => (string) ($item['receivedAt'] ?? ''),
                    'actorName' => (string) ($item['actorName'] ?? ''),
                ];
            }
        }
        return null;
    }

    public function saveCallbackReceipt(string $tenantId, array $receipt, int $maxEntries = 500): void
    {
        $maxEntries = max(10, min(2000, $maxEntries));
        $this->store->mutateTenant($tenantId, self::CALLBACK_RECEIPTS_FILE, static function (array &$doc) use ($tenantId, $receipt, $maxEntries): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $clean = [
                'id' => (string) ($receipt['id'] ?? ''),
                'tenantId' => $tenantId,
                'scope' => (string) ($receipt['scope'] ?? ''),
                'idempotencyKey' => (string) ($receipt['idempotencyKey'] ?? ''),
                'correlationId' => isset($receipt['correlationId']) && $receipt['correlationId'] !== '' ? (string) $receipt['correlationId'] : null,
                'payloadHash' => (string) ($receipt['payloadHash'] ?? ''),
                'result' => is_array($receipt['result'] ?? null) ? $receipt['result'] : [],
                'receivedAt' => (string) ($receipt['receivedAt'] ?? ''),
                'actorName' => (string) ($receipt['actorName'] ?? ''),
                'actorType' => (string) ($receipt['actorType'] ?? 'app'),
            ];
            $items[] = $clean;
            if (count($items) > $maxEntries) {
                $items = array_slice($items, -$maxEntries);
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }
}
