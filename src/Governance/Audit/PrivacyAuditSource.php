<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\PrivacyRequestService;

/** Normalises privacy request lifecycle events for the unified audit view. */
final class PrivacyAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly PrivacyRequestService $privacyRequests)
    {
    }

    public function id(): string
    {
        return 'privacy';
    }

    public function label(): string
    {
        return 'Privacy request events';
    }

    public function category(): string
    {
        return 'privacy';
    }

    public function app(): string
    {
        return 'governance';
    }

    public function events(string $tenantId): array
    {
        $out = [];
        foreach ($this->privacyRequests->auditEventsForTenant($tenantId) as $event) {
            $type = (string) ($event['eventType'] ?? 'update');
            $outcome = 'info';
            if (str_contains($type, 'rejected') || str_contains($type, 'withdrawn') || str_contains($type, 'override')) {
                $outcome = 'warning';
            } elseif (in_array($type, ['erasure_executed', 'identity_verified', 'export_released', 'status_completed', 'rectification_applied', 'restriction_applied', 'consent_withdrawn'], true)) {
                $outcome = 'success';
            }
            $reference = (string) ($event['reference'] ?? '');
            $out[] = [
                'id' => (string) ($event['id'] ?? ''),
                'at' => (string) ($event['at'] ?? ''),
                'action' => 'privacy.' . $type,
                'outcome' => $outcome,
                'actorId' => $event['byId'] ?? null,
                'actorName' => (string) ($event['byName'] ?? ''),
                'targetType' => 'privacy_request',
                'targetId' => $event['requestId'] ?? null,
                'targetLabel' => trim($reference . ' · ' . str_replace('_', ' ', (string) ($event['requestType'] ?? ''))),
                'summary' => (string) ($event['summary'] ?? ('Privacy request ' . str_replace('_', ' ', $type))),
                'details' => [
                    'reference' => $reference,
                    'requestType' => (string) ($event['requestType'] ?? ''),
                    'requestStatus' => (string) ($event['requestStatus'] ?? ''),
                    'visibility' => (string) ($event['visibility'] ?? 'internal'),
                    'meta' => is_array($event['meta'] ?? null) ? $event['meta'] : [],
                ],
            ];
        }
        return $out;
    }
}
