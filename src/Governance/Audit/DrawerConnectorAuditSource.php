<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\DrawerConnectorService;

/** Normalises Doc Drawer connector administration/invocation audit entries. */
final class DrawerConnectorAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly DrawerConnectorService $connectors)
    {
    }

    public function id(): string
    {
        return 'connectors';
    }

    public function label(): string
    {
        return 'Doc Drawer connector audit';
    }

    public function category(): string
    {
        return 'integration';
    }

    public function app(): string
    {
        return 'doc_drawer';
    }

    public function events(string $tenantId): array
    {
        $out = [];
        foreach ($this->connectors->auditEventsForTenant($tenantId) as $row) {
            $action = (string) ($row['action'] ?? 'connector_event');
            $ok = (bool) ($row['ok'] ?? true);
            $connectorId = (string) ($row['connectorId'] ?? '');
            $connectorName = (string) ($row['connectorName'] ?? $connectorId);
            $summary = (string) ($row['summary'] ?? ('Connector ' . str_replace('_', ' ', $action) . ': ' . $connectorName));
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'at' => (string) ($row['at'] ?? ''),
                'action' => 'connectors.' . $action,
                'outcome' => $ok ? 'success' : 'error',
                'actorId' => isset($row['byId']) && is_string($row['byId']) ? $row['byId'] : null,
                'actorName' => (string) ($row['byName'] ?? ''),
                'targetType' => 'drawer_connector',
                'targetId' => $connectorId !== '' ? $connectorId : null,
                'targetLabel' => $connectorName,
                'summary' => $summary,
                'details' => [
                    'connectorId' => $connectorId,
                    'connectorName' => $connectorName,
                    'connectorType' => (string) ($row['connectorType'] ?? ''),
                    'operation' => $row['operation'] ?? null,
                    'mode' => $row['mode'] ?? null,
                    'nodeId' => $row['nodeId'] ?? null,
                    'ok' => $ok,
                    'errorCode' => $row['errorCode'] ?? null,
                    'rowCount' => $row['rowCount'] ?? null,
                    'durationMs' => $row['durationMs'] ?? null,
                ],
            ];
        }
        return $out;
    }
}
