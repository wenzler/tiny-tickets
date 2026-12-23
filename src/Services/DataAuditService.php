<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Append-only tenant audit trail for data-management mutations.
 *
 * Records both staged maker-checker submissions and direct Data Manager /
 * master changes so every category, option-list, SLA level, customer/contract,
 * routing rule, support queue, team/group and service-catalogue change has a
 * traceable actor, timestamp, target and request payload. Visible to every
 * data-management actor (data.manage or data.approve); secrets are redacted.
 */
final class DataAuditService
{
    public const FILE = 'data_management_log.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private const MAX_ENTRIES = 2000;

    /** API prefixes routed through the data-management approval/audit layer. */
    public const PREFIXES = [
        '/api/categories',
        '/api/lists',
        '/api/sla-levels',
        '/api/customers',
        '/api/routing-rules',
        '/api/support-queues',
        '/api/groups',
        '/api/service-catalog',
    ];

    /** Additional tenant configuration APIs audited without changing their direct-write workflow. */
    public const AUDIT_ONLY_PREFIXES = [
        '/api/sla-calendars',
        '/api/sla-policy',
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?DataAdminRegistry $registry = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function isDataManagementPath(string $path): bool
    {
        if ($this->registry !== null) {
            $resource = $this->registry->resourceForPath(null, $path);
            return $resource !== null && (bool) ($resource['approval'] ?? true);
        }
        return $this->matchesPrefix($path, self::PREFIXES);
    }

    public function isAuditedPath(string $path): bool
    {
        if ($this->registry !== null) {
            $resource = $this->registry->resourceForPath(null, $path);
            return $resource !== null && ((bool) ($resource['approval'] ?? true) || (bool) ($resource['auditOnly'] ?? false));
        }
        return $this->matchesPrefix($path, self::PREFIXES)
            || $this->matchesPrefix($path, self::AUDIT_ONLY_PREFIXES);
    }

    /** @param array<int, string> $prefixes */
    private function matchesPrefix(string $path, array $prefixes): bool
    {
        if ($path === '/api/routing-rules/test') {
            return false;
        }
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }
        return false;
    }

