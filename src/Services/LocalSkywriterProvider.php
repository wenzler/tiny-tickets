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
            'apiVersion' => SkywriterProviderContract::API_VERSION,
            'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
            'protocolVersion' => 1,
            'deterministic' => true,
            'externalDependency' => false,
            'features' => ['sites', 'hosts', 'storage', 'networks', 'ipam', 'quotas', 'virtual_machines', 'operations', 'observed', 'usage'],
            'supportedFeatures' => SkywriterProviderContract::FEATURES,
            'simulationModes' => SkywriterProviderContract::SIMULATION_MODES,
            'operationTypes' => [
                'site.provision', 'site.update', 'site.delete', 'site.sync',
                'host.discover', 'host.enroll', 'host.provision', 'host.sync', 'host.reimage', 'host.retire',
                'storage.cluster.create', 'storage.cluster.update', 'storage.cluster.delete',
                'storage.pool.create', 'storage.pool.update', 'storage.pool.delete',
                'storage.volume.create', 'storage.volume.update', 'storage.volume.delete', 'storage.volume.clone',
                'storage.snapshot.create', 'storage.snapshot.delete',
                'network.create', 'network.update', 'network.delete',
                'network.subnet.create', 'network.subnet.update', 'network.subnet.delete',
                'network.acl.create', 'network.acl.update', 'network.acl.delete',
                'network.ip.allocate', 'network.ip.release',
                'quota.update', 'quota.delete', 'quota.evaluate',
                'virtual_machine.create', 'virtual_machine.update', 'virtual_machine.define',
                'virtual_machine.start', 'virtual_machine.stop', 'virtual_machine.restart',
                'virtual_machine.delete', 'virtual_machine.snapshot', 'virtual_machine.clone',
                'virtual_machine.attach_volume', 'virtual_machine.detach_volume',
                'virtual_machine.attach_network', 'virtual_machine.detach_network', 'virtual_machine.console',
                'template.create', 'template.update', 'template.convert', 'template.delete', 'template.clone',
                'operation.sync',
            ],
            'resourceTypes' => ['site', 'site_cell', 'host', 'storage_cluster', 'storage_pool', 'volume', 'snapshot', 'network', 'subnet', 'network_acl', 'ip_allocation', 'quota', 'virtual_machine', 'template', 'iso', 'vm_spec', 'vm_pool', 'console_session'],
            'supportsSecrets' => false,
            'billingEnabled' => false,
        ];
    }

    public function health(): array
    {
        return [
            'status' => 'ok',
            'provider' => 'local',
            'version' => 'stage2-local-mock',
            'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
            'supportedFeatures' => SkywriterProviderContract::FEATURES,
            'checkedAt' => Dates::now(),
            'message' => 'Local mock provider is ready.',
        ];
    }

    /**
     * Deterministic stage 1 mock usage fixtures for local tests/demo. The
     * fixture records represent provider/site rollup input and contain no
     * host logs or secret material.
     *
     * @param array<string, mixed> $scope
     * @return array<int, array<string, mixed>>
     */
    public function usageFixtures(array $scope = []): array
    {
        $tenantId = trim((string) ($scope['tenantId'] ?? ''));
        $projectId = trim((string) ($scope['projectId'] ?? ''));
        $siteId = trim((string) ($scope['siteId'] ?? ''));
        $resourceType = trim((string) ($scope['resourceType'] ?? 'tenant')) ?: 'tenant';
        $resourceId = trim((string) ($scope['resourceId'] ?? ''));
        $periodStart = trim((string) ($scope['periodStart'] ?? '2026-12-01T00:00:00Z'));
        $periodEnd = trim((string) ($scope['periodEnd'] ?? '2026-12-02T00:00:00Z'));
        $prefix = trim((string) ($scope['idempotencyPrefix'] ?? 'local-fixture'));
        $metrics = [
            ['compute.vcpu', 'vcpu_hour', 12.5],
            ['storage.block', 'gib_month', 100.0],
            ['network.egress', 'gib', 2.5],
            ['console.session', 'minute', 30.0],
        ];
        $rows = [];
        foreach ($metrics as [$metric, $unit, $quantity]) {
            $rows[] = [
                'tenantId' => $tenantId,
                'projectId' => $projectId,
                'siteId' => $siteId,
                'resourceType' => $resourceType,
                'resourceId' => $resourceId,
                'metric' => $metric,
                'quantity' => $quantity,
                'unit' => $unit,
                'periodStart' => $periodStart,
                'periodEnd' => $periodEnd,
                'source' => 'site',
                'idempotencyKey' => $prefix . '-' . str_replace('.', '-', $metric),
                'metadata' => ['fixture' => 'local-mock'],
            ];
        }
        return $rows;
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
        $simulate = strtolower(trim((string) ($input['simulate'] ?? '')));
        $simulateFailure = in_array($simulate, ['fail', 'failure', 'offline', 'stale_epoch', 'stale_generation'], true);
        $simulateTimeout = in_array($simulate, ['timeout', 'running'], true);
        $simulationError = match ($simulate) {
            'offline' => ['code' => 'provider_offline', 'message' => 'Simulated provider offline state.'],
            'stale_epoch' => ['code' => 'stale_leader_epoch', 'message' => 'Simulated stale leader epoch rejection.'],
            'stale_generation' => ['code' => 'stale_generation', 'message' => 'Simulated stale desired generation rejection.'],
            'fail', 'failure' => ['code' => 'provider_operation_failed', 'message' => 'Simulated provider failure.'],
            default => null,
        };
        $hostStates = ['discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'maintenance', 'retired'];
        $requestedHostState = strtolower(trim((string) ($input['desiredState'] ?? '')));
        $deleteTypes = ['storage.cluster.delete', 'storage.pool.delete', 'storage.volume.delete', 'storage.snapshot.delete', 'network.delete', 'network.subnet.delete', 'network.acl.delete', 'virtual_machine.delete', 'template.delete'];
        $requestedVmState = strtolower(trim((string) ($input['currentState'] ?? 'defined')));
        $state = match (true) {
            $simulateFailure => 'failed',
            $simulateTimeout => 'pending',
            $type === 'site.delete', $type === 'host.retire' => 'retired',
            in_array($type, $deleteTypes, true) => 'deleted',
            in_array($type, ['virtual_machine.create', 'virtual_machine.clone', 'virtual_machine.define', 'template.clone'], true) => 'defined',
            in_array($type, ['virtual_machine.start', 'virtual_machine.restart'], true) => 'running',
            $type === 'virtual_machine.stop' => 'stopped',
            in_array($type, ['virtual_machine.update', 'virtual_machine.snapshot', 'virtual_machine.attach_volume', 'virtual_machine.detach_volume', 'virtual_machine.attach_network', 'virtual_machine.detach_network', 'virtual_machine.console'], true) => in_array($requestedVmState, ['pending', 'defined', 'running', 'stopped', 'error', 'deleting', 'deleted'], true) ? $requestedVmState : 'defined',
            $type === 'network.ip.release' => 'released',
            $type === 'network.ip.allocate' => 'allocated',
            $type === 'host.discover' => 'quarantined',
            $type === 'host.enroll' => 'enrolled',
            $type === 'host.sync' && in_array($requestedHostState, $hostStates, true) => $requestedHostState,
            $type === 'host.sync' => 'available',
            $type === 'host.provision', $type === 'host.reimage' => 'ready',
            default => 'ready',
        };
        $status = $simulateTimeout ? 'running' : ($simulateFailure ? 'failed' : 'succeeded');
        $observedProviderStatus = match (true) {
            $simulateFailure => 'failed',
            $simulateTimeout => 'running',
            $resourceType === 'host' && in_array($state, $hostStates, true) => match ($state) {
                'quarantined', 'discovered' => 'discovered',
                default => $state,
            },
            $resourceType === 'quota' && $type === 'quota.evaluate' => 'evaluated',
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
        $observedGeneration = ($simulateFailure || $simulateTimeout) ? max(0, $desiredGeneration - 1) : $desiredGeneration;
        $observed = [
            'resourceType' => $resourceType,
            'resourceId' => $resourceId,
            'siteId' => $siteId,
            'desiredGeneration' => $desiredGeneration,
            'observedGeneration' => $observedGeneration,
            'state' => $state,
            'providerStatus' => $observedProviderStatus,
            'observed' => $observedFacts,
            'lastError' => $simulationError['message'] ?? null,
            'observedAt' => $now,
        ];
        if ($simulationError !== null) {
            $observed['lastErrorCode'] = $simulationError['code'];
        }
        $result = [
            'id' => $providerOperationId,
            'provider' => 'local',
            'type' => $type,
            'status' => $status,
            'providerStatus' => $status,
            'desiredGeneration' => $desiredGeneration,
            'observedGeneration' => $observedGeneration,
            'state' => $state,
            'error' => $simulationError['message'] ?? '',
            'observed' => $observed,
            'completedAt' => $simulateTimeout ? null : $now,
        ];
        if ($simulationError !== null) {
            $result['errorCode'] = $simulationError['code'];
        }
        if ($type === 'quota.evaluate') {
            $result['admitted'] = ($input['admitted'] ?? false) === true && !$simulateFailure;
            $result['resourceType'] = trim((string) ($input['resourceType'] ?? ''));
            $result['limit'] = max(0, (int) ($input['limit'] ?? 0));
            $result['currentUsage'] = max(0, (int) ($input['currentUsage'] ?? 0));
            $result['requested'] = max(0, (int) ($input['requested'] ?? 0));
            $result['projected'] = max(0, (int) ($input['projected'] ?? 0));
        }
        if ($type === 'virtual_machine.snapshot') {
            $result['snapshotRef'] = 'vmss_' . $providerOperationId;
        }
        if ($type === 'virtual_machine.console') {
            $result['gatewayUrl'] = trim((string) ($input['gatewayUrl'] ?? ''));
            $result['protocol'] = trim((string) ($input['protocol'] ?? 'vnc'));
        }
        if (in_array($type, ['storage.volume.create', 'storage.volume.clone', 'storage.volume.update', 'storage.snapshot.create'], true)) {
            $state = 'available';
            $observed['state'] = $state;
            $observed['providerStatus'] = $status;
            $result['state'] = $state;
            $result['observed'] = $observed;
        }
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

    public function enrollSiteCell(array $request): array
    {
        $cellId = trim((string) ($request['cellId'] ?? ''));
        $siteId = trim((string) ($request['siteId'] ?? ''));
        if ($cellId === '' || $siteId === '') {
            return ['accepted' => false, 'provider' => 'local', 'error' => 'cellId and siteId are required'];
        }
        $action = strtolower(trim((string) ($request['action'] ?? 'enroll')));
        $rotationSerial = max(1, (int) ($request['rotationSerial'] ?? 1));
        $protocol = trim((string) ($request['protocol'] ?? 'https_mtls')) ?: 'https_mtls';
        return [
            'accepted' => true,
            'provider' => 'local',
            'cellId' => $cellId,
            'siteId' => $siteId,
            'status' => $action === 'rotate' ? (string) ($request['status'] ?? 'enrolled') : 'enrolled',
            'protocol' => $protocol,
            'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
            'supportedFeatures' => SkywriterProviderContract::FEATURES,
            'rotationSerial' => $rotationSerial,
            'signingKeyRef' => 'local-mock:site-cell-signing:v1',
            'action' => $action,
            'handledAt' => Dates::now(),
        ];
    }

    public function getSiteCellStatus(array $scope): array
    {
        $cellId = trim((string) ($scope['cellId'] ?? ''));
        $siteId = trim((string) ($scope['siteId'] ?? ''));
        $requestedStatus = strtolower(trim((string) ($scope['status'] ?? 'online')));
        $status = in_array($requestedStatus, ['online', 'degraded', 'offline', 'enrolled'], true) ? $requestedStatus : 'online';
        return [
            'provider' => 'local',
            'cellId' => $cellId,
            'siteId' => $siteId,
            'status' => $status,
            'observedAt' => Dates::now(),
            'localMock' => true,
        ];
    }

    public function getDesiredSnapshot(array $scope): array
    {
        $siteId = trim((string) ($scope['siteId'] ?? ''));
        $generation = max(1, (int) ($scope['generation'] ?? 1));
        $manifest = is_array($scope['manifest'] ?? null) ? $scope['manifest'] : [];
        $digest = SkywriterProviderContract::snapshotDigest($manifest);
        $simulate = strtolower(trim((string) ($scope['simulate'] ?? '')));
        if ($simulate === 'tamper') {
            $digest = str_repeat('0', 64);
        } elseif ($simulate === 'stale_generation') {
            $generation = max(1, $generation - 1);
        }
        $issuedAt = trim((string) ($scope['issuedAt'] ?? '')) ?: Dates::now();
        $validUntil = trim((string) ($scope['validUntil'] ?? ''));
        if ($validUntil === '') {
            $validUntil = Dates::addSeconds($issuedAt, 86400);
        }
        $keyId = trim((string) ($scope['signingKeyId'] ?? '')) ?: 'local-mock-site-snapshot-v1';
        $algorithm = trim((string) ($scope['signingAlgorithm'] ?? '')) ?: 'mock-sha256';
        $signature = hash('sha256', 'local-mock-site-snapshot|' . $keyId . '|' . $digest . '|' . $issuedAt . '|' . $validUntil);
        $resourceCounts = is_array($scope['resourceCounts'] ?? null) ? $scope['resourceCounts'] : [];
        return [
            'provider' => 'local',
            'siteId' => $siteId,
            'generation' => $generation,
            'digest' => $digest,
            'signature' => $signature,
            'signatureAlgorithm' => $algorithm,
            'signingKeyRef' => 'local-mock:site-snapshot:' . $keyId,
            'signingKeyId' => $keyId,
            'issuedAt' => $issuedAt,
            'validUntil' => $validUntil,
            'resourceCounts' => $resourceCounts,
            'generatedAt' => Dates::now(),
        ];
    }

    public function acknowledgeRelay(array $request): array
    {
        $cellId = trim((string) ($request['cellId'] ?? ''));
        $snapshotId = trim((string) ($request['snapshotId'] ?? ''));
        if ($cellId === '' || $snapshotId === '') {
            return ['accepted' => false, 'provider' => 'local', 'error' => 'cellId and snapshotId are required'];
        }
        return [
            'accepted' => true,
            'provider' => 'local',
            'cellId' => $cellId,
            'sourceCellId' => trim((string) ($request['sourceCellId'] ?? '')),
            'snapshotId' => $snapshotId,
            'generation' => max(1, (int) ($request['generation'] ?? 1)),
            'acknowledgedAt' => Dates::now(),
        ];
    }
}
