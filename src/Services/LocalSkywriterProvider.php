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
            'operationTypes' => ['site.provision', 'site.update', 'site.delete', 'site.sync', 'host.discover', 'host.enroll', 'host.provision', 'host.sync', 'host.reimage', 'host.retire', 'storage.pool.create', 'network.create', 'virtual_machine.create', 'operation.sync'],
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
        $hostStates = ['discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'maintenance', 'retired'];
        $requestedHostState = strtolower(trim((string) ($input['desiredState'] ?? '')));
        $state = match (true) {
            $simulateFailure => 'failed',
            $type === 'site.delete', $type === 'host.retire' => 'retired',
            $type === 'host.discover' => 'quarantined',
            $type === 'host.enroll' => 'enrolled',
            $type === 'host.sync' && in_array($requestedHostState, $hostStates, true) => $requestedHostState,
            $type === 'host.sync' => 'available',
            $type === 'host.provision', $type === 'host.reimage' => 'ready',
            default => 'ready',
        };
        $status = $simulateFailure ? 'failed' : 'succeeded';
        $observedProviderStatus = match (true) {
            $simulateFailure => 'failed',
            $resourceType === 'host' && in_array($state, $hostStates, true) => match ($state) {
                'quarantined', 'discovered' => 'discovered',
                default => $state,
            },
            default => $status,
        };
        $now = Dates::now();
        $observedFacts = [
            'provider' => 'local',
            'operationType' => $type,
            'deterministic' => true,
        ];
        if ($resourceType === 'host') {
            $cpu = max(1, min(1024, (int) ($input['cpuCores'] ?? 16)));
            $memory = max(1, min(1_048_576, (int) ($input['memoryGiB'] ?? 64)));
            $seed = substr(hash('sha256', $resourceId), 0, 6);
            $observedFacts = [
                'provider' => 'local',
                'operationType' => $type,
                'deterministic' => true,
                'libvirtVersion' => '9.0.0-local',
                'hostname' => trim((string) ($input['hostname'] ?? '')),
                'cpuCores' => $cpu,
                'memoryGiB' => $memory,
                'numaNodes' => max(1, (int) ceil($cpu / 8)),
                'interfaces' => [[
                    'name' => 'eth0',
                    'model' => 'virtio',
                    'mac' => sprintf('52:54:00:%s:%s:%s', substr($seed, 0, 2), substr($seed, 2, 2), substr($seed, 4, 2)),
                ]],
                'storagePools' => ['default'],
            ];
        }
        $observed = [
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'siteId' => $siteId,
            'desiredGeneration' => $desiredGeneration,
            'observedGeneration' => $simulateFailure ? max(0, $desiredGeneration - 1) : $desiredGeneration,
            'state' => $state,
            'providerStatus' => $observedProviderStatus,
            'observed' => $observedFacts,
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
