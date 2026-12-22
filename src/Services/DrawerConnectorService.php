<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;
use TinyTickets\Support\DrawerConnectorHttpTransport;
use TinyTickets\Support\DrawerConnectorSecurity;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Input;

/**
 * Admin-managed external Doc Drawer connectors (Jira, generic HTTP JSON and
 * sanitized HTML) with encrypted credentials, SSRF/rate/size guards, server-side
 * proxy execution, snapshot/live embed blocks, audit and tenant lifecycle.
 */
final class DrawerConnectorService
{
    private const FILE = 'drawer_connectors.json';
    private const DOC = ['version' => 1, 'items' => []];
    private const AUDIT_FILE = 'drawer_connector_audit.json';
    private const AUDIT_DOC = ['version' => 1, 'items' => []];
    private const USAGE_FILE = 'drawer_connector_usage.json';
    private const USAGE_DOC = ['version' => 1, 'items' => []];
    private const MANAGE_PERMISSION = 'app:doc_drawer:drawer.manage';
    private const CREDENTIAL_FIELDS = ['token', 'username', 'password', 'apiKey'];

    /** @var array<string, mixed> */
    private array $security;
    private HttpTransportInterface $transport;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ItsmConfig $config,
        private readonly UserRepositoryInterface $users,
        private readonly DrawerRepositoryInterface $drawers,
        private readonly DrawerAccessService $access,
        ?HttpTransportInterface $transport = null,
        ?array $securityOverride = null,
        private readonly ?DrawerBuiltinConnectorService $builtin = null,
    ) {
        $this->security = DrawerConnectorSecurity::load($config->all(), $securityOverride);
        $this->transport = $transport ?? new DrawerConnectorHttpTransport(
            (int) $this->security['timeoutSeconds'],
            (int) $this->security['maxResponseBytes']
        );
    }

    /** @return array<string, mixed> */
    public function securitySummary(): array
    {
        return [
            'requireHttps' => $this->security['requireHttps'],
            'allowInsecureHttp' => $this->security['allowInsecureHttp'],
            'allowPrivateNetworks' => $this->security['allowPrivateNetworks'],
            'allowedRequestHeaders' => $this->security['allowedRequestHeaders'],
            'allowedApiKeyHeaders' => $this->security['allowedApiKeyHeaders'],
            'timeoutSeconds' => $this->security['timeoutSeconds'],
            'maxResponseBytes' => $this->security['maxResponseBytes'],
            'maxRows' => $this->security['maxRows'],
            'maxColumns' => $this->security['maxColumns'],
            'rateLimitPerMinute' => $this->security['rateLimitPerMinute'],
        ];
    }

    /** @return array<string, mixed> */
    public function listConnectors(AuthContextDTO $ctx, bool $includeInactive = true): array
    {
        $this->requireManage($ctx);
        $rows = [];
        foreach ($this->connectorsForTenant($ctx->tenant->id) as $connector) {
            if (!$includeInactive && empty($connector['active'])) {
                continue;
            }
            $rows[] = $this->publicConnector($connector);
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
        return [
            'connectors' => $rows,
            'total' => count($rows),
            'permissions' => ['canManage' => true],
            'security' => $this->securitySummary(),
        ];
    }

    /** Active connector metadata for embedding/options (no base URL or credentials). */
    public function connectorOptions(AuthContextDTO $ctx): array
    {
        if (!$ctx->canAny(['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'])) {
            throw HttpException::forbidden('You do not have permission to list Doc Drawer connectors.');
        }
        $rows = [];
        foreach ($this->connectorsForTenant($ctx->tenant->id) as $connector) {
            if (empty($connector['active'])) {
                continue;
            }
            $operations = [];
            foreach ((array) ($connector['operations'] ?? []) as $operation) {
                if (!is_array($operation)) {
                    continue;
                }
                $operations[] = [
                    'id' => (string) ($operation['id'] ?? ''),
                    'label' => (string) ($operation['label'] ?? $operation['id'] ?? ''),
                    'requiredParams' => array_values(array_map('strval', is_array($operation['requiredParams'] ?? null) ? $operation['requiredParams'] : [])),
                    'allowedParams' => array_values(array_map('strval', is_array($operation['allowedParams'] ?? null) ? $operation['allowedParams'] : [])),
                ];
            }
            $rows[] = [
                'id' => (string) $connector['id'],
                'name' => (string) $connector['name'],
                'type' => (string) $connector['type'],
                'description' => (string) ($connector['description'] ?? ''),
                'operations' => $operations,
            ];
        }
        if ($this->builtin !== null) {
            $rows = array_merge($this->builtin->options(), $rows);
        }
        return ['connectors' => $rows, 'total' => count($rows)];
    }

    /** @return array<string, mixed> */
    public function showConnector(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        return $this->publicConnector($this->findConnectorOrFail($ctx->tenant->id, $id));
    }

    /** @return array<string, mixed> */
    public function createConnector(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $normalized = $this->validateConnectorInput($ctx->tenant->id, $input, null, $errors);
        if ($normalized['name'] !== '') {
            foreach ($this->connectorsForTenant($ctx->tenant->id) as $existing) {
                if (strcasecmp((string) ($existing['name'] ?? ''), $normalized['name']) === 0) {
                    $errors['name'] = 'A connector with this name already exists.';
                    break;
                }
            }
        }
        $credentialCiphertext = null;
        if ($errors === []) {
            $credentialCiphertext = $this->resolveCredentialCiphertext($normalized['authMode'], null, null, $input, $errors);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $connector = array_merge($normalized, [
            'id' => Ids::new('dcon'),
            'tenantId' => $ctx->tenant->id,
            'credentialCiphertext' => $credentialCiphertext,
            'createdById' => $ctx->user->id,
            'createdByName' => $ctx->user->name,
            'createdAt' => $now,
            'updatedById' => $ctx->user->id,
            'updatedByName' => $ctx->user->name,
            'updatedAt' => $now,
            'lastTest' => null,
        ]);
        $this->saveConnectorRow($connector);
        $this->appendAudit($ctx->tenant->id, [
            'action' => 'connector_created',
            'connectorId' => $connector['id'],
            'connectorName' => $connector['name'],
            'connectorType' => $connector['type'],
            'ok' => true,
            'summary' => sprintf('Connector "%s" created (%s).', $connector['name'], $connector['type']),
            'byId' => $ctx->user->id,
            'byName' => $ctx->user->name,
        ]);
        return $this->publicConnector($connector);
    }

    /** @return array<string, mixed> */
    public function updateConnector(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findConnectorOrFail($ctx->tenant->id, $id);
        $errors = [];
        $normalized = $this->validateConnectorInput($ctx->tenant->id, $input, $existing, $errors);
        if ($normalized['name'] !== '' && strcasecmp($normalized['name'], (string) $existing['name']) !== 0) {
            foreach ($this->connectorsForTenant($ctx->tenant->id) as $other) {
                if (($other['id'] ?? null) !== $id && strcasecmp((string) ($other['name'] ?? ''), $normalized['name']) === 0) {
                    $errors['name'] = 'A connector with this name already exists.';
                    break;
                }
            }
        }
        $credentialCiphertext = $existing['credentialCiphertext'] ?? null;
        if ($errors === []) {
            $existingForMode = $normalized['authMode'] === (string) ($existing['authMode'] ?? '') ? ($existing['credentialCiphertext'] ?? null) : null;
            if ($normalized['authMode'] === 'none') {
                $credentialCiphertext = null;
            } else {
                $credentialCiphertext = $this->resolveCredentialCiphertext($normalized['authMode'], $existingForMode, $existing, $input, $errors);
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $connector = array_merge($existing, $normalized, [
            'tenantId' => $ctx->tenant->id,
            'credentialCiphertext' => $credentialCiphertext,
            'updatedById' => $ctx->user->id,
            'updatedByName' => $ctx->user->name,
            'updatedAt' => $now,
        ]);
        $this->saveConnectorRow($connector);
        $this->appendAudit($ctx->tenant->id, [
            'action' => 'connector_updated',
            'connectorId' => $connector['id'],
            'connectorName' => $connector['name'],
            'connectorType' => $connector['type'],
            'ok' => true,
            'summary' => sprintf('Connector "%s" configuration updated.', $connector['name']),
            'byId' => $ctx->user->id,
            'byName' => $ctx->user->name,
        ]);
        return $this->publicConnector($connector);
    }

    /** @return array<string, mixed> */
    public function deleteConnector(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $connector = $this->findConnectorOrFail($ctx->tenant->id, $id);
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($ctx, $id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter($items, static fn (mixed $row): bool => !(is_array($row) && ($row['tenantId'] ?? null) === $ctx->tenant->id && ($row['id'] ?? null) === $id)));
        }, self::DOC);
        $this->appendAudit($ctx->tenant->id, [
            'action' => 'connector_deleted',
            'connectorId' => $id,
            'connectorName' => (string) $connector['name'],
            'connectorType' => (string) $connector['type'],
            'ok' => true,
            'summary' => sprintf('Connector "%s" deleted.', (string) $connector['name']),
            'byId' => $ctx->user->id,
            'byName' => $ctx->user->name,
        ]);
        return ['deleted' => true, 'id' => $id];
    }

    /** @return array<string, mixed> */
    public function testConnector(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $connector = $this->findConnectorOrFail($ctx->tenant->id, $id);
        $operationId = trim((string) ($input['operation'] ?? ''));
        if ($operationId === '') {
            $first = $connector['operations'][0]['id'] ?? '';
            $operationId = (string) $first;
        }
        $params = is_array($input['params'] ?? null) ? $input['params'] : [];
        try {
            $entries = $this->executeConnectorSnapshot($ctx, $connector, $operationId, $params, 'test', null);
            $this->updateLastTest($ctx->tenant->id, $id, ['at' => Dates::now(), 'ok' => true, 'operation' => $operationId, 'rowCount' => $this->payloadRowCount($entries['payload'])]);
            return $entries + ['lastTest' => ['at' => Dates::now(), 'ok' => true, 'operation' => $operationId, 'rowCount' => $this->payloadRowCount($entries['payload'])]];
        } catch (HttpException $e) {
            $message = mb_substr($e->getMessage(), 0, 300);
            $this->updateLastTest($ctx->tenant->id, $id, ['at' => Dates::now(), 'ok' => false, 'operation' => $operationId, 'message' => $message, 'errorCode' => $e->errorCode]);
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    public function invokeForNode(AuthContextDTO $ctx, string $nodeId, string $connectorId, array $input = []): array
    {
        $node = $this->drawers->findNode($ctx->tenant->id, $nodeId);
        if ($node === null) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        $drawer = $this->drawers->findDrawer($ctx->tenant->id, $node->drawerId);
        if ($drawer === null) {
            throw HttpException::notFound('Drawer not found.', 'drawer_not_found');
        }
        $this->access->requireView($ctx, $drawer);
        $nodes = $this->drawers->nodesForDrawer($ctx->tenant->id, $drawer->id);
        $perms = $this->access->nodePermissions($ctx, $drawer, $nodes, $node);
        if (empty($perms['view'])) {
            throw HttpException::forbidden('You do not have permission to view this document.');
        }
        if ($node->archived) {
            throw HttpException::notFound('Document node not found.', 'drawer_node_not_found');
        }
        $canSeeDrafts = $perms['edit'] || $perms['review'] || $perms['publish'] || $perms['manage'];
        if ($node->type === 'page' && !$canSeeDrafts && $node->publishedRevisionId === null) {
            throw HttpException::notFound('Document has not been published yet.', 'drawer_page_unpublished');
        }
        $operationId = trim((string) ($input['operation'] ?? ''));
        $params = is_array($input['params'] ?? null) ? $input['params'] : [];
        if ($this->builtin !== null && $this->builtin->isBuiltIn($connectorId)) {
            $entry = $this->executeBuiltinSnapshot($ctx, $connectorId, $operationId !== '' ? $operationId : 'items', $params, 'live', $node->id);
            $entry['mode'] = 'live';
            $entry['key'] = null;
            return $entry;
        }
        if (str_starts_with($connectorId, 'scope_crepe.')) {
            throw HttpException::notFound('Connector not found.', 'drawer_connector_not_found');
        }
        $connector = $this->findConnectorOrFail($ctx->tenant->id, $connectorId);
        if (empty($connector['active'])) {
            throw HttpException::conflict('This connector is inactive.', 'drawer_connector_inactive');
        }
        $entry = $this->executeConnectorSnapshot($ctx, $connector, $operationId, $params, 'live', $node->id);
        $entry['mode'] = 'live';
        $entry['key'] = null;
        return $entry;
    }

    /**
     * Parse connector blocks and prepare immutable snapshots for snapshot-mode
     * embeds. Live-mode blocks are validated but not fetched at save time.
     *
     * @return array<int, array<string, mixed>>
     */
    public function snapshotEmbeds(AuthContextDTO $ctx, string $markdown, string $nodeId): array
    {
        $parsed = self::parseConnectorEmbeds($markdown);
        if ($parsed['errors'] !== []) {
            throw HttpException::validation(['markdown' => $parsed['errors'][0]]);
        }
        $snapshots = [];
        foreach ($parsed['blocks'] as $block) {
            if ($block['mode'] !== 'snapshot') {
                continue;
            }
            if ($this->builtin !== null && $this->builtin->isBuiltIn($block['connector'])) {
                try {
                    $entry = $this->executeBuiltinSnapshot($ctx, $block['connector'], $block['operation'], $block['params'], 'snapshot', $nodeId);
                } catch (HttpException $e) {
                    throw HttpException::validation(['markdown' => sprintf('Connector snapshot failed for "%s": %s', $block['title'] ?: $block['connector'], $e->getMessage())]);
                }
            } elseif (str_starts_with($block['connector'], 'scope_crepe.')) {
                throw HttpException::validation(['markdown' => sprintf('Connector snapshot failed for "%s": unknown built-in connector.', $block['title'] ?: $block['connector'])]);
            } else {
                $connector = $this->findConnectorOrFail($ctx->tenant->id, $block['connector']);
                if (empty($connector['active'])) {
                    throw HttpException::validation(['markdown' => sprintf('Connector "%s" is inactive and cannot snapshot %s.', (string) $connector['name'], $block['title'] ?: $block['operation'])]);
                }
                try {
                    $entry = $this->executeConnectorSnapshot($ctx, $connector, $block['operation'], $block['params'], 'snapshot', $nodeId);
                } catch (HttpException $e) {
                    throw HttpException::validation(['markdown' => sprintf('Connector snapshot failed for "%s": %s', $block['title'] ?: (string) $connector['name'], $e->getMessage())]);
                }
            }
            $entry['key'] = 'line:' . $block['line'];
            $entry['title'] = $block['title'] !== '' ? $block['title'] : (string) ($entry['title'] ?? $connector['name']);
            $entry['params'] = $block['params'];
            $snapshots[] = $entry;
        }
        return $snapshots;
    }

    public function assertEmbedsValid(string $markdown): void
    {
        $parsed = self::parseConnectorEmbeds($markdown);
        if ($parsed['errors'] !== []) {
            throw HttpException::validation(['markdown' => $parsed['errors'][0]]);
        }
    }

    /**
     * @return array{blocks:array<int,array<string,mixed>>,errors:string[]}
     */
    public static function parseConnectorEmbeds(string $markdown): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $blocks = [];
        $errors = [];
        $fenceChar = null;
        foreach ($lines as $index => $line) {
            $trimmed = trim((string) $line);
            if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $fenceMatch) === 1) {
                $char = $fenceMatch[1][0];
                if ($fenceChar === null) {
                    $fenceChar = $char;
                } elseif ($fenceChar === $char) {
                    $fenceChar = null;
                }
                continue;
            }
            if ($fenceChar !== null || !str_starts_with($trimmed, ':::connector')) {
                continue;
            }
            $lineNo = $index + 1;
            $rest = trim(substr($trimmed, strlen(':::connector')));
            if ($rest === '' || $rest[0] !== '{' || substr($rest, -1) !== '}') {
                $errors[] = sprintf('Line %d: connector embed must use :::connector{"connector":"...","operation":"..."}.', $lineNo);
                continue;
            }
            $config = json_decode($rest, true);
            if (!is_array($config)) {
                $errors[] = sprintf('Line %d: connector embed configuration must be valid JSON.', $lineNo);
                continue;
            }
            $connectorId = trim((string) ($config['connector'] ?? ''));
            if ($connectorId === '' || preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $connectorId) !== 1) {
                $errors[] = sprintf('Line %d: connector embed requires a valid connector id.', $lineNo);
                continue;
            }
            $isBuiltInShape = str_starts_with($connectorId, 'scope_crepe.');
            $operation = trim((string) ($config['operation'] ?? ''));
            if ($operation === '' && $isBuiltInShape) {
                $operation = 'items';
            }
            if ($operation === '' || preg_match('/^[A-Za-z0-9_-]{1,60}$/', $operation) !== 1) {
                $errors[] = sprintf('Line %d: connector embed requires a valid operation id.', $lineNo);
                continue;
            }
            if ($isBuiltInShape && !in_array($operation, ['items', 'default'], true)) {
                $errors[] = sprintf('Line %d: built-in Scope Crepe connectors use operation items.', $lineNo);
                continue;
            }
            $mode = strtolower(trim((string) ($config['mode'] ?? 'snapshot')));
            if (!in_array($mode, ['snapshot', 'live'], true)) {
                $errors[] = sprintf('Line %d: connector embed mode must be snapshot or live.', $lineNo);
                continue;
            }
            $title = isset($config['title']) ? trim((string) $config['title']) : '';
            if (mb_strlen($title) > 200) {
                $errors[] = sprintf('Line %d: connector embed title must be 200 characters or fewer.', $lineNo);
                continue;
            }
            $params = [];
            $reservedConfigKeys = ['connector', 'operation', 'mode', 'title', 'params'];
            foreach ($config as $key => $value) {
                if (!is_string($key) || in_array($key, $reservedConfigKeys, true)) {
                    continue;
                }
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $key) || !is_scalar($value)) {
                    $errors[] = sprintf('Line %d: connector embed contains an invalid top-level filter/param.', $lineNo);
                    continue 2;
                }
                if ($isBuiltInShape) {
                    $params[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
            if (array_key_exists('params', $config) && $config['params'] !== null) {
                if (!is_array($config['params']) || array_is_list($config['params'])) {
                    $errors[] = sprintf('Line %d: connector embed params must be a JSON object.', $lineNo);
                    continue;
                }
                foreach ($config['params'] as $key => $value) {
                    if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $key) !== 1) {
                        $errors[] = sprintf('Line %d: connector embed params contain an invalid key.', $lineNo);
                        continue 2;
                    }
                    if (!is_scalar($value)) {
                        $errors[] = sprintf('Line %d: connector embed params must be scalar values.', $lineNo);
                        continue 2;
                    }
                    $params[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                }
            }
            if (count($params) > 30) {
                $errors[] = sprintf('Line %d: connector embed accepts at most 30 params.', $lineNo);
                continue;
            }
            $blocks[] = ['line' => $lineNo, 'connector' => $connectorId, 'operation' => $operation, 'mode' => $mode, 'title' => $title, 'params' => $params];
        }
        return ['blocks' => $blocks, 'errors' => $errors];
    }

    /** @param array<string, string> $connectorMap */
    public static function rewriteConnectorIds(string $markdown, array $connectorMap): string
    {
        $rewritten = preg_replace_callback('/^([ \t]*:::[ \t]*connector[ \t]*)(\{[^\r\n]*\})([ \t]*)$/m', static function (array $match) use ($connectorMap): string {
            $config = json_decode($match[2], true);
            if (!is_array($config) || !is_string($config['connector'] ?? null) || !isset($connectorMap[$config['connector']])) {
                return $match[0];
            }
            $config['connector'] = $connectorMap[$config['connector']];
            return $match[1] . (string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . $match[3];
        }, $markdown);
        return is_string($rewritten) ? $rewritten : $markdown;
    }

    /** @return array<string, mixed> */
    public function listAudit(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireManage($ctx);
        $connectorFilter = trim((string) ($params['connectorId'] ?? ''));
        $limit = max(1, min(200, (int) ($params['limit'] ?? 100)));
        $rows = [];
        foreach (array_reverse($this->auditRowsForTenant($ctx->tenant->id)) as $row) {
            if ($connectorFilter !== '' && ($row['connectorId'] ?? null) !== $connectorFilter) {
                continue;
            }
            $rows[] = $row;
            if (count($rows) >= $limit) {
                break;
            }
        }
        return ['items' => $rows, 'total' => count($rows)];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportConnectorsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->connectorsForTenant($tenantId) as $connector) {
            unset($connector['credentialCiphertext'], $connector['credentials']);
            $connector['credentialsStripped'] = true;
            $out[] = $connector;
        }
        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $userMap
     * @param array<string, string> $connectorMap
     */
    public function importConnectors(array $rows, string $tenantId, array $userMap, array $connectorMap, bool $dry = false): int
    {
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $newId = $connectorMap[$raw['id']] ?? Ids::new('dcon');
            $now = Dates::now();
            $connector = [
                'id' => $newId,
                'tenantId' => $tenantId,
                'name' => (string) ($raw['name'] ?? 'Imported connector'),
                'type' => (string) ($raw['type'] ?? 'http_json'),
                'description' => (string) ($raw['description'] ?? ''),
                'baseUrl' => (string) ($raw['baseUrl'] ?? ''),
                'authMode' => (string) ($raw['authMode'] ?? 'none'),
                'apiKeyHeader' => (string) ($raw['apiKeyHeader'] ?? ''),
                'headers' => is_array($raw['headers'] ?? null) ? $raw['headers'] : [],
                'operations' => is_array($raw['operations'] ?? null) ? array_values($raw['operations']) : [],
                'rateLimitPerMinute' => max(1, min(600, (int) ($raw['rateLimitPerMinute'] ?? $this->security['rateLimitPerMinute']))),
                'active' => (bool) ($raw['active'] ?? true),
                'credentialCiphertext' => null,
                'lastTest' => null,
                'createdById' => $this->mapId($raw['createdById'] ?? null, $userMap),
                'createdByName' => (string) ($raw['createdByName'] ?? ''),
                'createdAt' => (string) ($raw['createdAt'] ?? $now),
                'updatedById' => $this->mapId($raw['updatedById'] ?? null, $userMap),
                'updatedByName' => (string) ($raw['updatedByName'] ?? ''),
                'updatedAt' => (string) ($raw['updatedAt'] ?? $now),
            ];
            $count++;
            if (!$dry) {
                $this->saveConnectorRow($connector);
            }
        }
        return $count;
    }

    /** @return array<string, mixed> */
    private function executeBuiltinSnapshot(AuthContextDTO $ctx, string $connectorId, string $operationId, array $params, string $mode, ?string $nodeId): array
    {
        if ($this->builtin === null) {
            throw HttpException::notFound('Connector not found.', 'drawer_connector_not_found');
        }
        if (!in_array($operationId, ['items', 'default'], true)) {
            throw HttpException::validation(['operation' => 'Built-in Scope Crepe connectors support the items operation.']);
        }
        $this->consumeRateLimit((string) $ctx->tenant->id, $connectorId, (int) $this->security['rateLimitPerMinute']);
        $started = microtime(true);
        $name = $connectorId === DrawerBuiltinConnectorService::BACKLOG ? 'Scope Crepe project backlog' : 'Scope Crepe project items';
        try {
            $payload = $this->builtin->execute(
                $ctx,
                $connectorId,
                $params,
                (int) $this->security['maxRows'],
                (int) $this->security['maxColumns']
            );
            $duration = (int) round((microtime(true) - $started) * 1000);
            $entry = [
                'key' => null,
                'connectorId' => $connectorId,
                'connectorName' => $name,
                'type' => 'scope_crepe',
                'operation' => 'items',
                'title' => (string) ($payload['title'] ?? $name),
                'mode' => $mode,
                'fetchedAt' => Dates::now(),
                'payload' => $payload,
                'truncated' => (bool) ($payload['truncated'] ?? false),
            ];
            $this->appendAudit((string) $ctx->tenant->id, [
                'action' => $mode === 'test' ? 'connector_tested' : 'connector_invoked',
                'connectorId' => $connectorId,
                'connectorName' => $name,
                'connectorType' => 'scope_crepe',
                'operation' => 'items',
                'mode' => $mode,
                'nodeId' => $nodeId,
                'ok' => true,
                'rowCount' => $this->payloadRowCount($payload),
                'durationMs' => $duration,
                'summary' => sprintf('Built-in connector "%s" succeeded.', $name),
                'byId' => $ctx->user->id,
                'byName' => $ctx->user->name,
            ]);
            return $entry;
        } catch (HttpException $e) {
            $this->appendAudit((string) $ctx->tenant->id, [
                'action' => $mode === 'test' ? 'connector_tested' : 'connector_invoked',
                'connectorId' => $connectorId,
                'connectorName' => $name,
                'connectorType' => 'scope_crepe',
                'operation' => 'items',
                'mode' => $mode,
                'nodeId' => $nodeId,
                'ok' => false,
                'errorCode' => $e->errorCode,
                'durationMs' => (int) round((microtime(true) - $started) * 1000),
                'summary' => sprintf('Built-in connector "%s" failed (%s).', $name, $e->errorCode),
                'byId' => $ctx->user->id,
                'byName' => $ctx->user->name,
            ]);
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function executeConnectorSnapshot(AuthContextDTO $ctx, array $connector, string $operationId, array $params, string $mode, ?string $nodeId): array
    {
        $operation = null;
        foreach ((array) ($connector['operations'] ?? []) as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $operationId) {
                $operation = $candidate;
                break;
            }
        }
        if ($operation === null) {
            throw HttpException::validation(['operation' => 'Select a configured connector operation.']);
        }
        $params = $this->validateOperationParams($operation, $params);
        $this->consumeRateLimit((string) $connector['tenantId'], (string) $connector['id'], (int) ($connector['rateLimitPerMinute'] ?? $this->security['rateLimitPerMinute']));
        $started = microtime(true);
        $upstreamStatus = null;
        try {
            try {
                $base = DrawerConnectorSecurity::assertUrlAllowed((string) $connector['baseUrl'], $this->security, true);
            } catch (\RuntimeException $e) {
                throw new HttpException(409, 'drawer_connector_url_blocked', 'The connector target URL is blocked by the SSRF policy.');
            }
            $baseUrl = (string) $base['url'];
            $path = $this->substitutePath((string) $operation['path'], $params);
            if ($path === '' || $path[0] !== '/' || str_contains($path, '..') || preg_match('/[\x00-\x1F\\\\]/', $path) === 1) {
                throw new HttpException(422, 'drawer_connector_invalid_path', 'The configured connector operation path is invalid.');
            }
            $query = [];
            foreach ((array) ($operation['query'] ?? []) as $key => $template) {
                $value = $this->substitutePlain((string) $template, $params);
                if ($value !== '') {
                    $query[(string) $key] = $value;
                }
            }
            $url = $baseUrl . $path;
            if ($query !== []) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
            try {
                DrawerConnectorSecurity::assertUrlAllowed($url, $this->security, false);
            } catch (\RuntimeException $e) {
                throw new HttpException(409, 'drawer_connector_url_blocked', 'The connector target URL is blocked by the SSRF policy.');
            }
            $method = strtoupper((string) ($operation['method'] ?? 'GET'));
            $body = null;
            if ($method === 'POST') {
                $template = (string) ($operation['bodyTemplate'] ?? '');
                if ($template !== '') {
                    $body = $this->substituteBodyTemplate($template, $params);
                } else {
                    $body = (string) json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $headers = $this->buildRequestHeaders($connector, $params, $method, $body !== null);
            $response = $this->transport->request($method, $url, $headers, $body);
            $upstreamStatus = (int) ($response['status'] ?? 0);
            $bodyOut = (string) ($response['body'] ?? '');
            if (strlen($bodyOut) > (int) $this->security['maxResponseBytes']) {
                throw new HttpException(502, 'drawer_connector_response_too_large', 'The connector response exceeded the configured size limit.');
            }
            if ($upstreamStatus < 200 || $upstreamStatus >= 300) {
                $e = new HttpException(502, 'drawer_connector_upstream_error', sprintf('The external connector returned HTTP %d.', $upstreamStatus), ['upstreamStatus' => $upstreamStatus]);
                throw $e;
            }
            $payload = $this->normalizeResponse($connector, $operation, $bodyOut);
            $duration = (int) round((microtime(true) - $started) * 1000);
            $entry = [
                'key' => null,
                'connectorId' => (string) $connector['id'],
                'connectorName' => (string) $connector['name'],
                'type' => (string) $connector['type'],
                'operation' => (string) $operation['id'],
                'title' => (string) ($operation['label'] ?? $connector['name']),
                'mode' => $mode,
                'fetchedAt' => Dates::now(),
                'payload' => $payload,
                'truncated' => (bool) ($payload['truncated'] ?? false),
            ];
            $this->appendAudit((string) $ctx->tenant->id, [
                'action' => $mode === 'test' ? 'connector_tested' : 'connector_invoked',
                'connectorId' => (string) $connector['id'],
                'connectorName' => (string) $connector['name'],
                'connectorType' => (string) $connector['type'],
                'operation' => (string) $operation['id'],
                'mode' => $mode,
                'nodeId' => $nodeId,
                'ok' => true,
                'upstreamStatus' => $upstreamStatus,
                'rowCount' => $this->payloadRowCount($payload),
                'durationMs' => $duration,
                'summary' => sprintf('Connector "%s" operation "%s" succeeded.', (string) $connector['name'], (string) $operation['id']),
                'byId' => $ctx->user->id,
                'byName' => $ctx->user->name,
            ]);
            return $entry;
        } catch (HttpException $e) {
            $this->appendAudit((string) $ctx->tenant->id, [
                'action' => $mode === 'test' ? 'connector_tested' : 'connector_invoked',
                'connectorId' => (string) $connector['id'],
                'connectorName' => (string) $connector['name'],
                'connectorType' => (string) $connector['type'],
                'operation' => $operationId,
                'mode' => $mode,
                'nodeId' => $nodeId,
                'ok' => false,
                'upstreamStatus' => $e->details['upstreamStatus'] ?? $upstreamStatus,
                'errorCode' => $e->errorCode,
                'durationMs' => (int) round((microtime(true) - $started) * 1000),
                'summary' => sprintf('Connector "%s" operation "%s" failed (%s).', (string) $connector['name'], $operationId, $e->errorCode),
                'byId' => $ctx->user->id,
                'byName' => $ctx->user->name,
            ]);
            throw $e;
        } catch (\Throwable $e) {
            $code = in_array($e->getMessage(), ['response_too_large', 'network_error'], true)
                ? ($e->getMessage() === 'response_too_large' ? 'drawer_connector_response_too_large' : 'drawer_connector_unreachable')
                : 'drawer_connector_error';
            $message = match ($code) {
                'drawer_connector_response_too_large' => 'The connector response exceeded the configured size limit.',
                'drawer_connector_unreachable' => 'Unable to reach the external connector.',
                default => 'The external connector request failed.',
            };
            $http = new HttpException(502, $code, $message);
            $this->appendAudit((string) $ctx->tenant->id, [
                'action' => $mode === 'test' ? 'connector_tested' : 'connector_invoked',
                'connectorId' => (string) $connector['id'],
                'connectorName' => (string) $connector['name'],
                'connectorType' => (string) $connector['type'],
                'operation' => $operationId,
                'mode' => $mode,
                'nodeId' => $nodeId,
                'ok' => false,
                'upstreamStatus' => $upstreamStatus,
                'errorCode' => $code,
                'durationMs' => (int) round((microtime(true) - $started) * 1000),
                'summary' => sprintf('Connector "%s" operation "%s" failed (%s).', (string) $connector['name'], $operationId, $code),
                'byId' => $ctx->user->id,
                'byName' => $ctx->user->name,
            ]);
            throw $http;
        }
    }

    /** @param array<string, mixed> $connector @param array<string, mixed> $operation @return array<string, mixed> */
    private function normalizeResponse(array $connector, array $operation, string $body): array
    {
        if (($connector['type'] ?? '') === 'html') {
            $safe = DrawerConnectorSecurity::sanitizeHtml($body, $this->security);
            return ['kind' => 'html', 'html' => $safe, 'title' => (string) ($operation['label'] ?? ''), 'truncated' => false];
        }
        $decoded = json_decode($body, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new HttpException(502, 'drawer_connector_invalid_response', 'The connector response was not valid JSON.');
        }
        $current = $decoded;
        $dataPath = trim((string) ($operation['dataPath'] ?? ''));
        if ($dataPath !== '') {
            foreach (explode('.', $dataPath) as $segment) {
                if (!is_array($current) || !array_key_exists($segment, $current)) {
                    throw new HttpException(502, 'drawer_connector_invalid_response', 'The connector response did not contain the configured data path.');
                }
                $current = $current[$segment];
            }
        }
        $total = null;
        if (is_array($decoded) && isset($decoded['total']) && is_numeric($decoded['total'])) {
            $total = max(0, (int) $decoded['total']);
        }
        if (!is_array($current)) {
            throw new HttpException(502, 'drawer_connector_invalid_response', 'The connector response did not contain a list or object of records.');
        }
        if (array_is_list($current)) {
            $rawRows = $current;
        } elseif ($current === []) {
            $rawRows = [];
        } else {
            $rawRows = [$current];
        }
        $configuredColumns = [];
        foreach ((array) ($operation['columns'] ?? []) as $column) {
            if (!is_array($column)) {
                continue;
            }
            $key = trim((string) ($column['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $configuredColumns[] = ['key' => $key, 'label' => trim((string) ($column['label'] ?? $key)) ?: $key];
            if (count($configuredColumns) >= (int) $this->security['maxColumns']) {
                break;
            }
        }
        if ($configuredColumns === []) {
            $first = $rawRows[0] ?? null;
            if (is_array($first) && !array_is_list($first)) {
                foreach (array_keys($first) as $key) {
                    if (!is_string($key)) {
                        continue;
                    }
                    if (is_array($first[$key])) {
                        continue;
                    }
                    $configuredColumns[] = ['key' => $key, 'label' => $key];
                    if (count($configuredColumns) >= (int) $this->security['maxColumns']) {
                        break;
                    }
                }
            }
            if ($configuredColumns === []) {
                $configuredColumns[] = ['key' => '_value', 'label' => 'Value'];
            }
        }
        $maxRows = (int) $this->security['maxRows'];
        $truncated = count($rawRows) > $maxRows || ($total !== null && $total > min(count($rawRows), $maxRows));
        $rows = [];
        foreach (array_slice($rawRows, 0, $maxRows) as $rawRow) {
            $row = [];
            if (!is_array($rawRow)) {
                $rawRow = ['_value' => $rawRow];
            }
            foreach ($configuredColumns as $column) {
                $value = $this->valueAtPath($rawRow, (string) $column['key']);
                if (is_array($value) || is_object($value)) {
                    $value = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                $value = $value === null ? '' : (string) $value;
                if (mb_strlen($value) > 2000) {
                    $value = mb_substr($value, 0, 2000) . '...';
                }
                $row[$column['key']] = $value;
            }
            $rows[] = $row;
        }
        return [
            'kind' => 'table',
            'columns' => $configuredColumns,
            'rows' => $rows,
            'total' => $total ?? count($rawRows),
            'truncated' => $truncated,
            'title' => (string) ($operation['label'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $row */
    private function valueAtPath(array $row, string $path): mixed
    {
        $current = $row;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return '';
            }
            $current = $current[$segment];
        }
        return $current;
    }

    /** @param array<string, mixed> $operation @return array<string, string> */
    private function validateOperationParams(array $operation, array $params): array
    {
        $allowed = array_fill_keys(array_map('strval', is_array($operation['allowedParams'] ?? null) ? $operation['allowedParams'] : []), true);
        $required = array_map('strval', is_array($operation['requiredParams'] ?? null) ? $operation['requiredParams'] : []);
        $clean = [];
        $errors = [];
        if (count($params) > 30) {
            throw HttpException::validation(['params' => 'Connector params accept at most 30 values.']);
        }
        foreach ($params as $key => $value) {
            if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $key) !== 1) {
                $errors['params'] = 'Connector parameter names must use letters, digits and underscores.';
                break;
            }
            if (!isset($allowed[$key])) {
                $errors['params'] = sprintf('Parameter "%s" is not allowed by this operation.', $key);
                break;
            }
            if (!is_scalar($value)) {
                $errors['params'] = sprintf('Parameter "%s" must be a scalar value.', $key);
                break;
            }
            $string = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            if (strlen($string) > 500) {
                $errors['params'] = sprintf('Parameter "%s" is too long.', $key);
                break;
            }
            $clean[$key] = $string;
        }
        foreach ($required as $requiredKey) {
            if (!isset($clean[$requiredKey]) || trim($clean[$requiredKey]) === '') {
                $errors['params'] = sprintf('Missing required connector parameter: %s.', $requiredKey);
                break;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return $clean;
    }

    /** @param array<string, string> $params */
    private function substitutePath(string $path, array $params): string
    {
        return preg_replace_callback('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', static fn (array $m): string => rawurlencode($params[$m[1]] ?? ''), $path) ?? $path;
    }

    /** @param array<string, string> $params */
    private function substitutePlain(string $template, array $params): string
    {
        return preg_replace_callback('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', static fn (array $m): string => $params[$m[1]] ?? '', $template) ?? $template;
    }

    /** @param array<string, string> $params */
    private function substituteBodyTemplate(string $template, array $params): string
    {
        return preg_replace_callback('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', static function (array $m) use ($params): string {
            $value = $params[$m[1]] ?? '';
            $encoded = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return substr($encoded, 1, -1);
        }, $template) ?? $template;
    }

    /** @param array<string, mixed> $connector @param array<string, string> $params @return string[] */
    private function buildRequestHeaders(array $connector, array $params, string $method, bool $hasBody): array
    {
        $accept = $connector['type'] === 'html' ? 'text/html,application/xhtml+xml' : 'application/json';
        $map = ['accept' => $accept, 'user-agent' => 'TinyTickets-DocDrawerConnector/1.0'];
        foreach ((array) ($connector['headers'] ?? []) as $name => $value) {
            $lower = strtolower((string) $name);
            if (in_array($lower, ['authorization', 'host', 'cookie', 'proxy-authorization', 'content-length', 'connection', 'transfer-encoding'], true)) {
                continue;
            }
            $map[$lower] = (string) $value;
        }
        if ($hasBody) {
            $map['content-type'] = $map['content-type'] ?? 'application/json';
        }
        $authMode = (string) ($connector['authMode'] ?? 'none');
        if ($authMode !== 'none') {
            $credentials = $this->decryptCredentials($connector);
            if ($authMode === 'bearer') {
                if (trim((string) ($credentials['token'] ?? '')) === '') {
                    throw new HttpException(409, 'drawer_connector_credentials_invalid', 'Stored connector credentials are unavailable; update the connector credentials.');
                }
                $map['authorization'] = 'Bearer ' . trim((string) $credentials['token']);
            } elseif ($authMode === 'basic') {
                $username = trim((string) ($credentials['username'] ?? ''));
                $password = (string) ($credentials['password'] ?? '');
                if ($username === '' || $password === '') {
                    throw new HttpException(409, 'drawer_connector_credentials_invalid', 'Stored connector credentials are unavailable; update the connector credentials.');
                }
                $map['authorization'] = 'Basic ' . base64_encode($username . ':' . $password);
            } elseif ($authMode === 'api_key') {
                $apiKey = trim((string) ($credentials['apiKey'] ?? ''));
                $header = strtolower((string) ($connector['apiKeyHeader'] ?? 'X-API-Key'));
                if ($apiKey === '' || !in_array($header, array_map('strtolower', (array) $this->security['allowedApiKeyHeaders']), true)) {
                    throw new HttpException(409, 'drawer_connector_credentials_invalid', 'Stored connector API key configuration is invalid; update the connector credentials.');
                }
                $map[$header] = $apiKey;
            }
        }
        $headers = [];
        foreach ($map as $name => $value) {
            $headers[] = $this->canonicalHeaderName((string) $name) . ': ' . $value;
        }
        return $headers;
    }

    private function canonicalHeaderName(string $lower): string
    {
        return implode('-', array_map(static fn (string $part): string => $part === '' ? '' : strtoupper($part[0]) . substr($part, 1), explode('-', strtolower($lower))));
    }

    /** @param array<string, mixed> $connector @return array<string, string> */
    private function decryptCredentials(array $connector): array
    {
        $cipher = (string) ($connector['credentialCiphertext'] ?? '');
        if ($cipher === '') {
            return [];
        }
        $plain = Crypto::decrypt($cipher, $this->users->appSecret());
        if ($plain === '') {
            return [];
        }
        $decoded = json_decode($plain, true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, string> $params */
    private function consumeRateLimit(string $tenantId, string $connectorId, int $limit): void
    {
        $window = intdiv(time(), 60);
        $allowed = false;
        $this->store->mutateTenant($tenantId, self::USAGE_FILE, static function (array &$doc) use ($connectorId, $window, $limit, &$allowed): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $found = false;
            foreach ($items as $index => $row) {
                if (is_array($row) && ($row['connectorId'] ?? null) === $connectorId) {
                    $found = true;
                    $rowWindow = (int) ($row['windowStart'] ?? 0);
                    $count = $rowWindow === $window ? (int) ($row['count'] ?? 0) : 0;
                    if ($count >= $limit) {
                        $items[$index] = ['connectorId' => $connectorId, 'windowStart' => $window, 'count' => $count];
                        $doc['items'] = array_values($items);
                        $allowed = false;
                        return;
                    }
                    $items[$index] = ['connectorId' => $connectorId, 'windowStart' => $window, 'count' => $count + 1];
                    $doc['items'] = array_values($items);
                    $allowed = true;
                    return;
                }
            }
            if (!$found) {
                $items[] = ['connectorId' => $connectorId, 'windowStart' => $window, 'count' => 1];
                $doc['items'] = array_values($items);
                $allowed = true;
            }
        }, self::USAGE_DOC);
        if (!$allowed) {
            throw HttpException::tooMany('This connector has reached its per-minute call limit. Try again shortly.', 'drawer_connector_rate_limited');
        }
    }

    /** @param array<string, mixed> $input @param array<string, mixed>|null $existing @return array<string, mixed> */
    private function validateConnectorInput(string $tenantId, array $input, ?array $existing, array &$errors): array
    {
        $value = static function (string $key, mixed $fallback) use ($input, $existing): mixed {
            if (array_key_exists($key, $input)) {
                return $input[$key];
            }
            if ($existing !== null && array_key_exists($key, $existing)) {
                return $existing[$key];
            }
            return $fallback;
        };
        $name = trim((string) $value('name', ''));
        if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
            $errors['name'] = 'Connector name must be between 1 and 100 characters.';
        }
        $type = strtolower(trim((string) $value('type', 'http_json')));
        if (!in_array($type, ['jira', 'http_json', 'html'], true)) {
            $errors['type'] = 'Select Jira, HTTP JSON or HTML connector type.';
        }
        $description = trim((string) $value('description', ''));
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Description must be 500 characters or fewer.';
        }
        $baseUrl = trim((string) $value('baseUrl', ''));
        if ($baseUrl === '') {
            $errors['baseUrl'] = 'Enter the connector base URL.';
        } else {
            try {
                $validated = DrawerConnectorSecurity::assertUrlAllowed($baseUrl, $this->security, true);
                $baseUrl = rtrim((string) $validated['url'], '/');
            } catch (\RuntimeException $e) {
                $errors['baseUrl'] = $e->getMessage();
            }
        }
        $authMode = strtolower(trim((string) $value('authMode', 'none')));
        if (!in_array($authMode, ['none', 'bearer', 'basic', 'api_key'], true)) {
            $errors['authMode'] = 'Select none, bearer token, basic or API key authentication.';
        }
        $apiKeyHeader = trim((string) $value('apiKeyHeader', 'X-API-Key'));
        if ($authMode === 'api_key') {
            $allowedApiKeyHeaders = array_map('strtolower', (array) $this->security['allowedApiKeyHeaders']);
            if ($apiKeyHeader === '' || !in_array(strtolower($apiKeyHeader), $allowedApiKeyHeaders, true)) {
                $errors['apiKeyHeader'] = 'Select an allowed API key header (' . implode(', ', (array) $this->security['allowedApiKeyHeaders']) . ').';
            } else {
                foreach ((array) $this->security['allowedApiKeyHeaders'] as $allowedHeader) {
                    if (strtolower((string) $allowedHeader) === strtolower($apiKeyHeader)) {
                        $apiKeyHeader = (string) $allowedHeader;
                        break;
                    }
                }
            }
        } else {
            $apiKeyHeader = '';
        }
        $headers = $value('headers', []);
        if (is_string($headers) && trim($headers) !== '') {
            $decodedHeaders = json_decode($headers, true);
            $headers = is_array($decodedHeaders) ? $decodedHeaders : null;
        }
        if ($headers === null || !is_array($headers) || (is_array($headers) && array_is_list($headers) && $headers !== [])) {
            $errors['headers'] = 'Headers must be a JSON object of allowed header names and static values.';
            $headers = [];
        } else {
            $cleanHeaders = [];
            $allowed = [];
            foreach ((array) $this->security['allowedRequestHeaders'] as $headerName) {
                $allowed[strtolower((string) $headerName)] = (string) $headerName;
            }
            foreach ($headers as $headerName => $headerValue) {
                if (!is_string($headerName) || preg_match('/^[A-Za-z0-9-]{1,60}$/', $headerName) !== 1) {
                    $errors['headers'] = 'Connector header names must be valid HTTP header names.';
                    break;
                }
                $lower = strtolower($headerName);
                if (!isset($allowed[$lower]) || in_array($lower, ['authorization', 'host', 'cookie', 'proxy-authorization', 'content-length', 'connection', 'transfer-encoding'], true)) {
                    $errors['headers'] = sprintf('Header "%s" is not in the configured connector header allowlist.', $headerName);
                    break;
                }
                if (!is_scalar($headerValue) || preg_match('/[\r\n\x00]/', (string) $headerValue) === 1 || strlen((string) $headerValue) > 300) {
                    $errors['headers'] = sprintf('Header "%s" has an invalid value.', $headerName);
                    break;
                }
                $cleanHeaders[$allowed[$lower]] = (string) $headerValue;
                if (count($cleanHeaders) > 20) {
                    $errors['headers'] = 'At most 20 custom headers are allowed.';
                    break;
                }
            }
            $headers = $cleanHeaders;
        }
        $operationsInput = $value('operations', []);
        if (is_string($operationsInput) && trim($operationsInput) !== '') {
            $decodedOps = json_decode($operationsInput, true);
            $operationsInput = is_array($decodedOps) ? $decodedOps : null;
        }
        if ($operationsInput === null || !is_array($operationsInput)) {
            $errors['operations'] = 'Operations must be a JSON array of operation definitions.';
            $operationsInput = [];
        }
        if ($operationsInput === [] && $type === 'jira') {
            $operationsInput = self::defaultJiraOperations();
        }
        $operations = $this->validateOperations($type, $operationsInput, $errors);
        $rateLimit = $value('rateLimitPerMinute', $this->security['rateLimitPerMinute']);
        if (!is_numeric($rateLimit) || (int) $rateLimit < 1 || (int) $rateLimit > 600) {
            $errors['rateLimitPerMinute'] = 'Rate limit must be between 1 and 600 calls per minute.';
            $rateLimit = (int) $this->security['rateLimitPerMinute'];
        }
        $active = array_key_exists('active', $input) ? Input::bool($input['active'], true) : (bool) ($existing['active'] ?? true);
        return [
            'name' => $name,
            'type' => $type,
            'description' => $description,
            'baseUrl' => $baseUrl,
            'authMode' => $authMode,
            'apiKeyHeader' => $apiKeyHeader,
            'headers' => $headers,
            'operations' => $operations,
            'rateLimitPerMinute' => (int) $rateLimit,
            'active' => $active,
        ];
    }

    /** @param array<int, mixed> $input @param array<string, string> $errors @return array<int, array<string, mixed>> */
    private function validateOperations(string $type, array $input, array &$errors): array
    {
        if ($input === []) {
            $errors['operations'] = 'Define at least one read-only connector operation.';
            return [];
        }
        if (count($input) > 20) {
            $errors['operations'] = 'At most 20 connector operations are allowed.';
            return [];
        }
        $ops = [];
        $ids = [];
        foreach ($input as $index => $raw) {
            $labelPrefix = 'Operation #' . ($index + 1);
            if (!is_array($raw)) {
                $errors['operations'] = $labelPrefix . ' must be an object.';
                return [];
            }
            $id = trim((string) ($raw['id'] ?? ''));
            if ($id === '' || preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,40}$/', $id) !== 1) {
                $errors['operations'] = $labelPrefix . ' requires a valid id (letters, digits, _ or -).';
                return [];
            }
            if (isset($ids[$id])) {
                $errors['operations'] = sprintf('Operation id "%s" is duplicated.', $id);
                return [];
            }
            $ids[$id] = true;
            $label = trim((string) ($raw['label'] ?? $id));
            if (mb_strlen($label) > 100) {
                $errors['operations'] = sprintf('Operation "%s" label must be 100 characters or fewer.', $id);
                return [];
            }
            $method = strtoupper(trim((string) ($raw['method'] ?? 'GET')));
            if (!in_array($method, ['GET', 'POST'], true) || $type === 'html' && $method !== 'GET') {
                $errors['operations'] = sprintf('Operation "%s" method must be GET or POST (HTML connectors are GET-only).', $id);
                return [];
            }
            $path = trim((string) ($raw['path'] ?? ''));
            if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '://') || str_contains($path, '?') || str_contains($path, '#') || str_contains($path, '\\') || preg_match('/[\x00-\x1F]/', $path) === 1 || strlen($path) > 500) {
                $errors['operations'] = sprintf('Operation "%s" path must be a relative path starting with a single / (no query, fragment, backslash or absolute URL).', $id);
                return [];
            }
            foreach (explode('/', $path) as $segment) {
                if ($segment === '..' || $segment === '.') {
                    $errors['operations'] = sprintf('Operation "%s" path must not contain dot segments.', $id);
                    return [];
                }
            }
            $query = [];
            $rawQuery = $raw['query'] ?? [];
            if (is_string($rawQuery) && trim($rawQuery) !== '') {
                $rawQuery = json_decode($rawQuery, true);
            }
            if (!is_array($rawQuery)) {
                $errors['operations'] = sprintf('Operation "%s" query must be an object of parameter template strings.', $id);
                return [];
            }
            foreach ($rawQuery as $key => $value) {
                $key = (string) $key;
                if (preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $key) !== 1 || !is_scalar($value) || strlen((string) $value) > 500) {
                    $errors['operations'] = sprintf('Operation "%s" has an invalid query parameter template.', $id);
                    return [];
                }
                $query[$key] = (string) $value;
            }
            $bodyTemplate = $raw['bodyTemplate'] ?? '';
            if (!is_string($bodyTemplate) || strlen($bodyTemplate) > 10000) {
                $errors['operations'] = sprintf('Operation "%s" body template must be a string up to 10000 characters.', $id);
                return [];
            }
            if ($method !== 'POST' && trim($bodyTemplate) !== '') {
                $errors['operations'] = sprintf('Operation "%s" body templates require POST.', $id);
                return [];
            }
            $dataPath = trim((string) ($raw['dataPath'] ?? ''));
            if ($dataPath !== '' && preg_match('/^[A-Za-z0-9_.-]{1,200}$/', $dataPath) !== 1) {
                $errors['operations'] = sprintf('Operation "%s" data path is invalid.', $id);
                return [];
            }
            $columns = [];
            $rawColumns = $raw['columns'] ?? [];
            if (is_string($rawColumns) && trim($rawColumns) !== '') {
                $rawColumns = json_decode($rawColumns, true);
            }
            if (!is_array($rawColumns)) {
                $errors['operations'] = sprintf('Operation "%s" columns must be an array.', $id);
                return [];
            }
            $seenColumnKeys = [];
            foreach ($rawColumns as $column) {
                if (!is_array($column)) {
                    $errors['operations'] = sprintf('Operation "%s" contains an invalid column.', $id);
                    return [];
                }
                $key = trim((string) ($column['key'] ?? ''));
                $columnLabel = trim((string) ($column['label'] ?? $key));
                if ($key === '' || preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $key) !== 1 || isset($seenColumnKeys[$key]) || mb_strlen($columnLabel) > 100) {
                    $errors['operations'] = sprintf('Operation "%s" has an invalid or duplicate column key/label.', $id);
                    return [];
                }
                $seenColumnKeys[$key] = true;
                $columns[] = ['key' => $key, 'label' => $columnLabel !== '' ? $columnLabel : $key];
                if (count($columns) >= (int) $this->security['maxColumns']) {
                    break;
                }
            }
            $templates = [$path, implode(' ', array_values($query)), $bodyTemplate];
            $allowedParams = [];
            foreach ($templates as $template) {
                foreach ($this->extractPlaceholders($template) as $placeholder) {
                    $allowedParams[$placeholder] = true;
                }
                if (preg_match_all('/\{\{[^}]*\}\}/', $template, $allPlaceholders)) {
                    foreach ($allPlaceholders[0] as $rawPlaceholder) {
                        if (preg_match('/^\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}$/', (string) $rawPlaceholder) !== 1) {
                            $errors['operations'] = sprintf('Operation "%s" contains an invalid placeholder; use {{param_name}}.', $id);
                            return [];
                        }
                    }
                }
            }
            $required = $raw['requiredParams'] ?? [];
            if (is_string($required) && trim($required) !== '') {
                $required = array_values(array_filter(array_map('trim', explode(',', $required))));
            }
            if (!is_array($required)) {
                $errors['operations'] = sprintf('Operation "%s" requiredParams must be an array of parameter names.', $id);
                return [];
            }
            $cleanRequired = [];
            foreach ($required as $requiredKey) {
                $requiredKey = trim((string) $requiredKey);
                if ($requiredKey === '' || !isset($allowedParams[$requiredKey])) {
                    $errors['operations'] = sprintf('Operation "%s" required parameter "%s" is not used in its path, query or body template.', $id, $requiredKey);
                    return [];
                }
                $cleanRequired[] = $requiredKey;
            }
            $ops[] = [
                'id' => $id,
                'label' => $label !== '' ? $label : $id,
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'bodyTemplate' => $method === 'POST' ? $bodyTemplate : '',
                'dataPath' => $type === 'html' ? '' : $dataPath,
                'columns' => $type === 'html' ? [] : $columns,
                'requiredParams' => array_values(array_unique($cleanRequired)),
                'allowedParams' => array_values(array_keys($allowedParams)),
            ];
        }
        return $ops;
    }

    /** @return string[] */
    private function extractPlaceholders(string $template): array
    {
        $out = [];
        if (preg_match_all('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/', $template, $matches)) {
            foreach ($matches[1] as $name) {
                $out[] = (string) $name;
            }
        }
        return array_values(array_unique($out));
    }

    /** @return array<int, array<string, mixed>> */
    public static function defaultJiraOperations(): array
    {
        $columns = [
            ['key' => 'key', 'label' => 'Key'],
            ['key' => 'fields.summary', 'label' => 'Summary'],
            ['key' => 'fields.status.name', 'label' => 'Status'],
            ['key' => 'fields.issuetype.name', 'label' => 'Type'],
            ['key' => 'fields.priority.name', 'label' => 'Priority'],
            ['key' => 'fields.assignee.displayName', 'label' => 'Assignee'],
            ['key' => 'fields.updated', 'label' => 'Updated'],
        ];
        return [
            [
                'id' => 'search', 'label' => 'Search Jira issues (JQL)', 'method' => 'GET', 'path' => '/rest/api/2/search',
                'query' => ['jql' => '{{jql}}', 'maxResults' => '{{maxResults}}', 'fields' => 'key,summary,status,assignee,priority,updated,issuetype'],
                'bodyTemplate' => '', 'dataPath' => 'issues', 'columns' => $columns, 'requiredParams' => ['jql'],
            ],
            [
                'id' => 'project', 'label' => 'Jira project issues', 'method' => 'GET', 'path' => '/rest/api/2/search',
                'query' => ['jql' => 'project = {{project}} ORDER BY updated DESC', 'maxResults' => '{{maxResults}}', 'fields' => 'key,summary,status,assignee,priority,updated,issuetype'],
                'bodyTemplate' => '', 'dataPath' => 'issues', 'columns' => $columns, 'requiredParams' => ['project'],
            ],
            [
                'id' => 'issue', 'label' => 'Jira issue', 'method' => 'GET', 'path' => '/rest/api/2/issue/{{issueKey}}',
                'query' => [], 'bodyTemplate' => '', 'dataPath' => '', 'columns' => $columns, 'requiredParams' => ['issueKey'],
            ],
        ];
    }

    /** @return string|null */
    private function resolveCredentialCiphertext(string $authMode, ?string $existingCipher, ?array $existingConnector, array $input, array &$errors): ?string
    {
        if ($authMode === 'none') {
            return null;
        }
        $required = match ($authMode) {
            'bearer' => ['token'],
            'basic' => ['username', 'password'],
            'api_key' => ['apiKey'],
            default => [],
        };
        $provided = [];
        $hasInput = array_key_exists('credentials', $input);
        if ($hasInput) {
            if (!is_array($input['credentials'])) {
                $errors['credentials'] = 'Credentials must be an object with write-only fields.';
                return null;
            }
            foreach (self::CREDENTIAL_FIELDS as $field) {
                $raw = $input['credentials'][$field] ?? '';
                if (is_scalar($raw)) {
                    $string = (string) $raw;
                    if (preg_match('/[\r\n\x00]/', $string) === 1 || strlen($string) > 2000) {
                        $errors['credentials'] = 'Credential values must be single-line strings up to 2000 characters.';
                        return null;
                    }
                    if (trim($string) !== '') {
                        $provided[$field] = $string;
                    }
                }
            }
        }
        if ($provided === []) {
            if ($existingCipher !== null && $existingCipher !== '') {
                return $existingCipher;
            }
            $errors['credentials'] = 'Enter the required credentials for the selected authentication mode.';
            return null;
        }
        foreach ($required as $field) {
            if (!isset($provided[$field]) || trim((string) $provided[$field]) === '') {
                $errors['credentials'] = sprintf('Missing required credential field: %s.', $field);
                return null;
            }
        }
        $payload = [];
        foreach ($required as $field) {
            $payload[$field] = $provided[$field];
        }
        $encrypted = Crypto::encrypt((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->users->appSecret());
        return $encrypted;
    }

    /** @param array<string, mixed> $connector @return array<string, mixed> */
    private function publicConnector(array $connector): array
    {
        return [
            'id' => (string) ($connector['id'] ?? ''),
            'name' => (string) ($connector['name'] ?? ''),
            'type' => (string) ($connector['type'] ?? 'http_json'),
            'description' => (string) ($connector['description'] ?? ''),
            'baseUrl' => (string) ($connector['baseUrl'] ?? ''),
            'authMode' => (string) ($connector['authMode'] ?? 'none'),
            'apiKeyHeader' => (string) ($connector['apiKeyHeader'] ?? ''),
            'headers' => is_array($connector['headers'] ?? null) ? $connector['headers'] : [],
            'operations' => is_array($connector['operations'] ?? null) ? array_values($connector['operations']) : [],
            'rateLimitPerMinute' => (int) ($connector['rateLimitPerMinute'] ?? $this->security['rateLimitPerMinute']),
            'active' => (bool) ($connector['active'] ?? true),
            'hasCredentials' => !empty($connector['credentialCiphertext']),
            'lastTest' => is_array($connector['lastTest'] ?? null) ? $connector['lastTest'] : null,
            'createdById' => $connector['createdById'] ?? null,
            'createdByName' => (string) ($connector['createdByName'] ?? ''),
            'createdAt' => (string) ($connector['createdAt'] ?? ''),
            'updatedById' => $connector['updatedById'] ?? null,
            'updatedByName' => (string) ($connector['updatedByName'] ?? ''),
            'updatedAt' => (string) ($connector['updatedAt'] ?? ''),
        ];
    }

    private function payloadRowCount(array $payload): int
    {
        return is_array($payload['rows'] ?? null) ? count($payload['rows']) : 0;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->tenantCan(self::MANAGE_PERMISSION)) {
            throw HttpException::forbidden('Doc Drawer connector administration requires drawer manage permission.');
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function connectorsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function findConnectorOrFail(string $tenantId, string $id): array
    {
        foreach ($this->connectorsForTenant($tenantId) as $row) {
            if (($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        throw HttpException::notFound('Connector not found.', 'drawer_connector_not_found');
    }

    /** @param array<string, mixed> $connector */
    private function saveConnectorRow(array $connector): void
    {
        $id = (string) $connector['id'];
        $tenantId = (string) $connector['tenantId'];
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($id, $tenantId, $connector): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $row) {
                if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                    $items[$index] = $connector;
                    $doc['items'] = array_values($items);
                    return;
                }
            }
            $items[] = $connector;
            $doc['items'] = array_values($items);
        }, self::DOC);
    }

    private function updateLastTest(string $tenantId, string $id, array $lastTest): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id, $lastTest): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $row) {
                if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                    $items[$index]['lastTest'] = $lastTest;
                    break;
                }
            }
            $doc['items'] = array_values($items);
        }, self::DOC);
    }

    /** @param array<string, mixed> $entry */
    private function appendAudit(string $tenantId, array $entry): void
    {
        $row = array_merge([
            'id' => Ids::new('dca'),
            'tenantId' => $tenantId,
            'at' => Dates::now(),
        ], $entry);
        $this->store->mutateTenant($tenantId, self::AUDIT_FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items[] = $row;
            if (count($items) > 1000) {
                $items = array_slice($items, -1000);
            }
            $doc['items'] = array_values($items);
        }, self::AUDIT_DOC);
    }

    /** @return array<int, array<string, mixed>> oldest first, tenant-scoped */
    public function auditEventsForTenant(string $tenantId): array
    {
        return $this->auditRowsForTenant($tenantId);
    }

    /** @return array<int, array<string, mixed>> */
    private function auditRowsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::AUDIT_FILE, self::AUDIT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @param array<string, string> $userMap */
    private function mapId(mixed $id, array $userMap): ?string
    {
        return is_string($id) && isset($userMap[$id]) ? $userMap[$id] : null;
    }
}
