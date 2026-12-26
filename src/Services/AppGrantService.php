<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;

/**
 * Tenant-scoped cross-app capability grants and audit.
 *
 * Built-in apps declare cross-app scopes in their manifest `requestedGrants`.
 * Until an administrator explicitly customises an app's grants, the effective
 * grant is the intersection of the requested scopes and the provider's
 * exposed scopes (backward-compatible defaults for the in-shell platform).
 * Saving grants writes an explicit tenant decision; revoking every scope is
 * therefore distinct from "not configured yet".
 *
 * Grant checks are always combined with the acting user's own permissions and
 * the provider API's row/field scope. Grants never replace actor permissions.
 */
final class AppGrantService
{
    public const FILE = 'app_grants.json';
    public const AUDIT_FILE = 'app_grant_audit.json';
    public const PROVIDER_TINY_TICKETS = 'tiny_tickets';
    public const APP_WORK_PLAZA = 'work_plaza';
    public const APP_SALE_SAIL = 'sale_sail';
    public const APP_DOC_DRAWER = 'doc_drawer';
    public const DEFAULT_DOC = ['version' => 1, 'grants' => []];
    public const AUDIT_DOC = ['version' => 1, 'entries' => []];
    private const AUDIT_MAX = 250;

    private const SCOPE_DESCRIPTIONS = [
        'service_catalog:read' => 'Read eligible active offerings through the portal-safe catalogue projection.',
        'service_requests:read' => 'Read the acting user\'s own service requests and safe status history.',
        'service_requests:write' => 'Submit eligible catalogue requests and act on the acting user\'s own requests.',
        'approvals:read' => 'Read pending service-request approval steps assigned to the acting user.',
        'approvals:write' => 'Approve, reject or delegate assigned approval steps through the shared approval primitive.',
        'feedback:read' => 'Read the acting user\'s own closure feedback invitations and responses.',
        'knowledge:read' => 'Read published end-user knowledge articles (internal/agent-only articles stay hidden).',
        'incidents:read' => 'Read the acting user\'s own incidents with public-only timelines, or minimal incident projections through a trusted install peer.',
        'incidents:write' => 'Reply to the acting user\'s own incidents, including public reply reopen.',
        'incidents:link' => 'Link and unlink remote installation objects to incidents through trusted install-to-install provider operations (idempotent, audited, minimal projections).',
        'problems:read' => 'Read permitted problem records linked to project delivery context.',
        'projects:read' => 'Read project delivery records through the owning app API.',
        'assets:read' => 'Read CMDB assets/configuration items through the owning app API.',
        'cmdb:reference' => 'Look up minimal configuration item reference labels for portal form fields and validate CI selections.',
        'categories:read' => 'Read active tenant categories exposed by the owning app.',
        'customers:read' => 'Read customer organisations and contacts through the safe Sale Sail projection when the acting user has the narrow Sale Sail provider read permission.',
        'customers:write' => 'Create customer organisations and contacts when transferring a qualified lead, subject to the acting user\'s narrow Sale Sail transfer permission.',
        'contracts:read' => 'Read customer contracts and entitlements through the safe Sale Sail projection when the acting user has the narrow Sale Sail provider read permission.',
        'contracts:write' => 'Create draft customer contracts when transferring a qualified lead, subject to the acting user\'s narrow Sale Sail transfer permission.',
        'provider.observed' => 'Ingest bounded Skywriter observed-state projections for the tenant through the provider callback API.',
        'provider.operations' => 'Ingest Skywriter operation status transitions and results through the provider callback API.',
        'provider.usage' => 'Ingest bounded Skywriter usage summaries through the provider callback API (stage 1 stores receipts only; charging disabled).',
        'provider.heartbeat' => 'Submit Skywriter control/site heartbeat summaries through the provider callback API.',
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PluginCatalog $catalog,
        private readonly UserRepositoryInterface $users,
        private readonly bool $readOnly = false,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?WorkspacePluginService $plugins = null,
        private readonly ?ProviderOperationRegistry $operations = null,
    ) {
    }

    private function authorization(): ?AuthorizationService
    {
        return $this->authorization;
    }

