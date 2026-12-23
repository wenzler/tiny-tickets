<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Archive\ArchiveObjectProviderRegistry;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Governance\GovernanceAuditSourceRegistry;
use TinyTickets\Governance\GovernanceEvidenceProviderRegistry;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;

/**
 * Governance-wide audit/evidence ledger.
 *
 * Aggregates tenant-scoped audit sources (lifecycle ledger, compliance audit,
 * privacy request events, data-management log, app-grant/credential audit and
 * connector audit) and cross-app evidence artifacts into a single searchable,
 * filterable, exportable read model with retention KPIs and a compliance
 * exception dashboard. Sources only return tenant-scoped, redacted rows;
 * permission checks and tenant boundaries stay in this service.
 */
final class GovernanceLedgerService
{
    public const SCHEMA = 'tiny-tickets-governance-audit-v1';
    public const BUNDLE_SCHEMA = 'tiny-tickets-governance-audit-bundle-v1';

    public function __construct(
        private readonly DataLifecycleService $lifecycle,
        private readonly ArchiveHoldService $holds,
        private readonly ArchiveObjectProviderRegistry $archiveProviders,
        private readonly GovernanceComplianceService $compliance,
        private readonly PrivacyRequestService $privacyRequests,
        private readonly GovernanceAuditSourceRegistry $auditSources,
        private readonly GovernanceEvidenceProviderRegistry $evidenceProviders,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function authorization(): AuthorizationService
    {
        if ($this->authorization === null) {
            throw new \RuntimeException('Governance authorization service is not configured.');
        }
        return $this->authorization;
    }

    public function canView(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_audit_ledger', 'read');
    }

    /** @return array<string, bool> */
    public function accessPayload(AuthContextDTO $ctx): array
    {
        return $this->authorization()->accessMap($ctx, 'governance_audit_ledger', GovernancePolicies::auditLedgerObject($ctx->tenant->id));
    }

    public function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->canView($ctx)) {
            throw HttpException::forbidden('You do not have permission to view the governance audit and evidence ledger.');
        }
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        return $this->buildPayload($ctx, $params, false);
    }

    /** @param array<string,mixed> $params @return array{filename:string,content:string,contentType:string} */
    public function exportBundle(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $payload = $this->buildPayload($ctx, $params, true);
        $payload['schema'] = self::BUNDLE_SCHEMA;
        $payload['generatedById'] = $ctx->user->id;
        $payload['generatedByName'] = $ctx->user->name;
        $payload['notes'] = [
            'Filtered governance audit events, cross-app evidence index, retention KPIs and compliance exceptions.',
            'The integrity content hash covers the complete bundle except the integrity object itself.',
            'Personal-data before/after values, credential secrets and full data-change payloads are intentionally omitted.',
        ];
        $payload['integrity'] = [
            'algorithm' => 'sha256',
            'contentHash' => hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $stamp = gmdate('Ymd-His', strtotime((string) $payload['generatedAt']) ?: time());
        return [
            'filename' => 'governance-audit-bundle-' . $stamp . '.json',
            'content' => ($json === false ? '{}' : $json) . "\n",
            'contentType' => 'application/json; charset=utf-8',
        ];
    }

    /** @param array<string,mixed> $params @return array{filename:string,content:string,contentType:string} */
    public function exportCsv(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $entity = strtolower(trim((string) ($params['entity'] ?? 'events')));
        if (!in_array($entity, ['events', 'evidence'], true)) {
            throw HttpException::validation(['entity' => 'Choose events or evidence for CSV export.']);
        }
        $filters = $this->parseFilters($params, true);
        $stamp = gmdate('Ymd-His');
        if ($entity === 'evidence') {
            $rows = $this->filterEvidence($this->collectEvidence($ctx), $filters);
            $headers = ['at', 'source', 'app', 'evidenceType', 'status', 'verified', 'reference', 'title', 'targetType', 'targetId', 'targetLabel', 'manifestId', 'hash', 'expiresAt', 'link'];
            $body = [];
            foreach ($rows['items'] as $row) {
                $body[] = [
                    $row['at'], $row['source'], $row['app'], $row['evidenceType'], $row['status'],
                    $row['verified'] ? 'yes' : 'no', $row['reference'], $row['title'], $row['targetType'],
                    $row['targetId'], $row['targetLabel'], $row['manifestId'], $row['hash'], $row['expiresAt'], $row['link'],
                ];
            }
            return ['filename' => 'governance-audit-evidence-' . $stamp . '.csv', 'content' => $this->csv($headers, $body), 'contentType' => 'text/csv; charset=utf-8'];
        }
        $rows = $this->filterEvents($this->collectEvents($ctx->tenant->id), $filters);
        $headers = ['at', 'source', 'category', 'outcome', 'action', 'actorName', 'targetType', 'targetId', 'targetLabel', 'summary'];
        $body = [];
        foreach ($rows['items'] as $row) {
            $body[] = [
                $row['at'], $row['source'], $row['category'], $row['outcome'], $row['action'], $row['actorName'],
                $row['targetType'], $row['targetId'], $row['targetLabel'], $row['summary'],
            ];
        }
        return ['filename' => 'governance-audit-events-' . $stamp . '.csv', 'content' => $this->csv($headers, $body), 'contentType' => 'text/csv; charset=utf-8'];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function buildPayload(AuthContextDTO $ctx, array $params, bool $export): array
    {
        $tenantId = $ctx->tenant->id;
        $filters = $this->parseFilters($params, $export);
        $allEvents = $this->collectEvents($tenantId);
        $allEvidence = $this->collectEvidence($ctx);
        $filteredEvents = $this->filterEvents($allEvents, $filters);
        $filteredEvidence = $this->filterEvidence($allEvidence, $filters);
        $snapshot = $this->lifecycleSnapshot($tenantId);
        $kpis = $this->retentionKpis($snapshot, $allEvidence);
        $exceptions = $this->complianceExceptions($ctx, $allEvents, $allEvidence, $snapshot);
        $exceptionCounts = ['total' => 0, 'rows' => count($exceptions), 'critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'info' => 0];
        foreach ($exceptions as $exception) {
            $count = (int) ($exception['count'] ?? 0);
            $severity = (string) ($exception['severity'] ?? 'info');
            $exceptionCounts['total'] += $count;
            if (array_key_exists($severity, $exceptionCounts)) {
                $exceptionCounts[$severity] += $count;
            }
        }

        $sources = [];
        $sourceAccess = $this->authorization()->accessMap($ctx, 'governance_audit_source', GovernancePolicies::auditLedgerObject($tenantId, 'sources'));
        foreach ($this->auditSources->metadata() as $source) {
            $source['eventCount'] = count(array_filter($allEvents, static fn (array $event): bool => $event['source'] === $source['id']));
            $source['access'] = $sourceAccess;
            $sources[] = $source;
        }
        $evidenceSources = [];
        foreach ($this->evidenceProviders->metadata() as $provider) {
            $provider['evidenceCount'] = count(array_filter($allEvidence, static fn (array $item): bool => $item['source'] === $provider['id']));
            $provider['access'] = $sourceAccess;
            $evidenceSources[] = $provider;
        }

        $bySource = [];
        $byCategory = [];
        $byOutcome = [];
        foreach ($allEvents as $event) {
            $bySource[$event['source']] = ($bySource[$event['source']] ?? 0) + 1;
            $byCategory[$event['category']] = ($byCategory[$event['category']] ?? 0) + 1;
            $byOutcome[$event['outcome']] = ($byOutcome[$event['outcome']] ?? 0) + 1;
        }
        $evidenceBySource = [];
        $evidenceByApp = [];
        $evidenceByStatus = [];
        foreach ($allEvidence as $item) {
            $evidenceBySource[$item['source']] = ($evidenceBySource[$item['source']] ?? 0) + 1;
            $evidenceByApp[$item['app']] = ($evidenceByApp[$item['app']] ?? 0) + 1;
            $evidenceByStatus[$item['status']] = ($evidenceByStatus[$item['status']] ?? 0) + 1;
        }

        return [
            'schema' => self::SCHEMA,
            'generatedAt' => Dates::now(),
            'tenant' => ['id' => $tenantId, 'name' => $ctx->tenant->name, 'slug' => $ctx->tenant->slug],
            'filters' => array_filter($filters, static fn (string $key): bool => !str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY),
            'sources' => $sources,
            'evidenceSources' => $evidenceSources,
            'kpis' => $kpis,
            'exceptions' => $exceptions,
            'exceptionCounts' => $exceptionCounts,
            'counts' => [
                'eventsTotal' => count($allEvents),
                'eventsFiltered' => $filteredEvents['total'],
                'evidenceTotal' => count($allEvidence),
                'evidenceFiltered' => $filteredEvidence['total'],
                'bySource' => $bySource,
                'byCategory' => $byCategory,
                'byOutcome' => $byOutcome,
                'evidenceBySource' => $evidenceBySource,
                'evidenceByApp' => $evidenceByApp,
                'evidenceByStatus' => $evidenceByStatus,
            ],
            'events' => $filteredEvents['items'],
            'evidence' => $filteredEvidence['items'],
            'permissions' => [
                'canView' => true,
                'canExport' => true,
            ],
            'access' => $this->accessPayload($ctx),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function collectEvents(string $tenantId): array
    {
        $out = [];
        foreach ($this->auditSources->all() as $source) {
            try {
                $rows = $source->events($tenantId);
            } catch (Throwable) {
                $rows = [];
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rawId = trim((string) ($row['id'] ?? ''));
                $id = $source->id() . ':' . ($rawId !== '' ? $rawId : substr(hash('sha256', (string) json_encode($row)), 0, 24));
                $outcome = strtolower(trim((string) ($row['outcome'] ?? 'info')));
                if (!in_array($outcome, ['info', 'success', 'warning', 'error'], true)) {
                    $outcome = 'info';
                }
                $out[] = [
                    'id' => $id,
                    'at' => (string) ($row['at'] ?? ''),
                    'source' => $source->id(),
                    'sourceLabel' => $source->label(),
                    'category' => $source->category(),
                    'app' => $source->app(),
                    'action' => (string) ($row['action'] ?? 'event'),
                    'outcome' => $outcome,
                    'actorId' => isset($row['actorId']) && is_string($row['actorId']) ? $row['actorId'] : null,
                    'actorName' => (string) ($row['actorName'] ?? ''),
                    'targetType' => (string) ($row['targetType'] ?? ''),
                    'targetId' => isset($row['targetId']) && $row['targetId'] !== '' ? (string) $row['targetId'] : null,
                    'targetLabel' => (string) ($row['targetLabel'] ?? ''),
                    'summary' => (string) ($row['summary'] ?? ''),
                    'details' => is_array($row['details'] ?? null) ? $row['details'] : [],
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')));
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function collectEvidence(AuthContextDTO $ctx): array
    {
        $out = [];
        foreach ($this->evidenceProviders->all() as $provider) {
            try {
                $rows = $provider->evidence($ctx);
            } catch (Throwable) {
                $rows = [];
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rawId = trim((string) ($row['id'] ?? ''));
                $id = $provider->id() . ':' . ($rawId !== '' ? $rawId : substr(hash('sha256', (string) json_encode($row)), 0, 24));
                $out[] = [
                    'id' => $id,
                    'source' => $provider->id(),
                    'sourceLabel' => $provider->label(),
                    'category' => $provider->category(),
                    'app' => (string) ($row['app'] ?? $provider->app()),
                    'evidenceType' => (string) ($row['evidenceType'] ?? 'evidence'),
                    'reference' => (string) ($row['reference'] ?? ''),
                    'title' => (string) ($row['title'] ?? ''),
                    'status' => (string) ($row['status'] ?? 'unknown'),
                    'verified' => (bool) ($row['verified'] ?? false),
                    'targetType' => (string) ($row['targetType'] ?? ''),
                    'targetId' => isset($row['targetId']) && $row['targetId'] !== '' ? (string) $row['targetId'] : null,
                    'targetLabel' => (string) ($row['targetLabel'] ?? ''),
                    'manifestId' => isset($row['manifestId']) && $row['manifestId'] !== '' ? (string) $row['manifestId'] : null,
                    'hash' => isset($row['hash']) && $row['hash'] !== '' ? (string) $row['hash'] : null,
                    'at' => (string) ($row['at'] ?? ''),
                    'expiresAt' => isset($row['expiresAt']) && $row['expiresAt'] !== '' ? (string) $row['expiresAt'] : null,
                    'link' => isset($row['link']) && $row['link'] !== '' ? (string) $row['link'] : null,
                    'details' => is_array($row['details'] ?? null) ? $row['details'] : [],
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')));
        return $out;
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    private function parseFilters(array $params, bool $export): array
    {
        $fromRaw = trim((string) ($params['from'] ?? ''));
        $toRaw = trim((string) ($params['to'] ?? ''));
        $fromTs = null;
        $toTs = null;
        if ($fromRaw !== '') {
            $fromTs = $this->parseDateFilter($fromRaw, false);
            if ($fromTs === null) {
                throw HttpException::validation(['from' => 'Enter a valid start date or date-time.']);
            }
        }
        if ($toRaw !== '') {
            $toTs = $this->parseDateFilter($toRaw, true);
            if ($toTs === null) {
                throw HttpException::validation(['to' => 'Enter a valid end date or date-time.']);
            }
        }
        $limitMax = $export ? 5000 : 500;
        $evidenceLimitMax = $export ? 2000 : 500;
        $limit = Input::int($params['limit'] ?? null) ?? ($export ? 5000 : 200);
        $evidenceLimit = Input::int($params['evidenceLimit'] ?? null) ?? ($export ? 2000 : 200);
        return [
            'q' => trim((string) ($params['q'] ?? '')),
            'source' => strtolower(trim((string) ($params['source'] ?? ''))),
            'category' => strtolower(trim((string) ($params['category'] ?? ''))),
            'outcome' => strtolower(trim((string) ($params['outcome'] ?? ''))),
            'actor' => trim((string) ($params['actor'] ?? '')),
            'from' => $fromTs !== null ? gmdate('Y-m-d\TH:i:s\Z', $fromTs) : '',
            'to' => $toTs !== null ? gmdate('Y-m-d\TH:i:s\Z', $toTs) : '',
            'evidenceSource' => strtolower(trim((string) ($params['evidenceSource'] ?? ''))),
            'evidenceStatus' => strtolower(trim((string) ($params['evidenceStatus'] ?? ''))),
            'evidenceApp' => strtolower(trim((string) ($params['evidenceApp'] ?? ''))),
            'limit' => max(1, min($limitMax, $limit)),
            'evidenceLimit' => max(1, min($evidenceLimitMax, $evidenceLimit)),
            '_fromTs' => $fromTs,
            '_toTs' => $toTs,
        ];
    }

    private function parseDateFilter(string $value, bool $endOfDay): ?int
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $ts = strtotime($value . ' 00:00:00 UTC');
            if ($ts === false) {
                return null;
            }
            return $endOfDay ? $ts + 86399 : $ts;
        }
        $ts = strtotime($value);
        return $ts === false ? null : $ts;
    }

    /** @param array<int,array<string,mixed>> $events @param array<string,mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    private function filterEvents(array $events, array $filters): array
    {
        $q = mb_strtolower((string) $filters['q']);
        $source = (string) $filters['source'];
        $category = (string) $filters['category'];
        $outcome = (string) $filters['outcome'];
        $actor = mb_strtolower((string) $filters['actor']);
        $fromTs = $filters['_fromTs'] ?? null;
        $toTs = $filters['_toTs'] ?? null;
        $filtered = [];
        foreach ($events as $event) {
            if ($source !== '' && $event['source'] !== $source) {
                continue;
            }
            if ($category !== '' && $event['category'] !== $category) {
                continue;
            }
            if ($outcome !== '' && $event['outcome'] !== $outcome) {
                continue;
            }
            if ($actor !== '') {
                $hayActor = mb_strtolower((string) ($event['actorName'] ?? '') . ' ' . (string) ($event['actorId'] ?? ''));
                if (!str_contains($hayActor, $actor)) {
                    continue;
                }
            }
            if ($fromTs !== null || $toTs !== null) {
                $ts = strtotime((string) ($event['at'] ?? ''));
                if ($ts === false) {
                    continue;
                }
                if ($fromTs !== null && $ts < $fromTs) {
                    continue;
                }
                if ($toTs !== null && $ts > $toTs) {
                    continue;
                }
            }
            if ($q !== '' && !str_contains(mb_strtolower((string) json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $q)) {
                continue;
            }
            $filtered[] = $event;
        }
        return ['items' => array_slice($filtered, 0, (int) $filters['limit']), 'total' => count($filtered)];
    }

    /** @param array<int,array<string,mixed>> $evidence @param array<string,mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    private function filterEvidence(array $evidence, array $filters): array
    {
        $q = mb_strtolower((string) $filters['q']);
        $source = (string) $filters['evidenceSource'];
        $status = (string) $filters['evidenceStatus'];
        $app = (string) $filters['evidenceApp'];
        $fromTs = $filters['_fromTs'] ?? null;
        $toTs = $filters['_toTs'] ?? null;
        $filtered = [];
        foreach ($evidence as $item) {
            if ($source !== '' && $item['source'] !== $source) {
                continue;
            }
            if ($status !== '' && $item['status'] !== $status) {
                continue;
            }
            if ($app !== '' && $item['app'] !== $app) {
                continue;
            }
            if ($fromTs !== null || $toTs !== null) {
                $ts = strtotime((string) ($item['at'] ?? ''));
                if ($ts === false) {
                    continue;
                }
                if ($fromTs !== null && $ts < $fromTs) {
                    continue;
                }
                if ($toTs !== null && $ts > $toTs) {
                    continue;
                }
            }
            if ($q !== '' && !str_contains(mb_strtolower((string) json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), $q)) {
                continue;
            }
            $filtered[] = $item;
        }
        return ['items' => array_slice($filtered, 0, (int) $filters['evidenceLimit']), 'total' => count($filtered)];
    }

    /** @return array<string,mixed> */
    private function lifecycleSnapshot(string $tenantId): array
    {
        $activeRecords = 0;
        foreach ($this->archiveProviders->descriptors() as $objectType => $descriptor) {
            $provider = $this->archiveProviders->providerFor($objectType);
            if ($provider === null) {
                continue;
            }
            try {
                $activeRecords += $provider->activeCount($tenantId, $objectType);
            } catch (Throwable) {
                continue;
            }
        }
        return [
            'policies' => $this->lifecycle->policyRows($tenantId),
            'stage1Entries' => $this->lifecycle->stage1Entries($tenantId),
            'stage2Entries' => $this->lifecycle->stage2Entries($tenantId),
            'tombstones' => $this->lifecycle->tombstones($tenantId),
            'holds' => $this->holds->activeFor($tenantId),
            'reviews' => $this->lifecycle->reviews($tenantId),
            'approvals' => $this->lifecycle->approvals($tenantId),
            'ledger' => $this->lifecycle->ledger($tenantId),
            'activeRecords' => $activeRecords,
        ];
    }

    /** @param array<string,mixed> $snapshot @param array<int,array<string,mixed>> $evidence @return array<string,mixed> */
    private function retentionKpis(array $snapshot, array $evidence): array
    {
        $policies = is_array($snapshot['policies'] ?? null) ? $snapshot['policies'] : [];
        $stage1 = is_array($snapshot['stage1Entries'] ?? null) ? $snapshot['stage1Entries'] : [];
        $stage2 = is_array($snapshot['stage2Entries'] ?? null) ? $snapshot['stage2Entries'] : [];
        $tombstones = is_array($snapshot['tombstones'] ?? null) ? $snapshot['tombstones'] : [];
        $holds = is_array($snapshot['holds'] ?? null) ? $snapshot['holds'] : [];
        $reviews = is_array($snapshot['reviews'] ?? null) ? $snapshot['reviews'] : [];
        $approvals = is_array($snapshot['approvals'] ?? null) ? $snapshot['approvals'] : [];
        $ledger = is_array($snapshot['ledger'] ?? null) ? $snapshot['ledger'] : [];
        $enabledPolicies = count(array_filter($policies, static fn (array $policy): bool => (bool) ($policy['enabled'] ?? true)));
        $pendingDestruction = array_values(array_filter($stage2, static fn (array $row): bool => !empty($row['pendingDestruction'])));
        $blockedDestruction = array_values(array_filter($pendingDestruction, static fn (array $row): bool => ($row['destructionStatus'] ?? '') === 'blocked'));
        $anonymised = array_values(array_filter($stage2, static fn (array $row): bool => !empty($row['anonymisedAt']) || ($row['destructionStatus'] ?? '') === 'anonymised'));
        $pendingApprovals = count(array_filter($approvals, static fn (array $row): bool => ($row['status'] ?? '') === 'pending'));
        $pendingReviews = count(array_filter($reviews, static fn (array $row): bool => ($row['status'] ?? '') === 'pending'));
        $lastArchiveAt = null;
        $lastPolicyUpdatedAt = null;
        foreach ($ledger as $row) {
            $action = (string) ($row['action'] ?? '');
            $at = (string) ($row['at'] ?? '');
            if (in_array($action, ['archive', 'stage2', 'expire', 'restore', 'anonymize'], true) && $at !== '' && ($lastArchiveAt === null || $at > $lastArchiveAt)) {
                $lastArchiveAt = $at;
            }
            if ($action === 'policy_updated' && $at !== '' && ($lastPolicyUpdatedAt === null || $at > $lastPolicyUpdatedAt)) {
                $lastPolicyUpdatedAt = $at;
            }
        }
        $evidenceVerified = count(array_filter($evidence, static fn (array $item): bool => !empty($item['verified'])));
        $evidenceRevoked = count(array_filter($evidence, static fn (array $item): bool => ($item['status'] ?? '') === 'revoked'));
        $evidencePending = count(array_filter($evidence, static fn (array $item): bool => empty($item['verified']) && !in_array((string) ($item['status'] ?? ''), ['revoked', 'superseded', 'expired', 'tombstone'], true)));
        return [
            'activeRecords' => (int) ($snapshot['activeRecords'] ?? 0),
            'policiesEnabled' => $enabledPolicies,
            'policiesTotal' => count($policies),
            'policyCoveragePercent' => count($policies) > 0 ? (int) round($enabledPolicies / count($policies) * 100) : 0,
            'stage1Entries' => count($stage1),
            'stage2Packages' => count($stage2),
            'anonymisedPackages' => count($anonymised),
            'tombstones' => count($tombstones),
            'activeHolds' => count($holds),
            'pendingDestruction' => count($pendingDestruction),
            'blockedDestruction' => count($blockedDestruction),
            'pendingApprovals' => $pendingApprovals,
            'pendingReviews' => $pendingReviews,
            'ledgerEntries' => count($ledger),
            'lastArchiveAt' => $lastArchiveAt,
            'lastPolicyUpdatedAt' => $lastPolicyUpdatedAt,
            'evidenceTotal' => count($evidence),
            'evidenceVerified' => $evidenceVerified,
            'evidencePending' => $evidencePending,
            'evidenceRevoked' => $evidenceRevoked,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $events
     * @param array<int,array<string,mixed>> $evidence
     * @param array<string,mixed> $snapshot
     * @return array<int,array<string,mixed>>
     */
    private function complianceExceptions(AuthContextDTO $ctx, array $events, array $evidence, array $snapshot): array
    {
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $nowTs = strtotime($now) ?: time();
        $assessments = $this->compliance->allAssessments($tenantId);
        $findings = $this->compliance->allFindings($tenantId);
        $schedules = $this->compliance->allSchedules($tenantId);
        $obligations = $this->compliance->mergedObligationRows($tenantId, true);
        $exceptions = [];

        $overdueAssessments = [];
        $pendingBoardAssessments = [];
        foreach ($assessments as $assessment) {
            if (!is_array($assessment)) {
                continue;
            }
            $status = (string) ($assessment['status'] ?? 'draft');
            $dueTs = strtotime((string) ($assessment['dueAt'] ?? ''));
            if (in_array($status, ['draft', 'submitted', 'in_review', 'changes_requested'], true) && $dueTs !== false && $dueTs < $nowTs) {
                $overdueAssessments[] = [
                    'id' => (string) ($assessment['id'] ?? ''),
                    'reference' => (string) ($assessment['reference'] ?? ''),
                    'title' => (string) ($assessment['title'] ?? ''),
                    'status' => $status,
                    'dueAt' => (string) ($assessment['dueAt'] ?? ''),
                    'subject' => (string) ($assessment['subject']['name'] ?? ''),
                    'overdueDays' => (int) floor(($nowTs - $dueTs) / 86400),
                    'link' => '#/governance/compliance',
                ];
            }
            if (!empty($assessment['requiresBoardApproval']) && in_array($status, ['submitted', 'in_review'], true)) {
                $pendingBoardAssessments[] = [
                    'id' => (string) ($assessment['id'] ?? ''),
                    'reference' => (string) ($assessment['reference'] ?? ''),
                    'title' => (string) ($assessment['title'] ?? ''),
                    'status' => $status,
                    'riskScore' => $assessment['riskScore'] ?? null,
                    'approvalId' => $assessment['approvalId'] ?? null,
                    'link' => '#/governance/compliance',
                ];
            }
        }
        $overdueFindings = [];
        $boardFindings = [];
        foreach ($findings as $finding) {
            if (!is_array($finding)) {
                continue;
            }
            $status = (string) ($finding['status'] ?? 'open');
            if (in_array($status, ['accepted', 'closed'], true)) {
                continue;
            }
            $dueTs = strtotime((string) ($finding['dueDate'] ?? ''));
            if ($dueTs !== false && $dueTs < $nowTs) {
                $overdueFindings[] = [
                    'id' => (string) ($finding['id'] ?? ''),
                    'reference' => (string) ($finding['reference'] ?? ''),
                    'title' => (string) ($finding['title'] ?? ''),
                    'status' => $status,
                    'severity' => (string) ($finding['severity'] ?? 'medium'),
                    'dueDate' => (string) ($finding['dueDate'] ?? ''),
                    'ownerName' => (string) ($finding['ownerName'] ?? ''),
                    'overdueDays' => (int) floor(($nowTs - $dueTs) / 86400),
                    'link' => '#/governance/compliance',
                ];
            }
            if (!empty($finding['requiresBoardAcceptance'])) {
                $boardFindings[] = [
                    'id' => (string) ($finding['id'] ?? ''),
                    'reference' => (string) ($finding['reference'] ?? ''),
                    'title' => (string) ($finding['title'] ?? ''),
                    'status' => $status,
                    'severity' => (string) ($finding['severity'] ?? 'medium'),
                    'riskScore' => $finding['riskScore'] ?? null,
                    'residualScore' => $finding['residualScore'] ?? null,
                    'approvalId' => $finding['approvalId'] ?? null,
                    'link' => '#/governance/compliance',
                ];
            }
        }
        $overdueSchedules = [];
        foreach ($schedules as $schedule) {
            if (!is_array($schedule) || ($schedule['active'] ?? true) === false) {
                continue;
            }
            $nextTs = strtotime((string) ($schedule['nextDueAt'] ?? ''));
            if ($nextTs !== false && $nextTs < $nowTs) {
                $overdueSchedules[] = [
                    'id' => (string) ($schedule['id'] ?? ''),
                    'title' => (string) ($schedule['title'] ?? ''),
                    'templateId' => (string) ($schedule['templateId'] ?? ''),
                    'nextDueAt' => (string) ($schedule['nextDueAt'] ?? ''),
                    'subject' => (string) ($schedule['subject']['name'] ?? ''),
                    'link' => '#/governance/compliance',
                ];
            }
        }

        $unownedServices = [];
        $ownerChanged = [];
        try {
            $dossiers = $this->compliance->serviceDossiers($ctx);
            foreach ((is_array($dossiers['exceptions'] ?? null) ? $dossiers['exceptions'] : []) as $exception) {
                if (!is_array($exception)) {
                    continue;
                }
                $type = (string) ($exception['type'] ?? '');
                if ($type === 'unowned_service') {
                    $unownedServices[] = [
                        'id' => (string) ($exception['serviceId'] ?? ''),
                        'serviceId' => (string) ($exception['serviceId'] ?? ''),
                        'serviceName' => (string) ($exception['serviceName'] ?? ''),
                        'message' => (string) ($exception['message'] ?? ''),
                        'link' => '#/governance/services/' . rawurlencode((string) ($exception['serviceId'] ?? '')),
                    ];
                } elseif ($type === 'owner_changed') {
                    $ownerChanged[] = [
                        'id' => (string) ($exception['serviceId'] ?? ''),
                        'serviceId' => (string) ($exception['serviceId'] ?? ''),
                        'serviceName' => (string) ($exception['serviceName'] ?? ''),
                        'count' => (int) ($exception['count'] ?? 0),
                        'message' => (string) ($exception['message'] ?? ''),
                        'link' => '#/governance/services/' . rawurlencode((string) ($exception['serviceId'] ?? '')),
                    ];
                }
            }
        } catch (Throwable) {
            // Dossier exceptions are optional if the actor cannot read dossier data.
        }

        $rejectedEvidenceObligations = [];
        $missingOwnerObligations = [];
        $pendingEvidenceObligations = [];
        foreach ($obligations as $obligation) {
            if (!is_array($obligation) || ($obligation['active'] ?? true) === false) {
                continue;
            }
            $tenantManaged = !empty($obligation['overridden']) || empty($obligation['builtIn']);
            if (!$tenantManaged) {
                continue;
            }
            $status = (string) ($obligation['evidenceStatus'] ?? 'pending');
            $ownerId = trim((string) ($obligation['evidenceOwnerId'] ?? ''));
            $item = [
                'id' => (string) ($obligation['id'] ?? ''),
                'title' => (string) ($obligation['title'] ?? ''),
                'regulator' => (string) ($obligation['regulator'] ?? ''),
                'evidenceStatus' => $status,
                'evidenceOwnerName' => (string) ($obligation['evidenceOwnerName'] ?? ''),
                'link' => '#/governance/compliance',
            ];
            if ($ownerId === '') {
                $missingOwnerObligations[] = $item;
            } elseif ($status === 'rejected') {
                $rejectedEvidenceObligations[] = $item;
            } elseif (in_array($status, ['pending', 'in_progress', 'provided'], true)) {
                $pendingEvidenceObligations[] = $item;
            }
        }

        $privacySummary = $this->privacyRequests->auditSummaryForTenant($tenantId);
        $overduePrivacy = [];
        foreach ((is_array($privacySummary['overdue'] ?? null) ? $privacySummary['overdue'] : []) as $row) {
            $row['link'] = '#/governance/privacy';
            $overduePrivacy[] = $row;
        }

        $stage2 = is_array($snapshot['stage2Entries'] ?? null) ? $snapshot['stage2Entries'] : [];
        $blockedDestruction = [];
        $pendingDestruction = [];
        foreach ($stage2 as $entry) {
            if (!is_array($entry) || empty($entry['pendingDestruction'])) {
                continue;
            }
            $item = [
                'id' => (string) ($entry['id'] ?? ''),
                'objectType' => (string) ($entry['objectType'] ?? ''),
                'label' => (string) ($entry['label'] ?? $entry['objectId'] ?? ''),
                'status' => (string) ($entry['destructionStatus'] ?? ''),
                'stage2EnteredAt' => (string) ($entry['stage2EnteredAt'] ?? ''),
                'blockedByHolds' => is_array($entry['blockedByHolds'] ?? null) ? $entry['blockedByHolds'] : [],
                'link' => '#/governance',
            ];
            if (($entry['destructionStatus'] ?? '') === 'blocked') {
                $blockedDestruction[] = $item;
            } else {
                $pendingDestruction[] = $item;
            }
        }
        $pendingApprovals = [];
        foreach ((is_array($snapshot['approvals'] ?? null) ? $snapshot['approvals'] : []) as $approval) {
            if (!is_array($approval) || ($approval['status'] ?? '') !== 'pending') {
                continue;
            }
            $pendingApprovals[] = [
                'id' => (string) ($approval['id'] ?? ''),
                'action' => (string) ($approval['action'] ?? ''),
                'objectType' => (string) ($approval['objectType'] ?? ''),
                'label' => (string) ($approval['label'] ?? $approval['objectId'] ?? ''),
                'requestedByName' => (string) ($approval['requestedByName'] ?? ''),
                'requestedAt' => (string) ($approval['requestedAt'] ?? ''),
                'link' => '#/governance',
            ];
        }
        $pendingReviews = [];
        foreach ((is_array($snapshot['reviews'] ?? null) ? $snapshot['reviews'] : []) as $review) {
            if (!is_array($review) || ($review['status'] ?? '') !== 'pending') {
                continue;
            }
            $pendingReviews[] = [
                'id' => (string) ($review['id'] ?? ''),
                'objectType' => (string) ($review['objectType'] ?? ''),
                'label' => (string) ($review['label'] ?? $review['objectId'] ?? ''),
                'stage' => (string) ($review['stage'] ?? ''),
                'requestedAt' => (string) ($review['requestedAt'] ?? ''),
                'link' => '#/governance',
            ];
        }
        $activeHolds = [];
        foreach ((is_array($snapshot['holds'] ?? null) ? $snapshot['holds'] : []) as $hold) {
            if (!is_array($hold)) {
                continue;
            }
            $activeHolds[] = [
                'id' => (string) ($hold['id'] ?? ''),
                'objectType' => (string) ($hold['objectType'] ?? 'all'),
                'objectId' => $hold['objectId'] ?? null,
                'reference' => (string) ($hold['reference'] ?? ''),
                'reason' => (string) ($hold['reason'] ?? ''),
                'link' => '#/governance',
            ];
        }

        $deniedCalls = [];
        $connectorFailures = [];
        foreach ($events as $event) {
            if (($event['source'] ?? '') === 'grants' && ($event['action'] ?? '') === 'grants.app_call_denied') {
                $deniedCalls[] = [
                    'id' => (string) ($event['id'] ?? ''),
                    'at' => (string) ($event['at'] ?? ''),
                    'summary' => (string) ($event['summary'] ?? ''),
                    'actorName' => (string) ($event['actorName'] ?? ''),
                    'targetLabel' => (string) ($event['targetLabel'] ?? ''),
                    'link' => '#/admin/apps',
                ];
            } elseif (($event['source'] ?? '') === 'connectors' && ($event['outcome'] ?? '') === 'error') {
                $connectorFailures[] = [
                    'id' => (string) ($event['id'] ?? ''),
                    'at' => (string) ($event['at'] ?? ''),
                    'summary' => (string) ($event['summary'] ?? ''),
                    'actorName' => (string) ($event['actorName'] ?? ''),
                    'targetLabel' => (string) ($event['targetLabel'] ?? ''),
                    'link' => '#/drawer',
                ];
            }
        }

        $revokedEvidence = [];
        $unverifiedEvidence = [];
        foreach ($evidence as $item) {
            $status = (string) ($item['status'] ?? '');
            if ($status === 'revoked' || !empty($item['details']['revokedAt'])) {
                $revokedEvidence[] = [
                    'id' => (string) ($item['id'] ?? ''),
                    'title' => (string) ($item['title'] ?? ''),
                    'source' => (string) ($item['source'] ?? ''),
                    'status' => $status,
                    'manifestId' => $item['manifestId'] ?? null,
                    'at' => (string) ($item['at'] ?? ''),
                    'link' => $item['link'] ?? null,
                ];
            } elseif (!empty($item['manifestId']) && empty($item['verified']) && !in_array($status, ['revoked', 'superseded'], true)) {
                $unverifiedEvidence[] = [
                    'id' => (string) ($item['id'] ?? ''),
                    'title' => (string) ($item['title'] ?? ''),
                    'source' => (string) ($item['source'] ?? ''),
                    'status' => $status,
                    'manifestId' => $item['manifestId'] ?? null,
                    'at' => (string) ($item['at'] ?? ''),
                    'link' => $item['link'] ?? null,
                ];
            }
        }

        $add = function (string $code, string $category, string $severity, string $source, string $message, array $items) use (&$exceptions): void {
            $count = count($items);
            if ($count === 0) {
                return;
            }
            $exceptions[] = [
                'code' => $code,
                'category' => $category,
                'severity' => $severity,
                'source' => $source,
                'count' => $count,
                'message' => $message,
                'items' => array_slice(array_values($items), 0, 50),
            ];
        };

        $add('overdue_assessments', 'compliance', 'high', 'compliance', count($overdueAssessments) . ' overdue assessment cycle(s).', $overdueAssessments);
        $add('overdue_findings', 'compliance', 'high', 'compliance', count($overdueFindings) . ' overdue finding(s).', $overdueFindings);
        $add('high_findings_awaiting_board', 'compliance', 'high', 'compliance', count($boardFindings) . ' board-required finding(s) awaiting risk acceptance.', $boardFindings);
        $add('assessment_board_approval_pending', 'compliance', 'medium', 'compliance', count($pendingBoardAssessments) . ' high-risk assessment(s) awaiting governing-body approval.', $pendingBoardAssessments);
        $add('overdue_schedules', 'compliance', 'high', 'compliance', count($overdueSchedules) . ' assessment schedule(s) overdue.', $overdueSchedules);
        $add('unowned_services', 'compliance', 'medium', 'compliance', count($unownedServices) . ' service(s) have no accountable owner.', $unownedServices);
        $add('service_owner_changed', 'compliance', 'medium', 'compliance', count($ownerChanged) . ' service(s) have assessments whose owner snapshot differs from the current owner.', $ownerChanged);
        $add('obligation_evidence_rejected', 'compliance', 'high', 'compliance', count($rejectedEvidenceObligations) . ' obligation(s) have rejected evidence.', $rejectedEvidenceObligations);
        $add('obligation_evidence_owner_missing', 'compliance', 'medium', 'compliance', count($missingOwnerObligations) . ' tenant-managed obligation(s) have no evidence owner.', $missingOwnerObligations);
        $add('obligation_evidence_pending', 'compliance', 'low', 'compliance', count($pendingEvidenceObligations) . ' tenant-managed obligation(s) still await evidence.', $pendingEvidenceObligations);
        $add('overdue_privacy_requests', 'privacy', 'high', 'privacy', count($overduePrivacy) . ' privacy request(s) overdue.', $overduePrivacy);
        $add('blocked_archive_destruction', 'retention', 'high', 'lifecycle', count($blockedDestruction) . ' archive package(s) are blocked from destruction by legal/retention holds.', $blockedDestruction);
        $add('pending_archive_destruction', 'retention', 'medium', 'lifecycle', count($pendingDestruction) . ' archive package(s) are pending destruction or review action.', $pendingDestruction);
        $add('pending_lifecycle_approvals', 'retention', 'medium', 'lifecycle', count($pendingApprovals) . ' four-eyes lifecycle approval(s) are pending.', $pendingApprovals);
        $add('pending_lifecycle_reviews', 'retention', 'low', 'lifecycle', count($pendingReviews) . ' archived record review(s) are pending.', $pendingReviews);
        $add('active_legal_holds', 'retention', 'info', 'lifecycle', count($activeHolds) . ' active legal/retention hold(s) apply.', $activeHolds);
        $add('denied_app_calls', 'security', 'medium', 'grants', count($deniedCalls) . ' cross-app API call(s) were denied by grant/scope policy.', $deniedCalls);
        $add('connector_failures', 'integration', 'medium', 'connectors', count($connectorFailures) . ' Doc Drawer connector invocation(s) failed.', $connectorFailures);
        $add('revoked_evidence', 'evidence', 'high', 'evidence', count($revokedEvidence) . ' evidence artifact(s) are revoked.', $revokedEvidence);
        $add('unverified_evidence', 'evidence', 'medium', 'evidence', count($unverifiedEvidence) . ' evidence manifest(s) could not be verified.', $unverifiedEvidence);

        $rank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3, 'info' => 4];
        usort($exceptions, static fn (array $a, array $b): int => ($rank[$a['severity']] ?? 9) <=> ($rank[$b['severity']] ?? 9) ?: strcmp((string) $a['code'], (string) $b['code']));
        return $exceptions;
    }

    /** @param string[] $headers @param array<int,array<int,mixed>> $rows */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }
        fputcsv($handle, $headers, ',', '"', '', "\n");
        foreach ($rows as $row) {
            $safe = [];
            foreach ($row as $value) {
                $text = $value === null ? '' : (string) $value;
                if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    $text = "'" . $text;
                }
                $safe[] = $text;
            }
            fputcsv($handle, $safe, ',', '"', '', "\n");
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);
        return is_string($content) ? $content : '';
    }
}