    public function canView(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_audit', 'read', ['id' => 'log', 'tenantId' => $ctx->tenant->id]);
        }
        return $ctx->isMasterAdmin()
            || $ctx->can('core:data.manage')
            || $ctx->can('core:data.approve')
            || $ctx->can('app:tiny_tickets:data.manage')
            || $ctx->can('app:tiny_tickets:data.approve');
    }

    /** @return array<string, bool> */
    public function accessPayload(AuthContextDTO $ctx): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'data_admin_audit', ['id' => 'log', 'tenantId' => $ctx->tenant->id]);
        }
        return ['read' => $this->canView($ctx)];
    }

    /** @return array<int, array<string, mixed>> newest first, tenant-scoped */
    public function rowsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $rows = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp(
            (string) ($b['at'] ?? '') . '|' . (string) ($b['id'] ?? ''),
            (string) ($a['at'] ?? '') . '|' . (string) ($a['id'] ?? '')
        ));
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    public function listFor(AuthContextDTO $ctx): array
    {
        if (!$this->canView($ctx)) {
            throw HttpException::forbidden('You do not have permission to view the data-management log.');
        }
        $doc = $this->store->readTenant($ctx->tenant->id, self::FILE, self::DEFAULT_DOC);
        $rows = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $ctx->tenant->id) === $ctx->tenant->id) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp(
            (string) ($b['at'] ?? '') . '|' . (string) ($b['id'] ?? ''),
            (string) ($a['at'] ?? '') . '|' . (string) ($a['id'] ?? '')
        ));
        return $rows;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $options summary, changeId, decisionNote, result
     * @return array<string, mixed>
     */
    public function record(AuthContextDTO $ctx, string $event, string $method, string $path, array $query, array $body, array $options = []): array
    {
        $event = in_array($event, ['submitted', 'approved', 'rejected', 'direct'], true) ? $event : 'direct';
        $method = strtoupper($method);
        $payload = $this->sanitize($body);
        [$targetId, $targetLabel] = $this->targetFor($path, $method, is_array($payload) ? $payload : [], $options['result'] ?? null);
        $entry = [
            'id' => Ids::new('dml'),
            'tenantId' => $ctx->tenant->id,
            'at' => Dates::now(),
            'event' => $event,
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'actorEmail' => $ctx->user->email,
            'method' => $method,
            'path' => $path,
            'query' => $this->sanitize($query),
            'area' => $this->areaFor($path),
            'scope' => $this->scopeFor($path),
            'action' => $this->actionFor($method),
            'targetId' => $targetId,
            'targetLabel' => $targetLabel,
            'summary' => (string) ($options['summary'] ?? ''),
            'payload' => $payload,
            'changeId' => isset($options['changeId']) && is_string($options['changeId']) && $options['changeId'] !== '' ? $options['changeId'] : null,
            'decisionNote' => isset($options['decisionNote']) && trim((string) $options['decisionNote']) !== '' ? trim((string) $options['decisionNote']) : null,
        ];
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($entry): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'][] = $entry;
            if (count($doc['items']) > self::MAX_ENTRIES) {
                $doc['items'] = array_slice($doc['items'], -self::MAX_ENTRIES);
            }
        }, self::DEFAULT_DOC);
        return $entry;
    }

    private function areaFor(string $path): string
    {
        if ($this->registry !== null) {
            $resource = $this->registry->resourceForPath(null, $path);
            if ($resource !== null) {
                return $this->registry->areaFor($resource, $path);
            }
        }
        if (str_starts_with($path, '/api/customers/organisations')) {
            return 'customers.organisations';
        }
        if (str_starts_with($path, '/api/customers/contacts')) {
            return 'customers.contacts';
        }
        if (str_starts_with($path, '/api/customers/sites')) {
            return 'customers.sites';
        }
        if (str_starts_with($path, '/api/customers/contracts')) {
            return 'customers.contracts';
        }
        if (str_starts_with($path, '/api/customers')) {
            return 'customers';
        }
        return match (true) {
            str_starts_with($path, '/api/categories') => 'categories',
            str_starts_with($path, '/api/lists') => 'lists',
            str_starts_with($path, '/api/sla-levels') => 'sla_levels',
            str_starts_with($path, '/api/sla-calendars') => 'sla_calendars',
            str_starts_with($path, '/api/sla-policy') => 'sla_policy',
            str_starts_with($path, '/api/routing-rules') => 'routing_rules',
            str_starts_with($path, '/api/support-queues') => 'support_queues',
            str_starts_with($path, '/api/groups') => 'groups',
            str_starts_with($path, '/api/service-catalog') => 'service_catalog',
            default => 'other',
        };
    }

    private function scopeFor(string $path): string
    {
        if (preg_match('#^/api/lists/([^/]+)#', $path, $matches) === 1) {
            return rawurldecode($matches[1]);
        }
        return '';
    }

    private function actionFor(string $method): string
    {
        return match (strtoupper($method)) {
            'POST' => 'create',
            'PATCH', 'PUT' => 'update',
            'DELETE' => 'deactivate',
            default => 'update',
        };
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0:string, 1:string}
     */
    private function targetFor(string $path, string $method, array $body, mixed $result): array
    {
        $resultRoot = $this->unwrapData($result);
        $targetId = '';
        $targetLabel = '';
        $resource = $this->registry?->resourceForPath(null, $path);
        if ($resource !== null && ($resource['id'] ?? '') === 'sla_policy') {
            return ['sla_policy', 'SLA policy'];
        }
        $match = $this->registry?->matchAction(null, $path, $method);
        if ($match !== null && isset($match['params']['id']) && trim((string) $match['params']['id']) !== '') {
            $targetId = trim((string) $match['params']['id']);
        }
        $from = static function (array $candidate, string &$id, string &$label): void {
            if ($id === '') {
                foreach (['id', 'key', 'code', 'reference'] as $key) {
                    if (isset($candidate[$key]) && is_scalar($candidate[$key]) && trim((string) $candidate[$key]) !== '') {
                        $id = trim((string) $candidate[$key]);
                        break;
                    }
                }
            }
            if ($label === '') {
                foreach (['name', 'label', 'title'] as $key) {
                    if (isset($candidate[$key]) && is_scalar($candidate[$key]) && trim((string) $candidate[$key]) !== '') {
                        $label = trim((string) $candidate[$key]);
                        break;
                    }
                }
            }
        };
        if (is_array($resultRoot)) {
            $from($resultRoot, $targetId, $targetLabel);
        }
        $from($body, $targetId, $targetLabel);
        if ($targetId === '') {
            if (preg_match('#^/api/lists/[^/]+/([^/]+)$#', $path, $matches) === 1
                || preg_match('#^/api/(?:categories|sla-levels|sla-calendars|routing-rules|support-queues|groups|service-catalog)/([^/]+)$#', $path, $matches) === 1
                || preg_match('#^/api/customers/(?:organisations|contacts|sites|contracts)/([^/]+)$#', $path, $matches) === 1) {
                $targetId = rawurldecode($matches[1]);
            } elseif ($path === '/api/sla-policy') {
                $targetId = 'sla_policy';
                $targetLabel = 'SLA policy';
            }
        }
        if ($targetLabel === '') {
            $targetLabel = $targetId;
        }
        return [$targetId, $targetLabel];
    }

    private function unwrapData(mixed $value): mixed
    {
        for ($depth = 0; $depth < 3; $depth++) {
            if (is_array($value) && array_key_exists('data', $value) && is_array($value['data']) && !array_key_exists('id', $value)) {
                $value = $value['data'];
                continue;
            }
            break;
        }
        return $value;
    }

    private function sanitize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $child) {
            if (is_string($key) && preg_match('/password|secret|token|api[_-]?key|credential/i', $key) === 1) {
                $out[$key] = '[redacted]';
                continue;
            }
            $out[$key] = $this->sanitize($child);
        }
        return $out;
    }
}
