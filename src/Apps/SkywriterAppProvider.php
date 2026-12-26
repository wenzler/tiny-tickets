<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Data\Json\JsonSkywriterRepository;
use TinyTickets\Domain\DomainDefinitionFactory;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterObservationDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Services\AppTransferContext;
use TinyTickets\Services\AppTransferSection;
use TinyTickets\Services\HttpSkywriterProvider;
use TinyTickets\Services\LocalSkywriterProvider;
use TinyTickets\Services\SkywriterService;
use TinyTickets\Settings\AppSettingsDefinition;
use TinyTickets\Support\StreamHttpTransport;

/** Built-in Skywriter infrastructure control-plane app ownership. */
final class SkywriterAppProvider extends AbstractAppRuntimeProvider
{
    public function appId(): string
    {
        return 'skywriter';
    }

    public function storageFilePrefixes(): array
    {
        return ['skywriter_'];
    }

    public function documents(): array
    {
        $files = [
            'skywriter_operations.json',
            'skywriter_observations.json',
            'skywriter_callback_receipts.json',
            'skywriter_settings.json',
        ];
        $documents = [];
        foreach ($files as $file) {
            $documents[$file] = $this->doc($file);
        }
        return $documents;
    }

    public function domainEvents(): array
    {
        $defs = [];
        $events = [
            'site.created' => ['skywriter_site', 'siteId', 'siteName', ['status', 'location', 'desiredGeneration', 'observedGeneration']],
            'site.updated' => ['skywriter_site', 'siteId', 'siteName', ['status', 'location', 'desiredGeneration', 'observedGeneration']],
            'site.deleted' => ['skywriter_site', 'siteId', 'siteName', ['status', 'desiredGeneration', 'observedGeneration']],
            'cluster.created' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'status', 'desiredGeneration']],
            'cluster.updated' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'status', 'desiredGeneration']],
            'cluster.deleted' => ['skywriter_cluster', 'clusterId', 'clusterName', ['siteId', 'status', 'desiredGeneration']],
            'host.created' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'clusterId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'host.updated' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'clusterId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'host.deleted' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'clusterId', 'state', 'observedState', 'desiredGeneration', 'observedGeneration']],
            'host.transitioned' => ['skywriter_kvm_host', 'hostId', 'hostName', ['siteId', 'previousState', 'state', 'operationType', 'desiredGeneration', 'observedGeneration', 'approvalRef']],
            'host_image.created' => ['skywriter_host_image', 'imageId', 'imageName', ['version', 'format', 'active']],
            'host_image.updated' => ['skywriter_host_image', 'imageId', 'imageName', ['version', 'format', 'active']],
            'host_image.deleted' => ['skywriter_host_image', 'imageId', 'imageName', ['version', 'format', 'active']],
            'host_config.created' => ['skywriter_host_config', 'configId', 'configName', ['siteId', 'bootMode']],
            'host_config.updated' => ['skywriter_host_config', 'configId', 'configName', ['siteId', 'bootMode']],
            'host_config.deleted' => ['skywriter_host_config', 'configId', 'configName', ['siteId', 'bootMode']],
            'operation.created' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration']],
            'operation.succeeded' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'observedGeneration']],
            'operation.failed' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'observedGeneration']],
            'operation.cancelled' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'siteId', 'resourceType', 'resourceId', 'desiredGeneration', 'observedGeneration']],
            'operation.retried' => ['skywriter_operation', 'operationId', 'operationType', ['type', 'status', 'previousOperationId', 'siteId', 'desiredGeneration']],
            'observation.recorded' => ['skywriter_observation', 'observationId', 'resourceId', ['state', 'resourceType', 'siteId', 'operationId', 'desiredGeneration', 'observedGeneration']],
            'provider.usage_received' => ['skywriter_usage', 'receiptId', 'scope', ['recordCount', 'periodStart', 'periodEnd']],
            'provider.heartbeat' => ['skywriter_site', 'siteId', 'siteId', ['status', 'observedAt']],
        ];
        foreach ($events as $type => [$entityType, $idKey, $refKey, $detailKeys]) {
            $outcome = $type === 'operation.failed' ? 'error' : ($type === 'observation.recorded' || $type === 'operation.created' ? 'info' : 'success');
            $defs[] = DomainDefinitionFactory::event('skywriter', $type, $entityType, $idKey, $refKey);
            $defs[] = DomainDefinitionFactory::audit('skywriter', $type, $entityType, $idKey, $refKey, $detailKeys, $outcome);
        }
        return $defs;
    }

    public function modules(): array
    {
        return [new \TinyTickets\Modules\SkywriterModule()];
    }

    public function operations(): array
    {
        $callback = static fn (string $kind): \Closure => static function (App $app, AuthContextDTO $ctx, string $callingApp, array $params) use ($kind): array {
            $payload = [];
            foreach ($params as $key => $value) {
                if (!str_starts_with((string) $key, '_')) {
                    $payload[(string) $key] = $value;
                }
            }
            return $app->skywriterService->ingestProviderCallback(
                $kind,
                $ctx,
                $payload,
                (string) ($params['_idempotencyKey'] ?? ''),
                (string) ($params['_correlationId'] ?? '')
            );
        };
        $op = static fn (string $kind, string $scope, string $description): AppProviderOperation => new AppProviderOperation(
            provider: 'skywriter',
            name: 'provider.' . $kind,
            handler: $callback($kind),
            scopes: [$scope],
            actorless: true,
            mutating: true,
            idempotent: true,
            httpMethod: 'POST',
            path: '/api/skywriter/provider/' . $kind,
            successStatus: 200,
            description: $description,
        );
        return [
            $op('observed', 'provider.observed', 'Ingest a bounded observed-state projection from the Skywriter control plane.'),
            $op('operations', 'provider.operations', 'Ingest an operation status transition/result from the Skywriter control plane.'),
            $op('usage', 'provider.usage', 'Ingest bounded usage records/summaries from the Skywriter usage worker (stage 1 receipt only).'),
            $op('heartbeat', 'provider.heartbeat', 'Ingest a Skywriter control/site heartbeat summary.'),
        ];
    }

    public function registerRepositories(App $app): void
    {
        $app->skywriterRepo = new JsonSkywriterRepository($app->store, $app->platformControl);
    }

    public function registerServices(App $app): void
    {
        $httpProviderFactory = static function (array $settings): SkywriterProviderInterface {
            $transport = new StreamHttpTransport(
                max(1, min(30, (int) ($settings['timeoutSeconds'] ?? 10))),
                max(1024, min(1_048_576, (int) ($settings['maxResponseBytes'] ?? 1_048_576)))
            );
            return new HttpSkywriterProvider(
                (string) ($settings['baseUrl'] ?? ''),
                $transport,
                HttpSkywriterProvider::optionsFromSettings($settings)
            );
        };
        $app->skywriterService = new SkywriterService(
            $app->skywriterRepo,
            new LocalSkywriterProvider(),
            $app->itsm,
            $app->workspacePlugins,
            $app->appSettings,
            $app->authorization,
            $app->domainEvents,
            $app->domainAuditService,
            $app->readOnly,
            $httpProviderFactory,
            $app->appGrants
        );
    }

    public function appSettings(App $app): array
    {
        return [
            new AppSettingsDefinition(
                id: 'skywriter_settings',
                appId: 'skywriter',
                file: 'skywriter_settings.json',
                fields: [
                    'providerMode' => [
                        'type' => 'enum',
                        'options' => ['local', 'http'],
                        'default' => 'local',
                        'storage_key' => 'providerMode',
                    ],
                    'baseUrl' => ['type' => 'string', 'default' => '', 'max' => 500, 'storage_key' => 'baseUrl'],
                    'allowedHosts' => ['type' => 'string_list', 'default' => [], 'storage_key' => 'allowedHosts'],
                    'verifyTls' => ['type' => 'bool', 'default' => true, 'storage_key' => 'verifyTls'],
                    'mtlsCertPath' => ['type' => 'string', 'default' => '', 'max' => 255, 'storage_key' => 'mtlsCertPath'],
                    'mtlsKeyPath' => ['type' => 'string', 'default' => '', 'max' => 255, 'storage_key' => 'mtlsKeyPath'],
                    'caCertPath' => ['type' => 'string', 'default' => '', 'max' => 255, 'storage_key' => 'caCertPath'],
                    'timeoutSeconds' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 30, 'storage_key' => 'timeoutSeconds'],
                    'maxResponseBytes' => ['type' => 'int', 'default' => 1048576, 'min' => 1024, 'max' => 1048576, 'storage_key' => 'maxResponseBytes'],
                    'retryCount' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 5, 'storage_key' => 'retryCount'],
                    'billingMode' => [
                        'type' => 'enum',
                        'options' => ['disabled'],
                        'default' => 'disabled',
                        'storage_key' => 'billingMode',
                    ],
                ],
                permissions: ['read' => 'app:skywriter:view', 'manage' => 'app:skywriter:settings.manage'],
                defaultDocumentLabel: 'Skywriter settings',
                customValidator: static function (array $doc): array {
                    $errors = [];
                    $mode = (string) ($doc['providerMode'] ?? 'local');
                    $baseUrl = trim((string) ($doc['baseUrl'] ?? ''));
                    $allowedHosts = is_array($doc['allowedHosts'] ?? null) ? $doc['allowedHosts'] : [];
                    if (count($allowedHosts) > 50) {
                        $errors['allowedHosts'] = 'Up to 50 allowed provider hosts can be configured.';
                    } else {
                        foreach ($allowedHosts as $hostPattern) {
                            $value = strtolower(trim((string) $hostPattern));
                            if ($value === '' || preg_match('/^(\*\.)?[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $value) !== 1) {
                                $errors['allowedHosts'] = 'Enter valid provider host names such as skywriter-control.example.';
                                break;
                            }
                        }
                    }
                    if ($baseUrl !== '') {
                        $parts = @parse_url($baseUrl);
                        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                            $errors['baseUrl'] = 'Enter a valid absolute HTTPS provider URL.';
                        } elseif (strtolower((string) $parts['scheme']) !== 'https') {
                            $errors['baseUrl'] = 'The Skywriter provider base URL must use HTTPS.';
                        } elseif (isset($parts['user']) || isset($parts['pass'])) {
                            $errors['baseUrl'] = 'The provider URL must not contain embedded credentials.';
                        } elseif (isset($parts['query']) || isset($parts['fragment'])) {
                            $errors['baseUrl'] = 'The provider base URL must not contain a query string or fragment.';
                        } elseif (strlen($baseUrl) > 500) {
                            $errors['baseUrl'] = 'The provider base URL must be 500 characters or fewer.';
                        } else {
                            $host = strtolower(rtrim((string) $parts['host'], '.'));
                            if ($allowedHosts !== []) {
                                $matched = false;
                                foreach ($allowedHosts as $pattern) {
                                    $pattern = strtolower(rtrim(trim((string) $pattern), '.'));
                                    if ($pattern === $host || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)) && $host !== substr($pattern, 2))) {
                                        $matched = true;
                                        break;
                                    }
                                }
                                if (!$matched) {
                                    $errors['baseUrl'] = 'The provider host must be listed in the allowed provider hosts.';
                                }
                            }
                        }
                    }
                    if ($mode === 'http' && $baseUrl === '') {
                        $errors['baseUrl'] = 'Enter the provider base URL for remote HTTP mode.';
                    }
                    $pathPattern = '#^/[A-Za-z0-9._/-]{1,250}$#';
                    foreach (['mtlsCertPath', 'mtlsKeyPath', 'caCertPath'] as $pathField) {
                        $pathValue = trim((string) ($doc[$pathField] ?? ''));
                        if ($pathValue === '') {
                            continue;
                        }
                        if (preg_match($pathPattern, $pathValue) !== 1 || str_contains($pathValue, '..')) {
                            $errors[$pathField] = 'Enter an absolute path inside the container without ".." segments.';
                        }
                    }
                    $certPath = trim((string) ($doc['mtlsCertPath'] ?? ''));
                    $keyPath = trim((string) ($doc['mtlsKeyPath'] ?? ''));
                    if (($certPath === '') !== ($keyPath === '')) {
                        $errors[$certPath === '' ? 'mtlsCertPath' : 'mtlsKeyPath'] = 'Set both the client certificate and client key paths, or leave both empty.';
                    }
                    return $errors;
                },
                exportPolicy: 'include',
                audit: true,
                writeTimestamps: true,
                metadata: ['schema' => 'skywriter-settings-v1'],
                authorize: static function (\TinyTickets\Dto\AuthContextDTO $ctx, string $operation): bool {
                    $manage = $ctx->isMasterAdmin()
                        || $ctx->isPlatformAdmin()
                        || $ctx->tenantCan('core:admin.tenant')
                        || $ctx->can('app:skywriter:settings.manage');
                    if ($operation === 'manage') {
                        return $manage;
                    }
                    return $manage || $ctx->can('app:skywriter:view') || $ctx->can('app:skywriter:settings.read');
                },
            ),
        ];
    }

    public function transferSections(): array
    {
        return [
            'skywriterSettings' => new AppTransferSection(
                name: 'skywriterSettings',
                phase: 'blueprint',
                fullOnly: false,
                transactionsOnly: false,
                idField: null,
                setTenantId: false,
                export: static function (App $app, string $tenantId, bool $full = false): array {
                    $row = $app->appSettings->export($tenantId, 'skywriter_settings');
                    return $row === [] ? [] : [$row];
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->appSettings->import($ctx->realTenant(), 'skywriter_settings', $row);
                },
            ),
            'skywriterOperations' => new AppTransferSection(
                name: 'skywriterOperations',
                phase: 'transactions',
                fullOnly: true,
                idPrefix: 'swop',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterOperationDTO $operation): array => $operation->toArray(),
                    $app->skywriterRepo->operationsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $raw['requestedBy'] = $this->mapId($raw['requestedBy'] ?? null, $ctx->maps['user']) ?? '';
                    $raw['providerOperationId'] = '';
                    $raw['input'] = is_array($raw['input'] ?? null) ? $raw['input'] : [];
                    $raw['result'] = is_array($raw['result'] ?? null) ? $raw['result'] : [];
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveOperation(SkywriterOperationDTO::fromArray($row));
                },
            ),
            'skywriterObservations' => new AppTransferSection(
                name: 'skywriterObservations',
                phase: 'transactions',
                fullOnly: true,
                dependsOn: ['skywriterOperations'],
                idPrefix: 'swobs',
                setTenantId: true,
                export: static fn (App $app, string $tenantId, bool $full = false): array => array_map(
                    static fn (SkywriterObservationDTO $observation): array => $observation->toArray(),
                    $app->skywriterRepo->observationsForTenant($tenantId)
                ),
                prepare: function (array $raw, AppTransferContext $ctx): array {
                    $oldOperationId = isset($raw['operationId']) && is_string($raw['operationId']) ? $raw['operationId'] : '';
                    if ($oldOperationId !== '') {
                        $raw['operationId'] = $ctx->plannedIds['skywriterOperations'][$oldOperationId] ?? null;
                    }
                    $raw['observed'] = is_array($raw['observed'] ?? null) ? $raw['observed'] : [];
                    return $raw;
                },
                save: static function (array $row, AppTransferContext $ctx): void {
                    $ctx->app->skywriterRepo->saveObservation(SkywriterObservationDTO::fromArray($row));
                },
            ),
        ];
    }
}