    /** @return array<string, string[]> provider app id => requested scopes */
    public function requestedGrantsByProvider(string $appId): array
    {
        $app = $this->catalog->find($appId);
        if ($app === null) {
            return [];
        }
        $out = [];
        foreach (($app['manifest']['requestedGrants'] ?? []) as $grant) {
            if (!is_array($grant)) {
                continue;
            }
            $provider = trim((string) ($grant['app'] ?? $grant['provider'] ?? ''));
            if ($provider === '') {
                continue;
            }
            $scopes = is_array($grant['scopes'] ?? null) ? $grant['scopes'] : [];
            $clean = [];
            foreach ($scopes as $scope) {
                if (is_string($scope) && trim($scope) !== '' && !in_array(trim($scope), $clean, true)) {
                    $clean[] = trim($scope);
                }
            }
            $existing = $out[$provider] ?? [];
            $out[$provider] = array_values(array_unique(array_merge($existing, $clean)));
        }
        return $out;
    }

    /** @return string[] */
    public function requestedScopes(string $appId, string $providerAppId): array
    {
        return $this->requestedGrantsByProvider($appId)[$providerAppId] ?? [];
    }

    /** @return string[] */
    public function exposedScopes(string $appId): array
    {
        $app = $this->catalog->find($appId);
        $scopes = is_array($app['manifest']['exposedScopes'] ?? null) ? $app['manifest']['exposedScopes'] : [];
        $out = [];
        foreach ($scopes as $scope) {
            if (is_string($scope) && trim($scope) !== '' && !in_array(trim($scope), $out, true)) {
                $out[] = trim($scope);
            }
        }
        return $out;
    }

    public function providerLabel(string $appId): string
    {
        $app = $this->catalog->find($appId);
        return (string) ($app['brand'] ?? $app['label'] ?? $appId);
    }

    public function scopeDescription(string $scope): string
    {
        return self::SCOPE_DESCRIPTIONS[$scope] ?? '';
    }

