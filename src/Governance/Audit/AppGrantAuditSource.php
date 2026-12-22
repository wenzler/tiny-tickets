<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\AppGrantService;

/** Normalises app grant changes and app-token call decisions. */
final class AppGrantAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly AppGrantService $grants)
    {
    }

    public function id(): string
    {
        return 'grants';
    }

    public function label(): string
    {
        return 'App grants audit';
    }

    public function category(): string
    {
        return 'security';
    }

    public function app(): string
    {
        return 'platform';
    }

    public function events(string $tenantId): array
    {
        $out = [];
        foreach ($this->grants->auditLogForTenant($tenantId) as $entry) {
            $type = (string) ($entry['type'] ?? 'grant');
            if ($type === 'app_credential') {
                continue;
            }
            $outcomeRaw = (string) ($entry['outcome'] ?? 'updated');
            $action = $type === 'app_call'
                ? 'grants.app_call_' . $outcomeRaw
                : 'grants.' . str_replace(' ', '_', $type);
            $app = (string) ($entry['app'] ?? '');
            $provider = (string) ($entry['provider'] ?? '');
            $summary = match ($type) {
                'grant_updated' => sprintf('Cross-app grants updated: %s -> %s.', $app, $provider),
                'app_call' => sprintf('Cross-app call %s: %s -> %s%s.', $outcomeRaw, $app, $provider, isset($entry['action']) && $entry['action'] !== '' ? ' (' . $entry['action'] . ')' : ''),
                default => sprintf('App grant audit event %s for %s.', str_replace('_', ' ', $type), $app),
            };
            $out[] = [
                'id' => isset($entry['id']) && is_string($entry['id']) ? $entry['id'] : 'grant_' . substr(hash('sha256', (string) json_encode($entry)), 0, 20),
                'at' => (string) ($entry['at'] ?? ''),
                'action' => $action,
                'outcome' => in_array($outcomeRaw, ['denied', 'error', 'failed'], true) ? 'error' : ($type === 'app_call' ? 'success' : 'info'),
                'actorId' => isset($entry['actorId']) && is_string($entry['actorId']) ? $entry['actorId'] : null,
                'actorName' => (string) ($entry['actorName'] ?? ''),
                'targetType' => $type === 'app_call' ? 'app_call' : 'app_grant',
                'targetId' => $app !== '' ? $app : null,
                'targetLabel' => trim($app . ($provider !== '' ? ' -> ' . $provider : '')),
                'summary' => $summary,
                'details' => [
                    'type' => $type,
                    'outcome' => $outcomeRaw,
                    'app' => $app,
                    'provider' => $provider,
                    'action' => $entry['action'] ?? null,
                    'scopes' => is_array($entry['scopes'] ?? null) ? $entry['scopes'] : [],
                    'before' => is_array($entry['before'] ?? null) ? $entry['before'] : null,
                    'after' => is_array($entry['after'] ?? null) ? $entry['after'] : null,
                    'missingScopes' => is_array($entry['missingScopes'] ?? null) ? $entry['missingScopes'] : [],
                    'reason' => $entry['reason'] ?? null,
                ],
            ];
        }
        return $out;
    }
}
