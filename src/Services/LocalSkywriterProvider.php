<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Support\Dates;

/**
 * Deterministic in-process mock provider for tests and local/demo mode.
 * It stores no files and makes no network or host calls; operations resolve
 * immediately so the desired -> operation -> observed vertical slice can be
 * exercised without external containers.
 */
final class LocalSkywriterProvider implements SkywriterProviderInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $operations = [];
    /** @var array<string, string> idempotency key => provider operation id */
    private array $idempotency = [];

    public function capabilities(): array
    {
        return [
            'provider' => 'local',
            'apiVersion' => 'v1',
            'protocolVersion' => 1,
            'deterministic' => true,
            'externalDependency' => false,
            'features' => ['sites', 'hosts', 'storage', 'networks', 'virtual_machines', 'operations', 'observed', 'usage'],
            'operationTypes' => ['site.provision', 'site.update', 'site.delete', 'site.sync', 'host.provision', 'storage.pool.create', 'network.create', 'virtual_machine.create', 'operation.sync'],
            'resourceTypes' => ['site', 'host', 'storage_pool', 'network', 'virtual_machine'],
            'supportsSecrets' => false,
            'billingEnabled' => false,
        ];
    }

    public function health(): array
    {
        return [
            'status' => 'ok',
            'provider' => 'local',
            'version' => 'stage1-local-mock',
            'checkedAt' => Dates::now(),
            'message' => 'Local mock provider is ready.',
        ];
    }

    public function syncDesired(array $snapshot): array
    {
        $siteId = trim((string) ($snapshot['siteId'] ?? ($snapshot['site']['id'] ?? '')));
        $generation = max(1, (int) ($snapshot['desiredGeneration'] ?? ($snapshot['site']['desiredGeneration'] ?? 1)));
        return [
            'accepted' => true,
            'provider' => 'local',
            'siteId' => $siteId,
            'desiredGeneration' => $generation,
            'acceptedAt' => Dates::now(),
        ];
    }

    public function getObserved(array $scope): array
    {
        $operationId = trim((string) ($scope['providerOperationId'] ?? $scope['operationId'] ?? ''));
        if ($operationId !== '' && isset($this->operations[$operationId]['observed'])) {
            return ['items' => [$this->operations[$operationId]['observed']]];
        }
        $resourceType = trim((string) ($scope['resourceType'] ?? ''));
        $resourceId = trim((string) ($scope['resourceId'] ?? ''));
        $items = [];
        foreach ($this->operations as $operation) {
            $observed = is_array($operation['observed'] ?? null) ? $operation['observed'] : [];
            if ($resourceType !== '' && ($observed['resourceType'] ?? '') !== $resourceType) {
                continue;
            }
            if ($resourceId !== '' && ($observed['resourceId'] ?? '') !== $resourceId) {
                continue;
            }
            $items[] = $observed;
        }
        return ['items' => array_values($items)];
    }

    public function createOperation(array $request): array
    {
        $idempotencyKey = trim((string) ($request['idempotencyKey'] ?? ''));
        if ($idempotencyKey !== '' && isset($this->idempotency[$idempotencyKey])) {
            return $this->operations[$this->idempotency[$idempotencyKey]];
        }
        $operationId = trim((string) ($request['operationId'] ?? ''));
        if ($operationId === '') {
            $operationId = 'local_' . bin2hex(random_bytes(6));
        }
        $providerOperationId = 'local_' . $operationId;
        $type = trim((string) ($request['type'] ?? 'operation.sync'));
        $resourceType = trim((string) ($request['resourceType'] ?? 'site')) ?: 'site';
        $resourceId = trim((string) ($request['resourceId'] ?? ($request['siteId'] ?? '')));
        $siteId = trim((string) ($request['siteId'] ?? ($resourceType === 'site' ? $resourceId : '')));
        $desiredGeneration = max(1, (int) ($request['desiredGeneration'] ?? 1));
        $input = is_array($request['input'] ?? null) ? $request['input'] : [];
        $simulateFailure = strtolower(trim((string) ($input['simulate'] ?? ''))) === 'fail';
        $state = match (true) {
            $simulateFailure => 'failed',
            $type === 'site.delete' => 'retired',
            default => 'ready',
        };
        $status = $simulateFailure ? 'failed' : 'succeeded';
        $now = Dates::now();
        $observed = [
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'siteId' => $siteId,
            'desiredGeneration' => $desiredGeneration,
            'observedGeneration' => $simulateFailure ? max(0, $desiredGeneration - 1) : $desiredGeneration,
            'state' => $state,
            'providerStatus' => $status,
            'observed' => [
                'provider' => 'local',
                'operationType' => $type,
                'deterministic' => true,
            ],
            'lastError' => $simulateFailure ? 'Simulated provider failure.' : null,
            'observedAt' => $now,
        ];
        $result = [
            'id' => $providerOperationId,
            'provider' => 'local',
            'type' => $type,
            'status' => $status,
            'providerStatus' => $status,
            'desiredGeneration' => $desiredGeneration,
            'observedGeneration' => $observed['observedGeneration'],
            'state' => $state,
            'error' => $simulateFailure ? 'Simulated provider failure.' : '',
            'observed' => $observed,
            'completedAt' => $now,
        ];
        $this->operations[$providerOperationId] = $result;
        if ($idempotencyKey !== '') {
            $this->idempotency[$idempotencyKey] = $providerOperationId;
        }
        return $result;
    }

    public function getOperation(string $operationId): array
    {
        if (isset($this->operations[$operationId])) {
            return $this->operations[$operationId];
        }
        return ['id' => $operationId, 'provider' => 'local', 'status' => 'unknown', 'error' => 'operation_not_found'];
    }

    public function cancelOperation(string $operationId): array
    {
        if (!isset($this->operations[$operationId])) {
            return ['id' => $operationId, 'provider' => 'local', 'status' => 'unknown', 'cancelled' => false];
        }
        $operation = $this->operations[$operationId];
        $status = (string) ($operation['status'] ?? 'queued');
        if (!in_array($status, ['queued', 'running'], true)) {
            return $operation + ['cancelled' => false];
        }
        $operation['status'] = 'cancelled';
        $operation['providerStatus'] = 'cancelled';
        $operation['completedAt'] = Dates::now();
        $this->operations[$operationId] = $operation;
        return $operation + ['cancelled' => true];
    }
}
