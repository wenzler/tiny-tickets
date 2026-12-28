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
    private int $leaderEpoch = 1;
    private string $leaderNodeId = 'local-control-1';
    private string $fencingState = 'unfenced';
    private bool $fenced = false;
    private ?string $lastFailoverAt = null;
    private ?string $lastLeaderChangeAt = null;
    private int $replicationLagSeconds = 0;
    /** @var array<string, array<string, mixed>> */
    private array $failoverIdempotency = [];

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
                'host.drain', 'host.evict', 'host.resume', 'host.replace', 'host.fence', 'host.unfence', 'host.upgrade', 'host.rollback', 'host.resolve_ila',
                'virtual_machine.migrate', 'virtual_machine.evict', 'cluster.rebalance',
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
                'backup.create', 'replication.sync', 'restore.verify', 'restore.drill', 'restore.apply', 'site.failover', 'site.failback',
                'identity.issue', 'identity.claim', 'identity.rotate', 'identity.revoke', 'console.key.rotate',
                'operation.sync',
            ],
            'resourceTypes' => ['site', 'site_cell', 'host', 'storage_cluster', 'storage_pool', 'volume', 'snapshot', 'network', 'subnet', 'network_acl', 'ip_allocation', 'quota', 'virtual_machine', 'template', 'iso', 'vm_spec', 'vm_pool', 'console_session', 'restore_point', 'recovery_plan', 'identity', 'console_gateway'],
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
        $simulateTimeout = in_array($simulate, ['timeout', 'running'], true);
        $simulateHealthFail = $simulate === 'health_fail';
        $simulationError = match ($simulate) {
            'offline' => ['code' => 'provider_offline', 'message' => 'Simulated provider offline state.'],
            'stale_epoch' => ['code' => 'stale_leader_epoch', 'message' => 'Simulated stale leader epoch rejection.'],
            'stale_generation' => ['code' => 'stale_generation', 'message' => 'Simulated stale desired generation rejection.'],
            'precheck_fail' => ['code' => 'migration_precheck_failed', 'message' => 'Simulated migration precheck failure.'],
            'capacity_shortage' => ['code' => 'host_capacity_exceeded', 'message' => 'Simulated target host capacity shortage.'],
            'rollback_fail' => ['code' => 'upgrade_rollback_failed', 'message' => 'Simulated host upgrade rollback failure.'],
            'restore_corrupt' => ['code' => 'restore_point_corrupt', 'message' => 'Simulated corrupt restore-point checksum.'],
            'restore_missing' => ['code' => 'restore_point_missing', 'message' => 'Simulated missing restore point.'],
            'drill_fail' => ['code' => 'restore_drill_failed', 'message' => 'Simulated recovery drill failure.'],
            'failover_fencing_reject' => ['code' => 'fencing_rejected', 'message' => 'Simulated failover fencing rejection.'],
            'replica_lag' => ['code' => 'replication_lag_exceeded', 'message' => 'Simulated replication lag.'],
            'ila_unavailable' => ['code' => 'ila_unavailable', 'message' => 'Simulated ILA lookup unavailable.'],
            'fail', 'failure' => ['code' => 'provider_operation_failed', 'message' => 'Simulated provider failure.'],
            default => null,
        };
        if (in_array($simulate, ['restore_corrupt', 'restore_missing'], true) && $type === 'backup.create') {
            $simulationError = null;
        }
        if ($simulate === 'replica_lag' && $type === 'replication.sync') {
            $simulationError = null;
        }
        $simulateFailure = $simulationError !== null;
        $hostStates = ['discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'maintenance', 'retired'];
        $requestedHostState = strtolower(trim((string) ($input['desiredState'] ?? '')));
        $deleteTypes = ['storage.cluster.delete', 'storage.pool.delete', 'storage.volume.delete', 'storage.snapshot.delete', 'network.delete', 'network.subnet.delete', 'network.acl.delete', 'virtual_machine.delete', 'template.delete'];
        $requestedVmState = strtolower(trim((string) ($input['currentState'] ?? 'defined')));
        $isVmMigration = in_array($type, ['virtual_machine.migrate', 'virtual_machine.evict'], true);
        $vmStates = ['pending', 'defined', 'running', 'stopped', 'error', 'deleting', 'deleted'];
        $state = match (true) {
            $simulateFailure => $isVmMigration ? 'error' : 'failed',
            $simulateTimeout => $isVmMigration ? (in_array($requestedVmState, $vmStates, true) ? $requestedVmState : 'running') : 'pending',
            $type === 'site.delete', $type === 'host.retire', $type === 'host.replace' => 'retired',
            in_array($type, $deleteTypes, true) => 'deleted',
            $isVmMigration => in_array($requestedVmState, $vmStates, true) ? $requestedVmState : 'running',
            in_array($type, ['virtual_machine.create', 'virtual_machine.clone', 'virtual_machine.define', 'template.clone'], true) => 'defined',
            in_array($type, ['virtual_machine.start', 'virtual_machine.restart'], true) => 'running',
            $type === 'virtual_machine.stop' => 'stopped',
            in_array($type, ['virtual_machine.update', 'virtual_machine.snapshot', 'virtual_machine.attach_volume', 'virtual_machine.detach_volume', 'virtual_machine.attach_network', 'virtual_machine.detach_network', 'virtual_machine.console'], true) => in_array($requestedVmState, ['pending', 'defined', 'running', 'stopped', 'error', 'deleting', 'deleted'], true) ? $requestedVmState : 'defined',
            $type === 'network.ip.release' => 'released',
            $type === 'network.ip.allocate' => 'allocated',
            $type === 'host.discover' => 'quarantined',
            $type === 'host.enroll' => 'enrolled',
            $type === 'host.drain', $type === 'host.evict', $type === 'host.fence' => 'maintenance',
            $type === 'host.resume', $type === 'host.unfence' => 'available',
            $type === 'host.sync' && in_array($requestedHostState, $hostStates, true) => $requestedHostState,
            $type === 'host.sync' => 'available',
            $type === 'host.provision', $type === 'host.reimage', $type === 'host.upgrade' => $simulateHealthFail ? 'maintenance' : 'ready',
            $type === 'host.rollback' => 'ready',
            $type === 'cluster.rebalance' => 'ready',
            $type === 'backup.create' => $simulate === 'restore_missing' ? 'failed' : 'succeeded',
            $type === 'replication.sync' => $simulate === 'replica_lag' ? 'lagging' : 'in_sync',
            in_array($type, ['restore.verify', 'restore.drill', 'restore.apply'], true) => 'succeeded',
            $type === 'site.failover' => 'failed_over',
            $type === 'site.failback' => 'ready',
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
        if ($isVmMigration) {
            $migrationState = $simulateFailure ? 'failed' : ($simulateTimeout ? 'migrating' : 'migrated');
            $observedFacts['observedHostId'] = trim((string) ($input['targetHostId'] ?? ''));
            $observedFacts['migration'] = [
                'state' => $migrationState,
                'mode' => trim((string) ($input['mode'] ?? 'live')) ?: 'live',
                'sourceHostId' => trim((string) ($input['sourceHostId'] ?? '')),
                'targetHostId' => trim((string) ($input['targetHostId'] ?? '')),
                'progress' => $simulateFailure ? 0 : ($simulateTimeout ? 40 : 100),
                'result' => $simulateFailure ? ($simulationError['message'] ?? 'Migration failed.') : 'converged',
            ];
        }
        if (in_array($type, ['host.drain', 'host.evict', 'host.resume', 'host.replace', 'host.fence', 'host.unfence'], true)) {
            $observedFacts['drainState'] = match ($type) {
                'host.drain' => 'drained',
                'host.evict' => 'evacuated',
                'host.resume', 'host.unfence' => 'none',
                'host.replace' => 'evacuated',
                default => (string) ($input['drainState'] ?? 'none'),
            };
            $observedFacts['replacementHostId'] = $type === 'host.replace' ? trim((string) ($input['replacementHostId'] ?? '')) : '';
        }
        if ($resourceType === 'host') {
            $cpu = max(1, min(1024, (int) ($input['cpuCores'] ?? 16)));
            $memory = max(1, min(1_048_576, (int) ($input['memoryGiB'] ?? 64)));
            $seed = substr(hash('sha256', $resourceId), 0, 6);
            $observedFacts = array_replace($observedFacts, [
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
            ]);
        }
        if (in_array($type, ['host.upgrade', 'host.rollback'], true)) {
            $observedFacts['imageId'] = trim((string) ($input['imageId'] ?? ''));
            $observedFacts['hostConfigId'] = trim((string) ($input['hostConfigId'] ?? ''));
            $observedFacts['health'] = $simulateHealthFail ? 'degraded' : ($simulateFailure ? 'failed' : 'healthy');
            $observedFacts['version'] = $simulateHealthFail ? 'degraded' : 'upgraded';
        }
        $restorePointResult = null;
        $replicationResult = null;
        $recoveryResult = null;
        if ($type === 'backup.create') {
            $retentionDays = max(1, min(3650, (int) ($input['retentionDays'] ?? 14)));
            $baseChecksum = hash('sha256', SkywriterProviderContract::canonicalJson([
                'siteId' => $siteId, 'policyId' => trim((string) ($input['backupPolicyId'] ?? '')),
                'resourceTypes' => is_array($input['resourceTypes'] ?? null) ? $input['resourceTypes'] : [],
                'desiredGeneration' => $desiredGeneration,
            ]));
            $missing = $simulate === 'restore_missing';
            $corrupt = $simulate === 'restore_corrupt';
            $checksum = $missing ? '' : ($corrupt ? hash('sha256', 'corrupt:' . $baseChecksum) : $baseChecksum);
            $externalId = $missing ? '' : 'swrp_provider_' . substr(hash('sha256', $siteId . '|' . (string) ($input['backupPolicyId'] ?? '') . '|' . $desiredGeneration), 0, 16);
            $verificationStatus = $missing ? 'missing' : ($corrupt ? 'corrupt' : 'unverified');
            $pointStatus = $missing ? 'failed' : ($corrupt ? 'failed' : 'succeeded');
            $restorePointResult = [
                'externalId' => $externalId, 'manifestChecksum' => $checksum,
                'sizeBytes' => $missing ? 0 : 1048576 + (int) (hexdec(substr($baseChecksum, 0, 6)) % 8388608),
                'manifest' => ['resourceTypes' => is_array($input['resourceTypes'] ?? null) ? $input['resourceTypes'] : [], 'siteId' => $siteId, 'policyId' => trim((string) ($input['backupPolicyId'] ?? ''))],
                'status' => $pointStatus, 'verificationStatus' => $verificationStatus,
                'generatedAt' => $now, 'expiresAt' => Dates::addSeconds($now, $retentionDays * 86400),
                'immutable' => (bool) ($input['immutable'] ?? true), 'offsite' => (bool) ($input['offsite'] ?? false),
                'missing' => $missing, 'corrupt' => $corrupt,
                'error' => $missing ? 'Provider reported the restore point metadata as missing.' : ($corrupt ? 'Restore point checksum verification failed.' : ''),
            ];
            $observedFacts['restorePoint'] = $restorePointResult;
        }
        if ($type === 'replication.sync') {
            $rpo = max(1, (int) ($input['rpoSeconds'] ?? 900));
            $lagging = $simulate === 'replica_lag';
            $lagSeconds = $lagging ? max(60, $rpo * 2) : max(0, (int) ($input['lastLagSeconds'] ?? 0));
            $replicationResult = [
                'sourceSiteId' => trim((string) ($input['sourceSiteId'] ?? $siteId)),
                'targetSiteIds' => is_array($input['targetSiteIds'] ?? null) ? array_values($input['targetSiteIds']) : [],
                'mode' => trim((string) ($input['mode'] ?? 'async')),
                'rpoSeconds' => $rpo, 'lagSeconds' => $lagSeconds,
                'status' => $lagging ? 'lagging' : 'in_sync',
                'resourceTypes' => is_array($input['resourceTypes'] ?? null) ? $input['resourceTypes'] : [],
                'syncedAt' => $now,
            ];
            $observedFacts['replication'] = $replicationResult;
        }
        if (in_array($type, ['restore.verify', 'restore.drill', 'restore.apply', 'site.failover', 'site.failback'], true)) {
            $checks = in_array($type, ['restore.drill', 'restore.apply', 'site.failover', 'site.failback'], true)
                ? ['checksum', 'manifest', 'boot', 'network', 'dependencies']
                : ['checksum', 'manifest'];
            $recoveryResult = [
                'kind' => match ($type) {
                    'restore.verify' => 'verify', 'restore.drill' => 'drill', 'restore.apply' => 'restore',
                    'site.failover' => 'failover', 'site.failback' => 'failback', default => 'drill',
                },
                'restorePointId' => trim((string) ($input['restorePointId'] ?? '')),
                'sourceSiteId' => trim((string) ($input['sourceSiteId'] ?? $siteId)),
                'targetSiteId' => trim((string) ($input['targetSiteId'] ?? '')),
                'checks' => $simulateFailure ? ['checksum'] : $checks,
                'checksPassed' => !$simulateFailure,
                'observedRpoSeconds' => max(0, (int) ($input['observedRpoSeconds'] ?? 0)),
                'observedRtoSeconds' => max(0, (int) ($input['observedRtoSeconds'] ?? 0)),
                'verifiedAt' => $simulateFailure ? '' : $now,
                'fencedSiteId' => $type === 'site.failover' ? trim((string) ($input['sourceSiteId'] ?? $siteId)) : ($type === 'site.failback' ? trim((string) ($input['sourceSiteId'] ?? $siteId)) : ''),
                'status' => $simulateFailure ? 'failed' : 'succeeded',
            ];
            $observedFacts['recovery'] = $recoveryResult;
        }
        $identityResult = null;
        $consoleKeyResult = null;
        if (in_array($type, ['identity.issue', 'identity.claim', 'identity.rotate'], true)) {
            $targetType = trim((string) ($input['targetType'] ?? 'site_cell'));
            $targetId = trim((string) ($input['targetId'] ?? $resourceId));
            $rotationSerial = max(1, (int) ($input['rotationSerial'] ?? 1));
            $serial = '01' . strtoupper(substr(hash('sha256', $resourceId . '|' . $targetType . '|' . $targetId . '|' . $rotationSerial), 0, 16));
            $subject = 'CN=' . $targetId;
            $issuer = 'CN=Skywriter Local Mock CA';
            $notAfter = Dates::addSeconds($now, 90 * 86400);
            $identityResult = [
                'targetType' => $targetType, 'targetId' => $targetId, 'serial' => $serial,
                'fingerprintSha256' => hash('sha256', 'fp:' . $serial . '|' . $subject . '|' . $issuer),
                'subject' => $subject, 'issuer' => $issuer, 'notBefore' => $now, 'notAfter' => $notAfter,
                'secretRefId' => trim((string) ($input['secretRefId'] ?? '')),
                'keyRef' => trim((string) ($input['keyRef'] ?? '')),
                'rotationSerial' => $rotationSerial, 'status' => $simulateFailure ? 'pending' : 'active',
                'operationType' => $type, 'observedAt' => $now,
            ];
            $observedFacts['identity'] = $identityResult;
        }
        if ($type === 'identity.revoke') {
            $identityResult = [
                'targetType' => trim((string) ($input['targetType'] ?? 'site_cell')),
                'targetId' => trim((string) ($input['targetId'] ?? $resourceId)),
                'status' => $simulateFailure ? 'failed' : 'revoked', 'revokedAt' => $now,
                'reason' => trim((string) ($input['reason'] ?? 'revoked')),
                'operationType' => $type, 'observedAt' => $now,
            ];
            $observedFacts['identity'] = $identityResult;
        }
        if ($type === 'console.key.rotate') {
            $version = max(1, (int) ($input['keyVersion'] ?? 1));
            $keyId = 'csk_' . substr(hash('sha256', $resourceId . '|' . $version), 0, 16);
            $consoleKeyResult = [
                'keyId' => $keyId, 'keyVersion' => $version,
                'fingerprintSha256' => hash('sha256', 'fp:' . $keyId . '|' . $version),
                'secretRefId' => trim((string) ($input['secretRefId'] ?? '')),
                'status' => $simulateFailure ? 'failed' : 'active', 'rotatedAt' => $now,
                'operationType' => $type, 'observedAt' => $now,
            ];
            $observedFacts['consoleSigningKey'] = $consoleKeyResult;
        }
        $ilaResult = null;
        if ($type === 'host.resolve_ila' && !$simulateFailure && !$simulateTimeout) {
            $ilaId = trim((string) ($input['ilaRefId'] ?? ''));
            if ($simulate === 'ila_malformed') {
                $ilaResult = [
                    'id' => 'bad ILA id with spaces',
                    'label' => str_repeat('x', 200),
                    'lastResolvedAt' => 'not-a-timestamp',
                    'token' => 'should-never-persist',
                ];
            } elseif ($ilaId !== '') {
                $ilaResult = [
                    'id' => $ilaId,
                    'label' => 'ILA ' . $ilaId . ' (resolved)',
                    'lastResolvedAt' => $now,
                ];
            }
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
            'observedHostId' => $isVmMigration ? trim((string) ($input['targetHostId'] ?? '')) : '',
            'migration' => $isVmMigration ? ($observedFacts['migration'] ?? []) : [],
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
        if ($restorePointResult !== null) $result['restorePoint'] = $restorePointResult;
        if ($replicationResult !== null) $result['replication'] = $replicationResult;
        if ($recoveryResult !== null) $result['recovery'] = $recoveryResult;
        if ($identityResult !== null) $result['identity'] = $identityResult;
        if ($consoleKeyResult !== null) $result['consoleSigningKey'] = $consoleKeyResult;
        if ($ilaResult !== null) $result['ilaRef'] = $ilaResult;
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
        $now = Dates::now();
        $serial = '01' . strtoupper(substr(hash('sha256', 'site-cell|' . $cellId . '|' . $siteId . '|' . $rotationSerial), 0, 16));
        $subject = 'CN=' . $cellId;
        $issuer = 'CN=Skywriter Local Mock CA';
        $notAfter = Dates::addSeconds($now, 90 * 86400);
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
            'certificate' => [
                'targetType' => 'site_cell', 'targetId' => $cellId, 'serial' => $serial,
                'fingerprintSha256' => hash('sha256', 'fp:' . $serial . '|' . $subject . '|' . $issuer),
                'subject' => $subject, 'issuer' => $issuer, 'notBefore' => $now, 'notAfter' => $notAfter,
                'rotationSerial' => $rotationSerial, 'status' => 'active',
            ],
            'action' => $action,
            'handledAt' => $now,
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

    public function controlPlaneStatus(array $scope = []): array
    {
        $haMode = strtolower(trim((string) ($scope['haMode'] ?? 'leader_standby')));
        $haMode = in_array($haMode, ['single', 'leader_standby'], true) ? $haMode : 'leader_standby';
        $simulate = strtolower(trim((string) ($scope['simulate'] ?? '')));
        $clusterId = trim((string) ($scope['clusterId'] ?? 'local-control')) ?: 'local-control';
        $maxLag = max(0, (int) ($scope['replicaStalenessSeconds'] ?? 60));
        $fenced = $this->fenced || $simulate === 'fenced';
        $fencingState = $fenced ? 'fenced' : $this->fencingState;
        $leaderNodeId = $simulate === 'no_leader' ? '' : $this->leaderNodeId;
        $leaderEpoch = $this->leaderEpoch;
        $fencingToken = SkywriterProviderContract::fencingTokenFor($leaderEpoch, $clusterId);
        $nodes = [
            [
                'nodeId' => $this->leaderNodeId,
                'role' => 'api',
                'status' => $simulate === 'degraded' ? 'degraded' : ($simulate === 'no_leader' ? 'down' : 'healthy'),
                'leader' => $leaderNodeId !== '',
                'replicationLagSeconds' => $simulate === 'degraded' ? max($maxLag + 30, 90) : 0,
                'version' => 'stage2-local-mock',
                'compatibility' => 'compatible',
                'lastHeartbeatAt' => Dates::now(),
            ],
        ];
        if ($haMode === 'leader_standby') {
            $standbyId = $this->leaderNodeId === 'local-control-1' ? 'local-control-2' : 'local-control-1';
            $nodes[] = [
                'nodeId' => $standbyId,
                'role' => 'standby',
                'status' => $simulate === 'no_leader' ? 'healthy' : ($simulate === 'quorum_loss' ? 'down' : 'healthy'),
                'leader' => false,
                'replicationLagSeconds' => $simulate === 'degraded' ? max($maxLag + 15, 45) : 0,
                'version' => 'stage2-local-mock',
                'compatibility' => 'compatible',
                'lastHeartbeatAt' => Dates::now(),
            ];
        }
        $healthy = count(array_filter($nodes, static fn (array $node): bool => $node['status'] === 'healthy'));
        $quorumStatus = 'healthy';
        $readiness = 'ready';
        $readinessMessage = 'Local mock control plane is ready.';
        if ($fenced) {
            $quorumStatus = 'healthy';
            $readiness = 'fenced';
            $readinessMessage = 'The control plane is fenced for operator action.';
        } elseif ($simulate === 'quorum_loss') {
            $quorumStatus = 'quorum_loss';
            $readiness = 'quorum_loss';
            $readinessMessage = 'The control plane has lost quorum.';
        } elseif ($leaderNodeId === '') {
            $quorumStatus = 'no_leader';
            $readiness = 'no_leader';
            $readinessMessage = 'No control-plane leader is elected.';
        } elseif ($simulate === 'degraded') {
            $quorumStatus = 'degraded';
            $readiness = 'degraded';
            $readinessMessage = 'The control-plane standby is lagging behind the leader.';
        }
        $replicationLag = $simulate === 'degraded' ? max($maxLag + 30, 90) : $this->replicationLagSeconds;
        return [
            'provider' => 'local',
            'clusterId' => $clusterId,
            'haMode' => $haMode,
            'leaderNodeId' => $leaderNodeId,
            'leaderEpoch' => $leaderEpoch,
            'fencingToken' => $fencingToken,
            'leaderState' => $leaderNodeId !== '' ? 'leader' : 'unknown',
            'quorumStatus' => $quorumStatus,
            'quorumSize' => $haMode === 'leader_standby' ? 2 : 1,
            'healthyNodes' => $healthy,
            'nodes' => $nodes,
            'replicationLagSeconds' => $replicationLag,
            'replicaStalenessSeconds' => $maxLag,
            'readiness' => $readiness,
            'readinessMessage' => $readinessMessage,
            'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
            'version' => 'stage2-local-mock',
            'compatibility' => 'compatible',
            'fencingState' => $fencingState,
            'fenced' => $fenced,
            'fencingReason' => $fenced ? 'operator_fence' : '',
            'lastFailoverAt' => $this->lastFailoverAt,
            'lastLeaderChangeAt' => $this->lastLeaderChangeAt,
            'lastHeartbeatAt' => Dates::now(),
            'details' => ['deterministic' => true, 'externalDependency' => false],
        ];
    }

    public function failoverControlPlane(array $request = []): array
    {
        $idempotencyKey = trim((string) ($request['idempotencyKey'] ?? ''));
        if ($idempotencyKey !== '' && isset($this->failoverIdempotency[$idempotencyKey])) {
            return $this->failoverIdempotency[$idempotencyKey] + ['idempotentReplay' => true];
        }
        $simulate = strtolower(trim((string) ($request['simulate'] ?? '')));
        if ($simulate === 'quorum_loss') {
            return ['accepted' => false, 'provider' => 'local', 'error' => 'quorum_loss', 'message' => 'A failover requires control-plane quorum.'];
        }
        if ($this->fenced) {
            return ['accepted' => false, 'provider' => 'local', 'error' => 'control_plane_fenced', 'message' => 'The local mock control plane is fenced.'];
        }
        $clusterId = trim((string) ($request['clusterId'] ?? 'local-control')) ?: 'local-control';
        $previousEpoch = $this->leaderEpoch;
        $previousLeader = $this->leaderNodeId;
        $this->leaderEpoch = max($this->leaderEpoch + 1, (int) ($request['leaderEpoch'] ?? 0));
        $this->leaderNodeId = $previousLeader === 'local-control-1' ? 'local-control-2' : 'local-control-1';
        $now = Dates::now();
        $this->lastFailoverAt = $now;
        $this->lastLeaderChangeAt = $now;
        $status = $this->controlPlaneStatus([
            'clusterId' => $clusterId,
            'haMode' => (string) ($request['haMode'] ?? 'leader_standby'),
        ]);
        $result = [
            'accepted' => true,
            'provider' => 'local',
            'clusterId' => $clusterId,
            'previousLeaderEpoch' => $previousEpoch,
            'leaderEpoch' => $this->leaderEpoch,
            'fencingToken' => SkywriterProviderContract::fencingTokenFor($this->leaderEpoch, $clusterId),
            'previousLeaderNodeId' => $previousLeader,
            'leaderNodeId' => $this->leaderNodeId,
            'lastFailoverAt' => $now,
            'lastLeaderChangeAt' => $now,
            'status' => $status,
        ];
        if ($idempotencyKey !== '') {
            $this->failoverIdempotency[$idempotencyKey] = $result;
        }
        return $result;
    }
}
