<?php

declare(strict_types=1);

namespace TinyTickets\Governance\Audit;

use TinyTickets\Contracts\GovernanceAuditSourceInterface;
use TinyTickets\Services\AppGrantService;

/** Normalises service-principal app credential audit entries. */
final class AppCredentialAuditSource implements GovernanceAuditSourceInterface
{
    public function __construct(private readonly AppGrantService $grants)
    {
    }

    public function id(): string
    {
        return 'credentials';
    }

    public function label(): string
    {
        return 'App credentials audit';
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
            if (($entry['type'] ?? '') !== 'app_credential') {
                continue;
            }
            $outcomeRaw = (string) ($entry['outcome'] ?? 'updated');
            $app = (string) ($entry['app'] ?? '');
            $provider = (string) ($entry['provider'] ?? '');
            $credentialId = (string) ($entry['credentialId'] ?? $entry['clientId'] ?? '');
            $summary = match ($outcomeRaw) {
                'created' => sprintf('App credential %s created for %s -> %s.', $credentialId, $app, $provider),
                'rotated' => sprintf('App credential %s rotated for %s -> %s.', $credentialId, $app, $provider),
                'revoked' => sprintf('App credential %s revoked for %s -> %s.', $credentialId, $app, $provider),
                default => sprintf('App credential %s updated for %s -> %s.', $credentialId, $app, $provider),
            };
            $out[] = [
                'id' => isset($entry['id']) && is_string($entry['id']) ? $entry['id'] : 'credential_' . substr(hash('sha256', (string) json_encode($entry)), 0, 20),
                'at' => (string) ($entry['at'] ?? ''),
                'action' => 'credentials.' . $outcomeRaw,
                'outcome' => $outcomeRaw === 'revoked' ? 'warning' : 'success',
                'actorId' => isset($entry['actorId']) && is_string($entry['actorId']) ? $entry['actorId'] : null,
                'actorName' => (string) ($entry['actorName'] ?? ''),
                'targetType' => 'app_credential',
                'targetId' => $credentialId !== '' ? $credentialId : null,
                'targetLabel' => trim($app . ($provider !== '' ? ' -> ' . $provider : '') . ($credentialId !== '' ? ' - ' . $credentialId : '')),
                'summary' => $summary,
                'details' => [
                    'app' => $app,
                    'provider' => $provider,
                    'credentialId' => $credentialId,
                    'serviceUserId' => $entry['serviceUserId'] ?? null,
                    'serviceUserName' => $entry['serviceUserName'] ?? null,
                    'scopes' => is_array($entry['scopes'] ?? null) ? $entry['scopes'] : [],
                ],
            ];
        }
        return $out;
    }
}