    /**
     * Effective provider grant state for an app, including requested,
     * available/exposed, effective and explicit/default source.
     *
     * @return array<int, array<string, mixed>>
     */
    public function grantStateFor(string $tenantId, string $callingAppId): array
    {
        $rows = $this->explicitGrantRows($tenantId);
        $explicit = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($row['app'] ?? '') === $callingAppId) {
                $provider = (string) ($row['provider'] ?? '');
                if ($provider !== '') {
                    $explicit[$provider] = $row;
                }
            }
        }
        $out = [];
        foreach ($this->requestedGrantsByProvider($callingAppId) as $provider => $requested) {
            $exposed = $this->exposedScopes($provider);
            $available = array_values(array_intersect($requested, $exposed));
            $row = $explicit[$provider] ?? null;
            $isExplicit = $row !== null;
            if ($isExplicit) {
                $saved = is_array($row['scopes'] ?? null) ? $row['scopes'] : [];
                $granted = array_values(array_intersect($available, array_map('strval', $saved)));
            } else {
                $granted = $available;
            }
            $scopes = [];
            foreach ($requested as $scope) {
                $isAvailable = in_array($scope, $exposed, true);
                $scopes[] = [
                    'id' => $scope,
                    'label' => $scope,
                    'description' => $this->scopeDescription($scope),
                    'available' => $isAvailable,
                    'granted' => in_array($scope, $granted, true),
                ];
            }
            $updatedBy = $isExplicit ? (string) ($row['updatedBy'] ?? '') : null;
            $updatedByName = null;
            if ($updatedBy !== null && $updatedBy !== '') {
                $updatedByName = $this->users->findById($updatedBy)?->name;
            }
            $out[] = [
                'app' => $provider,
                'provider' => $provider,
                'requested' => $requested,
                'exposed' => $exposed,
                'granted' => $granted,
                'explicit' => $isExplicit,
                'source' => $isExplicit ? 'explicit' : 'default',
                'scopes' => $scopes,
                'updatedAt' => $isExplicit ? ($row['updatedAt'] ?? null) : null,
                'updatedBy' => $updatedBy,
                'updatedByName' => $updatedByName,
            ];
        }
        return $out;
    }

    /** @return array<string, array<int, array<string, mixed>>> appId => provider grant rows */
    public function allGrantStates(string $tenantId): array
    {
        $out = [];
        foreach ($this->catalog->all() as $app) {
            $appId = (string) ($app['id'] ?? '');
            if ($appId === '') {
                continue;
            }
            $state = $this->grantStateFor($tenantId, $appId);
            if ($state !== []) {
                $out[$appId] = $state;
            }
        }
        return $out;
    }

    /** @return string[] */
    public function effectiveScopes(string $tenantId, string $callingAppId, string $providerAppId): array
    {
        foreach ($this->grantStateFor($tenantId, $callingAppId) as $row) {
            if (($row['provider'] ?? '') === $providerAppId) {
                return array_values(array_map('strval', $row['granted'] ?? []));
            }
        }
        return [];
    }

    public function isGranted(string $tenantId, string $callingAppId, string $providerAppId, string $scope): bool
    {
        return in_array($scope, $this->effectiveScopes($tenantId, $callingAppId, $providerAppId), true);
    }

    /**
     * Effective scopes after intersecting the tenant grant with the scopes
     * embedded in a delegated app token (if the request uses one).
     *
     * @return string[]
     */
    public function effectiveScopesForContext(AuthContextDTO $ctx, string $callingAppId, string $providerAppId): array
    {
        $effective = $this->effectiveScopes($ctx->tenant->id, $callingAppId, $providerAppId);
        if ($ctx->isAppToken() && $ctx->callingApp === $callingAppId && $ctx->appProvider === $providerAppId) {
            $effective = array_values(array_intersect($effective, $ctx->appScopes ?? []));
        }
        return $effective;
    }

    /**
     * Enforce one or more scopes for an app call and append a bounded audit
     * entry containing the calling app, provider app, acting user and action.
     *
     * @param string|string[] $requiredScopes
     */
    public function authorize(
        AuthContextDTO $ctx,
        string $callingAppId,
        string $providerAppId,
        string|array $requiredScopes,
        string $action = '',
    ): void {
        $required = is_array($requiredScopes) ? $requiredScopes : [$requiredScopes];
        $required = array_values(array_unique(array_filter(array_map('strval', $required), static fn (string $s): bool => $s !== '')));
        $grantEffective = $this->effectiveScopes($ctx->tenant->id, $callingAppId, $providerAppId);
        $tokenScopes = $ctx->isAppToken() ? ($ctx->appScopes ?? []) : $grantEffective;
        $missingGrant = array_values(array_diff($required, $grantEffective));
        $missingToken = $ctx->isAppToken() ? array_values(array_diff($required, $tokenScopes)) : [];
        $missing = array_values(array_unique(array_merge($missingGrant, $missingToken)));
        $reason = null;
        $actualCalling = $ctx->isAppToken() ? (string) $ctx->callingApp : $callingAppId;
        $actualProvider = $ctx->isAppToken() ? (string) $ctx->appProvider : $providerAppId;
        if ($this->plugins !== null) {
            foreach (array_unique([$actualCalling, $actualProvider, $callingAppId, $providerAppId]) as $pluginApp) {
                if ($pluginApp !== '' && !$this->plugins->isEnabled($ctx->tenant->id, $pluginApp)) {
                    $actorFields = $this->auditActorFields($ctx);
                    $this->appendAudit($ctx->tenant->id, array_merge([
                        'type' => 'app_call',
                        'outcome' => 'denied',
                        'app' => $actualCalling,
                        'provider' => $actualProvider,
                        'action' => $action,
                        'scopes' => $required,
                        'missingScopes' => $required,
                        'reason' => 'plugin_disabled',
                        'at' => Dates::now(),
                    ], $actorFields));
                    $label = (string) ($this->catalog->find($pluginApp)['brand'] ?? $pluginApp);
                    throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
                }
            }
        }
        if ($ctx->isActorless()
            && !$this->catalog->allowsActorlessOperation($providerAppId, $action)
            && !($this->operations?->allowsActorless($providerAppId, $action) ?? false)) {
            $reason = 'actorless_forbidden';
        }
        if ($reason === null && $this->authorization !== null) {
            $decision = $this->authorization->decide($ctx, 'core_app_call', 'invoke', CorePolicies::appCallObject(
                $callingAppId,
                $providerAppId,
                $required,
                $grantEffective,
                $tokenScopes,
                $ctx->isAppToken(),
                $ctx->callingApp,
                $ctx->appProvider
            ));
            if (!$decision->allowed) {
                $reason = match ($decision->reason) {
                    \TinyTickets\Dto\AuthorizationDecisionDTO::DENIED_APP_AUDIENCE => 'app_token_audience',
                    \TinyTickets\Dto\AuthorizationDecisionDTO::DENIED_APP_GRANT => 'app_grant_missing',
                    \TinyTickets\Dto\AuthorizationDecisionDTO::DENIED_APP_SCOPE => 'app_token_scope_missing',
                    default => $missingGrant !== [] ? 'app_grant_missing' : 'app_token_scope_missing',
                };
                if ($ctx->isAppToken() && ($ctx->callingApp !== $callingAppId || $ctx->appProvider !== $providerAppId)) {
                    $reason = 'app_token_audience';
                }
            }
        } elseif ($reason === null && $ctx->isAppToken() && ($ctx->callingApp !== $callingAppId || $ctx->appProvider !== $providerAppId)) {
            $reason = 'app_token_audience';
        } elseif ($reason === null && $missing !== []) {
            $reason = $missingGrant !== [] ? 'app_grant_missing' : 'app_token_scope_missing';
        }
        if ($reason !== null) {
            $missingForAudit = $reason === 'app_token_audience' ? $required : ($missing !== [] ? $missing : $required);
            $this->appendAudit($ctx->tenant->id, array_merge([
                'type' => 'app_call',
                'outcome' => 'denied',
                'app' => $ctx->isAppToken() ? $ctx->callingApp : $callingAppId,
                'provider' => $ctx->isAppToken() ? $ctx->appProvider : $providerAppId,
                'action' => $action,
                'scopes' => $required,
                'missingScopes' => $missingForAudit,
                'reason' => $reason,
                'at' => Dates::now(),
            ], $this->auditActorFields($ctx)));
            $label = (string) ($this->catalog->find($callingAppId)['brand'] ?? $callingAppId);
            if ($reason === 'app_token_audience') {
                throw new HttpException(403, 'app_token_audience', 'The delegated app token audience does not match this provider API.', [
                    'app' => $ctx->callingApp,
                    'provider' => $ctx->appProvider,
                    'requiredApp' => $callingAppId,
                    'requiredProvider' => $providerAppId,
                ]);
            }
            if ($reason === 'actorless_forbidden') {
                throw new HttpException(403, 'actorless_forbidden', 'This provider operation does not allow actorless principals.', [
                    'app' => $actualCalling,
                    'provider' => $actualProvider,
                    'operation' => $action,
                ]);
            }
            if ($reason === 'app_token_scope_missing') {
                $missingScopes = $missingToken !== [] ? $missingToken : $required;
                $message = sprintf(
                    'The delegated app token for %s does not include the %s scope%s %s.',
                    $label,
                    $this->providerLabel($providerAppId),
                    count($missingScopes) === 1 ? '' : 's',
                    implode(', ', $missingScopes)
                );
                throw new HttpException(403, $reason, $message, [
                    'app' => $callingAppId,
                    'provider' => $providerAppId,
                    'missingScopes' => $missingScopes,
                ]);
            }
            $missingScopes = $missingGrant !== [] ? $missingGrant : $required;
            $message = sprintf(
                '%s is not granted the %s scope%s %s for this tenant.',
                $label,
                $this->providerLabel($providerAppId),
                count($missingScopes) === 1 ? '' : 's',
                implode(', ', $missingScopes)
            );
            throw new HttpException(403, $reason, $message, [
                'app' => $callingAppId,
                'provider' => $providerAppId,
                'missingScopes' => $missingScopes,
            ]);
        }
        $this->appendAudit($ctx->tenant->id, array_merge([
            'type' => 'app_call',
            'outcome' => 'allowed',
            'app' => $ctx->isAppToken() ? $ctx->callingApp : $callingAppId,
            'provider' => $ctx->isAppToken() ? $ctx->appProvider : $providerAppId,
            'action' => $action,
            'scopes' => $required,
            'at' => Dates::now(),
        ], $this->auditActorFields($ctx)));
    }

    /**
     * Save explicit tenant grant choices for an app. Body shape:
     * `{grants: [{app: "tiny_tickets", scopes: ["scope:read", ...]}]}` or a
     * single `{app: "tiny_tickets", scopes: [...]}` object.
     *
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    public function setGrants(AuthContextDTO $ctx, string $appId, array $input): array
    {
        if ($this->authorization !== null && !$this->authorization->can($ctx, 'core_app_grant', 'manage')) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can configure app grants.');
        } elseif ($this->authorization === null && !$ctx->isMasterAdmin() && !$ctx->can('core:admin.tenant')) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can configure app grants.');
        }
        $app = $this->catalog->find($appId);
        if ($app === null) {
            throw HttpException::validation(['appId' => 'Select a valid app.']);
        }
        $requestedByProvider = $this->requestedGrantsByProvider($appId);
        if ($requestedByProvider === []) {
            throw HttpException::validation(['grants' => 'This app does not request any cross-app grants.']);
        }
        $rawGrants = null;
        if (isset($input['grants']) && is_array($input['grants'])) {
            $rawGrants = $input['grants'];
        } elseif (isset($input['app']) || isset($input['provider'])) {
            $rawGrants = [$input];
        }
        if (!is_array($rawGrants) || $rawGrants === []) {
            throw HttpException::validation(['grants' => 'Provide at least one cross-app grant provider.']);
        }
        $errors = [];
        $normalised = [];
        foreach (array_values($rawGrants) as $index => $grant) {
            if (!is_array($grant)) {
                $errors['grants'] = 'Each grant entry must be an object.';
                continue;
            }
            $provider = trim((string) ($grant['app'] ?? $grant['provider'] ?? ''));
            if ($provider === '' || !isset($requestedByProvider[$provider])) {
                $errors['grants'] = 'Select a provider app declared in this app manifest.';
                continue;
            }
            if (isset($normalised[$provider])) {
                $errors['grants'] = 'Each provider app may only appear once.';
                continue;
            }
            $rawScopes = $grant['scopes'] ?? [];
            if (!is_array($rawScopes)) {
                $errors['scopes'] = 'Scopes must be a list of requested scope identifiers.';
                continue;
            }
            $exposed = $this->exposedScopes($provider);
            $requested = $requestedByProvider[$provider];
            $unknown = [];
            $unavailable = [];
            $clean = [];
            foreach ($rawScopes as $scope) {
                if (!is_string($scope) || trim($scope) === '') {
                    $errors['scopes'] = 'Scopes must be non-empty strings.';
                    continue;
                }
                $scope = trim($scope);
                if (!in_array($scope, $requested, true)) {
                    $unknown[] = $scope;
                    continue;
                }
                if (!in_array($scope, $exposed, true)) {
                    $unavailable[] = $scope;
                    continue;
                }
                if (!in_array($scope, $clean, true)) {
                    $clean[] = $scope;
                }
            }
            if ($unknown !== []) {
                $errors['scopes'] = 'Unrequested scope(s): ' . implode(', ', $unknown) . '.';
            }
            if ($unavailable !== []) {
                $errors['scopes'] = 'Provider does not expose scope(s): ' . implode(', ', $unavailable) . '.';
            }
            if ($errors !== []) {
                continue;
            }
            $ordered = [];
            foreach ($requested as $scope) {
                if (in_array($scope, $clean, true)) {
                    $ordered[] = $scope;
                }
            }
            $normalised[$provider] = $ordered;
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $before = [];
        foreach ($this->grantStateFor($tenantId, $appId) as $row) {
            $before[(string) $row['provider']] = [
                'granted' => $row['granted'],
                'explicit' => $row['explicit'],
                'source' => $row['source'],
            ];
        }
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($appId, $normalised, $ctx, $now): void {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $rows = is_array($doc['grants'] ?? null) ? array_values($doc['grants']) : [];
            $kept = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (($row['app'] ?? null) === $appId && isset($normalised[(string) ($row['provider'] ?? '')])) {
                    continue;
                }
                $kept[] = $row;
            }
            foreach ($normalised as $provider => $scopes) {
                $kept[] = [
                    'app' => $appId,
                    'provider' => $provider,
                    'scopes' => $scopes,
                    'explicit' => true,
                    'updatedAt' => $now,
                    'updatedBy' => $ctx->user->id,
                ];
            }
            $doc['grants'] = $kept;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
        $after = [];
        foreach ($this->grantStateFor($tenantId, $appId) as $row) {
            $after[(string) $row['provider']] = [
                'granted' => $row['granted'],
                'explicit' => $row['explicit'],
                'source' => $row['source'],
            ];
        }
        foreach ($normalised as $provider => $scopes) {
            $this->appendAudit($tenantId, [
                'type' => 'grant_updated',
                'outcome' => 'updated',
                'app' => $appId,
                'provider' => $provider,
                'actorId' => $ctx->user->id,
                'actorName' => $ctx->user->name,
                'scopes' => $scopes,
                'before' => $before[$provider]['granted'] ?? [],
                'after' => $after[$provider]['granted'] ?? $scopes,
                'at' => $now,
            ]);
        }
        return $this->grantStateFor($tenantId, $appId);
    }

    /** Append a bounded audit entry for another app-security operation. @param array<string, mixed> $entry */
    public function recordAudit(string $tenantId, array $entry): void
    {
        $this->appendAudit($tenantId, $entry);
    }

    /** @return array<int, array<string, mixed>> newest first */
    public function auditEntries(string $tenantId, int $limit = 50): array
    {
        return array_slice($this->auditLogForTenant($tenantId), 0, max(1, min(500, $limit)));
    }

    /** @return array<int, array<string, mixed>> newest first, all bounded tenant audit entries */
    public function auditLogForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::AUDIT_FILE, self::AUDIT_DOC);
        $entries = is_array($doc['entries'] ?? null) ? array_values(array_filter($doc['entries'], 'is_array')) : [];
        return array_reverse($entries);
    }

    /** @return array<int, array<string, mixed>> */
    private function explicitGrantRows(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        return is_array($doc['grants'] ?? null) ? array_values(array_filter($doc['grants'], 'is_array')) : [];
    }

    /** @param array<string, mixed> $entry */
    private function appendAudit(string $tenantId, array $entry): void
    {
        if ($this->readOnly) {
            return;
        }
        $this->store->mutateTenant($tenantId, self::AUDIT_FILE, static function (array &$doc) use ($entry): void {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $entries = is_array($doc['entries'] ?? null) ? array_values($doc['entries']) : [];
            $entries[] = $entry;
            if (count($entries) > self::AUDIT_MAX) {
                $entries = array_slice($entries, -self::AUDIT_MAX);
            }
            $doc['entries'] = $entries;
        }, self::AUDIT_DOC);
    }

    /** @return array<string,mixed> actor fields for grant/app-call audit */
    private function auditActorFields(AuthContextDTO $ctx): array
    {
        $peer = [];
        if ($ctx->peerId !== null && $ctx->peerId !== '') {
            $peer = ['peerId' => $ctx->peerId, 'peerInstallId' => $ctx->peerInstallId];
        }
        if ($ctx->isActorless()) {
            return array_merge([
                'actorType' => 'app',
                'actorless' => true,
                'actorName' => $ctx->actorName(),
                'credentialId' => $ctx->credentialId,
            ], $peer);
        }
        return array_merge([
            'actorId' => $ctx->actorId(),
            'actorName' => $ctx->actorName(),
            'actorType' => $ctx->actorKind(),
            'credentialId' => $ctx->credentialId,
        ], $peer);
    }
}
