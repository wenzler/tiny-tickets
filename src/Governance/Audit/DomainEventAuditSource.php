<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\DomainAuditService;

/** Normalises declarative domain-event audit projections for the unified audit view. */
final class DomainEventAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly DomainAuditService $audit)
    {
    }

    public function id(): string
    {
        return 'domain_events';
    }

    public function label(): string
    {
        return 'Domain event projections';
    }

    public function category(): string
    {
        return 'operations';
    }

    public function app(): string
    {
        return 'core';
    }

    public function events(string $tenantId): array
    {
        $out = [];
        foreach ($this->audit->rowsForTenant($tenantId) as $row) {
            $details = is_array($row['details'] ?? null) ? $row['details'] : [];
            $details['appId'] = (string) ($row['appId'] ?? '');
            $details['eventType'] = (string) ($row['eventType'] ?? '');
            $details['eventId'] = $row['eventId'] ?? null;
            $details['actorType'] = (string) ($row['actorType'] ?? 'user');
            if (($row['actorless'] ?? false) === true) {
                $details['actorless'] = true;
            }
            $out[] = [
                'id' => (string) ($row['id'] ?? ''),
                'at' => (string) ($row['at'] ?? ''),
                'action' => (string) ($row['action'] ?? ('domain.' . (string) ($row['eventType'] ?? 'event'))),
                'outcome' => (string) ($row['outcome'] ?? 'info'),
                'actorId' => isset($row['actorId']) && is_string($row['actorId']) && $row['actorId'] !== '' ? $row['actorId'] : null,
                'actorName' => (string) ($row['actorName'] ?? ''),
                'targetType' => (string) ($row['targetType'] ?? ''),
                'targetId' => isset($row['targetId']) && $row['targetId'] !== null && $row['targetId'] !== '' ? (string) $row['targetId'] : null,
                'targetLabel' => (string) ($row['targetLabel'] ?? ''),
                'summary' => (string) ($row['summary'] ?? ''),
                'details' => $details,
            ];
        }
        return $out;
    }
}
