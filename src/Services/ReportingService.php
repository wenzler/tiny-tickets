<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\ImprovementActionDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\PirDTO;
use TinyTickets\Dto\ProblemDTO;
use TinyTickets\Dto\ReleaseDTO;
use TinyTickets\Dto\ReportQueryDTO;
use TinyTickets\Dto\SlaDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Service-owner report read model. Service-level aggregation is delegated to
 * ServiceProfileService so the owner report and service profile workspace
 * share one calculation.
 */
final class ReportingService
{
    public function __construct(
        private readonly AssetRepositoryInterface $assets,
        private readonly ServiceProfileService $serviceProfiles,
        private readonly ?VulnerabilityService $vulnerabilities = null,
        private readonly ?ReportingQueryService $queries = null,
        private readonly ?ItsmConfig $config = null,
        private readonly ?SlaService $sla = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?ChangeRepositoryInterface $changes = null,
        private readonly ?KnowledgeService $knowledgeService = null,
    ) {
    }

    private function reportObject(AuthContextDTO $ctx): array
    {
        return ['id' => 'service_owner', 'tenantId' => $ctx->tenant->id, 'userId' => $ctx->user->id];
    }

    private function allowsReport(AuthContextDTO $ctx, string $operation): bool
    {
        if ($this->authorization === null) {
            return match ($operation) {
                'service_owner' => true,
                'read', 'export', 'kpi_read', 'service_owner_all' => $ctx->can('app:tiny_tickets:reports.view'),
                default => false,
            };
        }
        return $this->authorization->can($ctx, 'report', $operation, $this->reportObject($ctx));
    }

    /** @return array<string, bool> */
    private function reportAccess(AuthContextDTO $ctx): array
    {
        $operations = ['read', 'export', 'kpi_read', 'service_owner', 'service_owner_all'];
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'report', $this->reportObject($ctx), $operations);
        }
        $access = [];
        foreach ($operations as $operation) {
            $access[$operation] = $this->allowsReport($ctx, $operation);
        }
        return $access;
    }

    /** @param array<string, AssetDTO> $assetsById @param array<string, ChangeDTO> $changesById */
    private function datasetFilter(string $collection, AuthContextDTO $ctx, array $assetsById, array $changesById): ?callable
    {
        if ($this->authorization === null) {
            return null;
        }
        $auth = $this->authorization;
        return match ($collection) {
            'tickets' => static fn (array $row): bool => $auth->isVisible($ctx, 'incident', IncidentPolicies::ticketObject(TicketDTO::fromArray($row)), 'read'),
            'changes' => static function (array $row) use ($auth, $ctx, $assetsById): bool {
                $object = ChangePolicies::changeObject(ChangeDTO::fromArray($row), $assetsById);
                return $auth->isVisible($ctx, 'change', $object, 'read_full')
                    || $auth->isVisible($ctx, 'change', $object, 'read_basic');
            },
            'releases' => static fn (array $row): bool => $auth->isVisible($ctx, 'release', ChangePolicies::releaseObject(ReleaseDTO::fromArray($row), $changesById, $assetsById), 'read'),
            'problems' => static fn (array $row): bool => $auth->isVisible($ctx, 'problem', ProblemPolicies::problemObject(ProblemDTO::fromArray($row)), 'read'),
            'service_requests' => static fn (array $row): bool => $auth->isVisible($ctx, 'service_request', IncidentPolicies::serviceRequestObject(ServiceRequestDTO::fromArray($row)), 'read'),
            'knowledge' => static fn (array $row): bool => $auth->isVisible($ctx, 'knowledge_article', KnowledgePolicies::articleObject(KnowledgeArticleDTO::fromArray($row)), 'read'),
            'improvement_actions' => static fn (array $row): bool => $auth->isVisible($ctx, 'improvement_action', ImprovementPolicies::actionObject(ImprovementActionDTO::fromArray($row)), 'read'),
            'pirs' => static fn (array $row): bool => $auth->isVisible($ctx, 'pir', ImprovementPolicies::pirObject(PirDTO::fromArray($row)), 'read'),
            'feedback' => static fn (array $row): bool => $auth->isVisible($ctx, 'feedback', ImprovementPolicies::feedbackObject(FeedbackDTO::fromArray($row)), 'read'),
            'customer_organisations' => static fn (array $row): bool => $auth->isVisible($ctx, 'customer_organisation', CustomerPolicies::organisationObject(CustomerOrganisationDTO::fromArray($row)), 'read'),
            'customer_contracts' => static fn (array $row): bool => $auth->isVisible($ctx, 'contract', CustomerPolicies::contractObject(ContractDTO::fromArray($row)), 'read'),
            default => null,
        };
    }

    /** @param array<int, FeedbackDTO> $items */
    private function summarizeFeedback(array $items): array
    {
        $scores = [];
        $byScore = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $pending = 0;
        $responses = 0;
        foreach ($items as $feedback) {
            if ($feedback->status === 'submitted' && $feedback->score !== null) {
                $scores[] = $feedback->score;
                $byScore[$feedback->score] = ($byScore[$feedback->score] ?? 0) + 1;
                $responses++;
            } else {
                $pending++;
            }
        }
        $count = count($scores);
        return [
            'total' => count($items),
            'responses' => $responses,
            'pending' => $pending,
            'averageScore' => $count > 0 ? round(array_sum($scores) / $count, 2) : null,
            'satisfactionPercent' => $count > 0 ? (int) round((($byScore[4] + $byScore[5]) / $count) * 100) : null,
            'byScore' => $byScore,
        ];
    }

    public function serviceOwnerReport(AuthContextDTO $ctx, ?string $serviceId = null): array
    {
        $tenantId = $ctx->tenant->id;
        $userId = $ctx->user->id;
        $canViewAll = $this->allowsReport($ctx, 'service_owner_all');
        $snapshot = $this->serviceProfiles->visibleSnapshot($ctx, $canViewAll);
        $allAssets = $snapshot['assets'];
        $scopeAssets = $canViewAll
            ? $allAssets
            : array_values(array_filter($allAssets, static fn ($asset): bool => $asset->ownerId === $userId));
        if ($canViewAll && $serviceId !== null && $serviceId !== '') {
            $scopeAssets = array_values(array_filter($scopeAssets, static fn ($asset): bool => $asset->type === 'service' && $asset->id === $serviceId));
        }
        $owned = $scopeAssets;
        $now = (string) $snapshot['generatedAt'];
        $today = substr($now, 0, 10);
        $in90 = gmdate('Y-m-d', strtotime($today . ' +90 days'));

        $health = ['refreshDue' => [], 'eol' => [], 'vendorSupport' => [], 'compliance' => []];
        $soon = static function (?string $date) use ($today, $in90): ?array {
            if ($date === null || $date === '') {
                return null;
            }
            $days = (int) floor((strtotime($date . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
            if ($days > 90) {
                return null;
            }
            return ['daysUntil' => $days, 'overdue' => $days < 0, 'dueSoon' => $days >= 0];
        };
        foreach ($owned as $asset) {
            $base = ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name, 'type' => $asset->type, 'criticality' => $asset->criticality, 'environment' => $asset->environment];
            foreach (['refreshDate' => 'refreshDue', 'endOfSupportDate' => 'eol', 'vendorSupportEndDate' => 'vendorSupport', 'complianceExpiry' => 'compliance'] as $field => $bucket) {
                $date = $asset->$field;
                $info = $date !== null ? $soon($date) : null;
                if ($info !== null) {
                    $health[$bucket][] = $base + ['date' => $date] + $info;
                }
            }
            if ($asset->complianceStatus === 'non_compliant') {
                $health['compliance'][] = $base + ['date' => $asset->complianceExpiry, 'daysUntil' => null, 'overdue' => true, 'status' => $asset->complianceStatus];
            }
        }
        foreach ($health as &$rows) {
            usort($rows, static fn ($x, $y): int => strcmp((string) ($x['date'] ?? '9999'), (string) ($y['date'] ?? '9999')));
        }
        unset($rows);

        $allTickets = $snapshot['tickets'];
        $allFeedback = $snapshot['feedback'];
        $ticketAssetIds = [];
        foreach ($allTickets as $ticket) {
            $ticketAssetIds[$ticket->id] = $ticket->assetIds;
        }

        $services = [];
        $backlog = ['incidents' => [], 'changes' => [], 'problems' => [], 'serviceRequests' => []];
        $backlogSeen = ['incidents' => [], 'changes' => [], 'problems' => [], 'serviceRequests' => []];
        $addBacklog = static function (string $key, array $row) use (&$backlog, &$backlogSeen): void {
            if (isset($backlogSeen[$key][$row['id']])) {
                return;
            }
            $backlogSeen[$key][$row['id']] = true;
            $backlog[$key][] = $row;
        };
        foreach ($owned as $asset) {
            if ($asset->type !== 'service') {
                continue;
            }
            $analysis = $this->serviceProfiles->analyzeService($asset, $snapshot);
            $services[] = $this->serviceProfiles->publicSummary($analysis);
            foreach ($analysis['openIncidents'] as $ticket) {
                $addBacklog('incidents', ['id' => $ticket->id, 'reference' => $ticket->number, 'title' => $ticket->title, 'status' => $ticket->status, 'service' => $asset->ciNumber]);
            }
            foreach ($analysis['activeChanges'] as $change) {
                $addBacklog('changes', ['id' => $change->id, 'reference' => $change->reference, 'title' => $change->title, 'status' => $change->status, 'service' => $asset->ciNumber]);
            }
            foreach ($analysis['openProblems'] as $problem) {
                $addBacklog('problems', ['id' => $problem->id, 'reference' => $problem->reference, 'title' => $problem->title, 'status' => $problem->status, 'service' => $asset->ciNumber]);
            }
            foreach ($analysis['openRequests'] as $request) {
                $addBacklog('serviceRequests', ['id' => $request->id, 'reference' => $request->reference, 'title' => $request->title, 'status' => $request->status, 'service' => $asset->ciNumber]);
            }
        }

        $assetById = $snapshot['assetsById'];
        $dependencyClosure = static function (array $startIds) use ($assetById): array {
            $ids = [];
            $queue = $startIds;
            while ($queue !== []) {
                $id = array_shift($queue);
                if (!is_string($id) || isset($ids[$id]) || !isset($assetById[$id])) {
                    continue;
                }
                $ids[$id] = true;
                foreach ($assetById[$id]->dependsOnIds as $dep) {
                    $queue[] = $dep;
                }
            }
            return $ids;
        };
        $allFindings = $snapshot['findings'];
        $ownedClosure = $dependencyClosure(array_map(static fn ($a): string => $a->id, $owned));
        $scopedFindings = array_values(array_filter($allFindings, static fn (array $f): bool => isset($ownedClosure[$f['asset']['id']])));
        $ownedAssetIds = [];
        foreach ($owned as $asset) {
            $ownedAssetIds[$asset->id] = true;
        }
        $ownedFeedback = array_values(array_filter($allFeedback, static function (FeedbackDTO $feedback) use ($ownedAssetIds, $ticketAssetIds): bool {
            foreach (($ticketAssetIds[$feedback->ticketId] ?? []) as $assetId) {
                if (isset($ownedAssetIds[$assetId])) {
                    return true;
                }
            }
            return false;
        }));

        return [
            'generatedAt' => $now,
            'owner' => ['id' => $ctx->user->id, 'name' => $ctx->user->name],
            'serviceId' => $serviceId,
            'canViewAll' => $canViewAll,
            'access' => $this->reportAccess($ctx),
            'satisfaction' => $this->summarizeFeedback($ownedFeedback),
            'ownedCiCount' => count($owned),
            'ownedServiceCount' => count($services),
            'ownedStuff' => array_map(static fn ($asset): array => [
                'id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name, 'type' => $asset->type,
                'criticality' => $asset->criticality, 'environment' => $asset->environment, 'lifecycleStatus' => $asset->lifecycleStatus,
            ], $owned),
            'cmdbHealth' => $health,
            'services' => $services,
            'kcsMissingCoverage' => array_values(array_map(static fn ($s): array => ['id' => $s['id'], 'ciNumber' => $s['ciNumber'], 'name' => $s['name']], array_filter($services, static fn ($s): bool => $s['kcs']['missingCoverage']))),
            'backlog' => array_merge(['counts' => [
                'incidents' => count($backlog['incidents']),
                'changes' => count($backlog['changes']),
                'problems' => count($backlog['problems']),
                'serviceRequests' => count($backlog['serviceRequests']),
            ]], $backlog),
            'vulnerabilities' => [
                'summary' => $this->vulnerabilities !== null
                    ? $this->vulnerabilities->summarize($scopedFindings)
                    : ['total' => 0, 'bySeverity' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0], 'affectedCiCount' => 0],
                'findings' => $scopedFindings,
                'importedCount' => $this->vulnerabilities !== null ? $this->vulnerabilities->countForTenant($tenantId) : 0,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function definitionsFor(AuthContextDTO $ctx): array
    {
        if (!$this->allowsReport($ctx, 'read')) {
            throw HttpException::forbidden('Reports are restricted to manager roles with reports.view.');
        }
        return $this->reportDefinitions();
    }

    /** @return array<string, mixed> */
    public function reportDefinitions(): array
    {
        $reports = $this->config?->get('reports', []);
        if (!is_array($reports)) {
            return ['definitions' => [], 'limits' => [], 'metricFormats' => []];
        }
        return [
            'definitions' => is_array($reports['definitions'] ?? null) ? $reports['definitions'] : [],
            'limits' => is_array($reports['jsonModeLimits'] ?? null) ? $reports['jsonModeLimits'] : [],
            'metricFormats' => is_array($reports['metricFormats'] ?? null) ? $reports['metricFormats'] : [],
        ];
    }

    private function requireReportsView(AuthContextDTO $ctx): void
    {
        if (!$this->allowsReport($ctx, 'read')) {
            throw HttpException::forbidden('Reports are restricted to manager roles with reports.view.');
        }
    }

    /**
     * Bounded KPI report with explicit date range, timezone, filters and row
     * limits. Uses ReportingQueryService so SQLite pushes predicates into SQL
     * and JSON mode documents its bounded scan limit.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function kpiReport(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireReportsView($ctx);
        if ($this->queries === null) {
            throw new HttpException(500, 'reporting_unavailable', 'Reporting query service is not configured.');
        }
        $meta = $this->reportDefinitions();
        $limits = is_array($meta['limits'] ?? null) ? $meta['limits'] : [];
        $q = ReportQueryDTO::fromInput($ctx, $params, $limits);
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $todayLocal = (new \DateTimeImmutable('now', new \DateTimeZone($q->timezone)))->format('Y-m-d');
        $datasets = [];
        $read = function (string $collection, bool $applyDate = true, ?callable $filter = null) use ($tenantId, $q, &$datasets): array {
            $res = $this->queries->query($tenantId, $collection, $q, $q->limit, $applyDate, $filter);
            $datasets[$collection] = ['rows' => count($res['rows']), 'matched' => $res['total'], 'truncated' => $res['truncated'], 'mode' => $res['mode'], 'scanned' => $res['scanned']];
            return $res['rows'];
        };
        $assetsById = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        $changesById = [];
        if ($this->changes !== null) {
            foreach ($this->changes->forTenant($tenantId) as $change) {
                $changesById[$change->id] = $change;
            }
        }
        $filter = fn (string $collection): ?callable => $this->datasetFilter($collection, $ctx, $assetsById, $changesById);

        $ticketRows = $read('tickets', true, $filter('tickets'));
        $tickets = array_map(static fn (array $r): TicketDTO => TicketDTO::fromArray($r), $ticketRows);
        $ticketIds = [];
        foreach ($tickets as $ticket) { $ticketIds[$ticket->id] = true; }
        $ticketFiltersActive = $q->serviceId !== null || $q->groupId !== null || $q->priority !== null || $q->category !== null
            || $q->customerOrganisationId !== null || $q->contractId !== null;

        $feedbackRows = $read('feedback', true, $filter('feedback'));
        $feedbacks = [];
        foreach ($feedbackRows as $row) {
            $fb = FeedbackDTO::fromArray($row);
            if ($ticketFiltersActive && !isset($ticketIds[$fb->ticketId])) {
                continue;
            }
            $feedbacks[] = $fb;
        }
        $changes = array_map(static fn (array $r): ChangeDTO => ChangeDTO::fromArray($r), $read('changes', true, $filter('changes')));
        $releases = array_map(static fn (array $r): ReleaseDTO => ReleaseDTO::fromArray($r), $read('releases', true, $filter('releases')));
        $problems = array_map(static fn (array $r): ProblemDTO => ProblemDTO::fromArray($r), $read('problems', true, $filter('problems')));
        $requests = array_map(static fn (array $r): ServiceRequestDTO => ServiceRequestDTO::fromArray($r), $read('service_requests', true, $filter('service_requests')));
        $knowledge = array_map(static fn (array $r): KnowledgeArticleDTO => KnowledgeArticleDTO::fromArray($r), $read('knowledge', true, $filter('knowledge')));
        $improvementActions = array_map(static fn (array $r): ImprovementActionDTO => ImprovementActionDTO::fromArray($r), $read('improvement_actions', true, $filter('improvement_actions')));
        $pirs = array_map(static fn (array $r): PirDTO => PirDTO::fromArray($r), $read('pirs', true, $filter('pirs')));
        if ($ticketFiltersActive) {
            $pirs = array_values(array_filter($pirs, static fn (PirDTO $p): bool => $p->ticketId !== null && isset($ticketIds[$p->ticketId])));
        }
        $organisations = array_map(static fn (array $r): CustomerOrganisationDTO => CustomerOrganisationDTO::fromArray($r), $read('customer_organisations', false, $filter('customer_organisations')));
        $contracts = array_map(static fn (array $r): ContractDTO => ContractDTO::fromArray($r), $read('customer_contracts', false, $filter('customer_contracts')));
        // Filter options stay complete (within the caller's visible scope) so the
        // dashboard controls can switch between customers/contracts after a filter.
        $optionQuery = clone $q;
        $optionQuery->customerOrganisationId = null;
        $optionQuery->contractId = null;
        $optionOrgs = array_map(static fn (array $r): CustomerOrganisationDTO => CustomerOrganisationDTO::fromArray($r), $this->queries->query($tenantId, 'customer_organisations', $optionQuery, $optionQuery->limit, false, $filter('customer_organisations'))['rows']);
        $optionContracts = array_map(static fn (array $r): ContractDTO => ContractDTO::fromArray($r), $this->queries->query($tenantId, 'customer_contracts', $optionQuery, $optionQuery->limit, false, $filter('customer_contracts'))['rows']);
        if ($q->customerOrganisationId !== null) {
            $organisations = array_values(array_filter($organisations, static fn (CustomerOrganisationDTO $o): bool => $o->id === $q->customerOrganisationId));
            $contracts = array_values(array_filter($contracts, static fn (ContractDTO $c): bool => $c->organisationId === $q->customerOrganisationId));
        }
        if ($q->contractId !== null) {
            $contracts = array_values(array_filter($contracts, static fn (ContractDTO $c): bool => $c->id === $q->contractId));
            $contractOrgIds = array_values(array_unique(array_map(static fn (ContractDTO $c): string => $c->organisationId, $contracts)));
            $organisations = array_values(array_filter($organisations, static fn (CustomerOrganisationDTO $o): bool => in_array($o->id, $contractOrgIds, true)));
        }

        $activeStatuses = ['new', 'assigned', 'in_progress', 'on_hold'];
        $resolvedStatuses = ['resolved', 'closed'];
        $incident = [
            'volume' => count($tickets),
            'open' => 0, 'resolved' => 0, 'majorIncidents' => 0,
            'responseSamples' => 0, 'responseTotalMinutes' => 0.0,
            'resolutionSamples' => 0, 'resolutionTotalMinutes' => 0.0,
            'firstResponseMet' => 0, 'firstResponseTotal' => 0,
            'resolutionMet' => 0, 'resolutionTotal' => 0,
            'openBreached' => 0, 'backlogOver30Days' => 0,
            'reopenCount' => 0, 'firstContactResolved' => 0,
            'nearBreach' => 0, 'pausedOpen' => 0, 'pausedTotalMs' => 0,
            'slaMetTotal' => 0, 'slaOutcomeTotal' => 0,
            'byPriority' => [], 'byCategory' => [], 'byGroup' => [],
            'satisfactionPercent' => null, 'csatAverage' => null, 'feedbackResponses' => 0, 'pendingFeedback' => 0, 'feedbackResponseRatePercent' => null,
        ];
        $thirtyDaysAgo = (new \DateTimeImmutable($now))->modify('-30 days')->format('Y-m-d\TH:i:s.v\Z');
        foreach ($tickets as $t) {
            $isOpen = in_array($t->status, $activeStatuses, true);
            $isResolved = in_array($t->status, $resolvedStatuses, true) || $t->resolvedAt !== null;
            if ($isOpen) { $incident['open']++; }
            if ($isResolved) { $incident['resolved']++; }
            if ($t->majorIncident) { $incident['majorIncidents']++; }
            $incident['byPriority'][$t->priority] = ($incident['byPriority'][$t->priority] ?? 0) + 1;
            $incident['byCategory'][$t->category] = ($incident['byCategory'][$t->category] ?? 0) + 1;
            $groupKey = $t->groupId ?? '_unrouted';
            $incident['byGroup'][$groupKey] = ($incident['byGroup'][$groupKey] ?? 0) + 1;
            if ($t->sla->firstResponseAt !== null) {
                $incident['responseSamples']++;
                $incident['responseTotalMinutes'] += max(0, Dates::diffMs($t->createdAt, $t->sla->firstResponseAt) / 60000);
                $incident['firstResponseTotal']++;
                if ($t->sla->firstResponseAt <= $t->sla->responseDueAt) { $incident['firstResponseMet']++; }
            }
            if ($t->resolvedAt !== null) {
                $incident['resolutionSamples']++;
                $incident['resolutionTotalMinutes'] += max(0, Dates::diffMs($t->createdAt, $t->resolvedAt) / 60000);
                $incident['resolutionTotal']++;
                if ($t->resolvedAt <= $t->sla->resolutionDueAt) { $incident['resolutionMet']++; }
            }
            if ($isOpen && Dates::isPast($t->sla->resolutionDueAt, $now)) { $incident['openBreached']++; }
            if ($isOpen && $t->createdAt < $thirtyDaysAgo) { $incident['backlogOver30Days']++; }
            $reopened = 0;
            foreach ($t->events as $event) {
                if (in_array($event->type, ['reopened', 'ticket_reopened'], true)) { $reopened++; }
            }
            $incident['reopenCount'] += $reopened;
            if ($isResolved && $reopened === 0) { $incident['firstContactResolved']++; }
            $state = $this->sla?->describe($t->sla, $t, $now);
            if ($state !== null) {
                if ($isOpen && !empty($state['nearBreach'])) { $incident['nearBreach']++; }
                if ($isOpen && !empty($state['paused'])) { $incident['pausedOpen']++; }
                $incident['pausedTotalMs'] += (int) ($state['pausedMs'] ?? 0);
            }
            if ($t->sla->firstResponseAt !== null) {
                $incident['slaOutcomeTotal']++;
                if ($t->sla->firstResponseAt <= $t->sla->responseDueAt) { $incident['slaMetTotal']++; }
            }
            if ($t->resolvedAt !== null) {
                $incident['slaOutcomeTotal']++;
                if ($t->resolvedAt <= $t->sla->resolutionDueAt) { $incident['slaMetTotal']++; }
            }
        }
        $csat = $this->summarizeFeedback($feedbacks);
        $incident['csatAverage'] = $csat['averageScore'];
        $incident['satisfactionPercent'] = $csat['satisfactionPercent'];
        $incident['feedbackResponses'] = $csat['responses'];
        $incident['pendingFeedback'] = $csat['pending'];
        $denom = $csat['responses'] + $csat['pending'];
        $incident['feedbackResponseRatePercent'] = $denom > 0 ? (int) round($csat['responses'] / $denom * 100) : null;
        $incident['mttaMinutes'] = $incident['responseSamples'] > 0 ? round($incident['responseTotalMinutes'] / $incident['responseSamples'], 1) : null;
        $incident['mttrHours'] = $incident['resolutionSamples'] > 0 ? round($incident['resolutionTotalMinutes'] / $incident['resolutionSamples'] / 60, 2) : null;
        $incident['firstResponseSlaPercent'] = $incident['firstResponseTotal'] > 0 ? (int) round($incident['firstResponseMet'] / $incident['firstResponseTotal'] * 100) : null;
        $incident['resolutionSlaPercent'] = $incident['resolutionTotal'] > 0 ? (int) round($incident['resolutionMet'] / $incident['resolutionTotal'] * 100) : null;
        $incident['reopenRatePercent'] = $incident['volume'] > 0 ? round($incident['reopenCount'] / $incident['volume'] * 100, 1) : 0.0;
        $incident['firstContactResolutionPercent'] = $incident['resolved'] > 0 ? round($incident['firstContactResolved'] / $incident['resolved'] * 100, 1) : null;
        $incident['pausedTotalHours'] = round($incident['pausedTotalMs'] / 3600000, 2);
        $incident['slaAttainmentPercent'] = $incident['slaOutcomeTotal'] > 0 ? round($incident['slaMetTotal'] / $incident['slaOutcomeTotal'] * 100, 1) : null;
        $incident['slaBreachPercent'] = $incident['slaOutcomeTotal'] > 0 ? round(100 - ($incident['slaMetTotal'] / $incident['slaOutcomeTotal'] * 100), 1) : null;
        unset($incident['responseSamples'], $incident['responseTotalMinutes'], $incident['resolutionSamples'], $incident['resolutionTotalMinutes'], $incident['firstResponseMet'], $incident['firstResponseTotal'], $incident['resolutionMet'], $incident['resolutionTotal'], $incident['pausedTotalMs'], $incident['slaMetTotal'], $incident['slaOutcomeTotal']);

        $requestStats = ['volume' => count($requests), 'open' => 0, 'fulfilled' => 0, 'rejected' => 0, 'cancelled' => 0, 'byStatus' => [], 'fulfilSamples' => 0, 'fulfilHoursTotal' => 0.0, 'slaBreached' => 0, 'slaNearBreach' => 0, 'pausedTotalMs' => 0, 'fulfilledWithinSla' => 0, 'fulfilledSlaSamples' => 0];
        foreach ($requests as $r) {
            $requestStats['byStatus'][$r->status] = ($requestStats['byStatus'][$r->status] ?? 0) + 1;
            if (in_array($r->status, ['fulfilled', 'rejected', 'cancelled'], true)) {
                $requestStats[$r->status]++;
            } else {
                $requestStats['open']++;
            }
            if ($r->fulfilledAt !== null) {
                $requestStats['fulfilSamples']++;
                $requestStats['fulfilHoursTotal'] += max(0, Dates::diffMs($r->createdAt, $r->fulfilledAt) / 3600000);
            }
            if ($r->sla !== null && $this->sla !== null) {
                $state = $this->sla->describeRequest($r->sla, $r->status, $now, $tenantId);
                if (!empty($state['breached'])) { $requestStats['slaBreached']++; }
                if (!empty($state['nearBreach'])) { $requestStats['slaNearBreach']++; }
                $requestStats['pausedTotalMs'] += (int) ($state['pausedMs'] ?? 0);
                if ($r->status === 'fulfilled') {
                    $requestStats['fulfilledSlaSamples']++;
                    if (empty($state['breached'])) { $requestStats['fulfilledWithinSla']++; }
                }
            }
        }
        $requestStats['averageFulfilmentHours'] = $requestStats['fulfilSamples'] > 0 ? round($requestStats['fulfilHoursTotal'] / $requestStats['fulfilSamples'], 2) : null;
        $requestStats['pausedTotalHours'] = round($requestStats['pausedTotalMs'] / 3600000, 2);
        $requestStats['fulfilmentSlaPercent'] = $requestStats['fulfilledSlaSamples'] > 0 ? round($requestStats['fulfilledWithinSla'] / $requestStats['fulfilledSlaSamples'] * 100, 1) : null;
        unset($requestStats['fulfilSamples'], $requestStats['fulfilHoursTotal'], $requestStats['pausedTotalMs'], $requestStats['fulfilledWithinSla'], $requestStats['fulfilledSlaSamples']);

        $changeStats = ['volume' => count($changes), 'completed' => 0, 'failed' => 0, 'cancelled' => 0, 'openActive' => 0, 'emergency' => 0, 'normal' => 0, 'standard' => 0, 'leadSamples' => 0, 'leadHoursTotal' => 0.0, 'onTimeSamples' => 0, 'onTimeMet' => 0, 'byStatus' => [], 'byType' => [], 'slaBreached' => 0, 'slaNearBreach' => 0, 'pausedTotalMs' => 0, 'doneWithinSla' => 0, 'doneSlaSamples' => 0];
        foreach ($changes as $c) {
            $changeStats['byStatus'][$c->status] = ($changeStats['byStatus'][$c->status] ?? 0) + 1;
            $changeStats['byType'][$c->type] = ($changeStats['byType'][$c->type] ?? 0) + 1;
            if ($c->status === 'completed' || $c->outcome === 'completed') { $changeStats['completed']++; }
            elseif ($c->status === 'failed' || $c->outcome === 'failed') { $changeStats['failed']++; }
            elseif ($c->status === 'cancelled') { $changeStats['cancelled']++; }
            else { $changeStats['openActive']++; }
            if (in_array($c->type, ['emergency', 'normal', 'standard'], true)) { $changeStats[$c->type]++; }
            if ($c->startedAt !== null) {
                $changeStats['leadSamples']++;
                $changeStats['leadHoursTotal'] += max(0, Dates::diffMs($c->createdAt, $c->startedAt) / 3600000);
            }
            if ($c->actualEndAt !== null && $c->plannedEnd !== '') {
                $changeStats['onTimeSamples']++;
                if ($c->actualEndAt <= $c->plannedEnd) { $changeStats['onTimeMet']++; }
            }
            if ($c->sla !== null && $this->sla !== null) {
                $state = $this->sla->describeChange($c->sla, $c->status, $now, $tenantId);
                if (!empty($state['breached'])) { $changeStats['slaBreached']++; }
                if (!empty($state['nearBreach'])) { $changeStats['slaNearBreach']++; }
                $changeStats['pausedTotalMs'] += (int) ($state['pausedMs'] ?? 0);
                if (in_array($c->status, ['completed', 'failed'], true)) {
                    $changeStats['doneSlaSamples']++;
                    if (empty($state['breached'])) { $changeStats['doneWithinSla']++; }
                }
            }
        }
        $changeStats['averageLeadHours'] = $changeStats['leadSamples'] > 0 ? round($changeStats['leadHoursTotal'] / $changeStats['leadSamples'], 2) : null;
        $changeStats['onTimePercent'] = $changeStats['onTimeSamples'] > 0 ? (int) round($changeStats['onTimeMet'] / $changeStats['onTimeSamples'] * 100) : null;
        $changeStats['emergencyPercent'] = $changeStats['volume'] > 0 ? round($changeStats['emergency'] / $changeStats['volume'] * 100, 1) : 0.0;
        $decided = $changeStats['completed'] + $changeStats['failed'];
        $changeStats['successRatePercent'] = $decided > 0 ? round($changeStats['completed'] / $decided * 100, 1) : null;
        $changeStats['failureRatePercent'] = $decided > 0 ? round($changeStats['failed'] / $decided * 100, 1) : null;
        $changeStats['rollbackRatePercent'] = $changeStats['volume'] > 0 ? round($changeStats['failed'] / $changeStats['volume'] * 100, 1) : 0.0;
        $changeStats['pausedTotalHours'] = round($changeStats['pausedTotalMs'] / 3600000, 2);
        $changeStats['implementationSlaPercent'] = $changeStats['doneSlaSamples'] > 0 ? round($changeStats['doneWithinSla'] / $changeStats['doneSlaSamples'] * 100, 1) : null;
        unset($changeStats['leadSamples'], $changeStats['leadHoursTotal'], $changeStats['onTimeSamples'], $changeStats['onTimeMet'], $changeStats['pausedTotalMs'], $changeStats['doneWithinSla'], $changeStats['doneSlaSamples']);

        $releaseStats = [
            'volume' => count($releases), 'planned' => 0, 'ready' => 0, 'deploying' => 0, 'deployed' => 0,
            'rolledBack' => 0, 'failed' => 0, 'cancelled' => 0, 'linkedChanges' => 0, 'linkedIncidents' => 0,
            'rollbackRatePercent' => 0.0, 'leadSamples' => 0, 'leadHoursTotal' => 0.0,
            'onTimeSamples' => 0, 'onTimeMet' => 0, 'byStatus' => [],
        ];
        foreach ($releases as $release) {
            $releaseStats['byStatus'][$release->status] = ($releaseStats['byStatus'][$release->status] ?? 0) + 1;
            match ($release->status) {
                'planned' => $releaseStats['planned']++,
                'ready' => $releaseStats['ready']++,
                'deploying' => $releaseStats['deploying']++,
                'deployed' => $releaseStats['deployed']++,
                'rolled_back' => $releaseStats['rolledBack']++,
                'cancelled' => $releaseStats['cancelled']++,
                default => null,
            };
            if ($release->status === 'rolled_back' && $release->outcome === 'failed') {
                $releaseStats['failed']++;
            }
            $releaseStats['linkedChanges'] += count($release->changeIds);
            $releaseStats['linkedIncidents'] += count($release->incidentIds);
            if ($release->actualStart !== null) {
                $releaseStats['leadSamples']++;
                $releaseStats['leadHoursTotal'] += max(0, Dates::diffMs($release->createdAt, $release->actualStart) / 3600000);
            }
            if ($release->actualEnd !== null && $release->plannedEnd !== '') {
                $releaseStats['onTimeSamples']++;
                if ($release->actualEnd <= $release->plannedEnd) {
                    $releaseStats['onTimeMet']++;
                }
            }
        }
        $releaseStats['averageLeadHours'] = $releaseStats['leadSamples'] > 0 ? round($releaseStats['leadHoursTotal'] / $releaseStats['leadSamples'], 2) : null;
        $releaseStats['onTimePercent'] = $releaseStats['onTimeSamples'] > 0 ? (int) round($releaseStats['onTimeMet'] / $releaseStats['onTimeSamples'] * 100) : null;
        $releaseDecided = $releaseStats['deployed'] + $releaseStats['rolledBack'];
        $releaseStats['successRatePercent'] = $releaseDecided > 0 ? round($releaseStats['deployed'] / $releaseDecided * 100, 1) : null;
        $releaseStats['failureRatePercent'] = $releaseDecided > 0 ? round($releaseStats['rolledBack'] / $releaseDecided * 100, 1) : null;
        $releaseStats['rollbackRatePercent'] = $releaseStats['volume'] > 0 ? round($releaseStats['rolledBack'] / $releaseStats['volume'] * 100, 1) : 0.0;
        unset($releaseStats['leadSamples'], $releaseStats['leadHoursTotal'], $releaseStats['onTimeSamples'], $releaseStats['onTimeMet']);

        $problemStats = ['volume' => count($problems), 'open' => 0, 'closed' => 0, 'knownErrors' => 0, 'backlogOver30Days' => 0, 'resolutionSamples' => 0, 'resolutionDaysTotal' => 0.0, 'linkedIncidents' => 0, 'byStatus' => []];
        $linkedIncidentIds = [];
        foreach ($problems as $p) {
            $problemStats['byStatus'][$p->status] = ($problemStats['byStatus'][$p->status] ?? 0) + 1;
            if (in_array($p->status, ['closed', 'cancelled'], true)) { $problemStats['closed']++; }
            else {
                $problemStats['open']++;
                if ($p->createdAt < $thirtyDaysAgo) { $problemStats['backlogOver30Days']++; }
            }
            if ($p->knownErrorAt !== null) { $problemStats['knownErrors']++; }
            if ($p->resolvedAt !== null) {
                $problemStats['resolutionSamples']++;
                $problemStats['resolutionDaysTotal'] += max(0, Dates::diffMs($p->createdAt, $p->resolvedAt) / 86400000);
            }
            foreach ($p->incidentIds as $incidentId) { $linkedIncidentIds[$incidentId] = true; }
        }
        $problemStats['linkedIncidents'] = count($linkedIncidentIds);
        $problemStats['averageResolutionDays'] = $problemStats['resolutionSamples'] > 0 ? round($problemStats['resolutionDaysTotal'] / $problemStats['resolutionSamples'], 2) : null;
        unset($problemStats['resolutionSamples'], $problemStats['resolutionDaysTotal']);

        $staleCutoff = (new \DateTimeImmutable($now))->modify('-180 days')->format('Y-m-d\TH:i:s.v\Z');
        $knowledgeStats = [
            'total' => count($knowledge),
            'published' => 0,
            'draft' => 0,
            'inReview' => 0,
            'archived' => 0,
            'staleReviews' => 0,
            'reviewDue' => 0,
            'feedbackCount' => 0,
            'helpfulCount' => 0,
            'helpfulPercent' => null,
        ];
        foreach ($knowledge as $k) {
            match ($k->status) {
                'published' => $knowledgeStats['published']++,
                'draft' => $knowledgeStats['draft']++,
                'in_review' => $knowledgeStats['inReview']++,
                'archived' => $knowledgeStats['archived']++,
                default => null,
            };
            if ($k->status === 'published') {
                if ($k->reviewDueAt !== null) {
                    $review = KnowledgeService::reviewStateFor($k, $now);
                    if ($review['overdue']) {
                        $knowledgeStats['staleReviews']++;
                        $knowledgeStats['reviewDue']++;
                    } elseif ($review['dueSoon']) {
                        $knowledgeStats['reviewDue']++;
                    }
                } elseif ($k->updatedAt < $staleCutoff) {
                    $knowledgeStats['staleReviews']++;
                    $knowledgeStats['reviewDue']++;
                }
            }
        }
        if ($this->knowledgeService !== null) {
            $feedbackStats = $this->knowledgeService->feedbackStatsForTenant($tenantId);
            $knowledgeStats['feedbackCount'] = (int) ($feedbackStats['total'] ?? 0);
            $knowledgeStats['helpfulCount'] = (int) ($feedbackStats['helpful'] ?? 0);
            $knowledgeStats['helpfulPercent'] = $feedbackStats['helpfulPercent'] ?? null;
        }

        $improvementStats = ['pirs' => count($pirs), 'publishedPirs' => 0, 'actions' => count($improvementActions), 'openActions' => 0, 'inProgressActions' => 0, 'doneActions' => 0, 'cancelledActions' => 0, 'overdueActions' => 0, 'actionsBySource' => []];
        foreach ($pirs as $p) { if (in_array($p->status, ['published', 'closed'], true)) { $improvementStats['publishedPirs']++; } }
        foreach ($improvementActions as $a) {
            $improvementStats['actionsBySource'][$a->sourceType] = ($improvementStats['actionsBySource'][$a->sourceType] ?? 0) + 1;
            match ($a->status) {
                'open' => $improvementStats['openActions']++,
                'in_progress' => $improvementStats['inProgressActions']++,
                'done' => $improvementStats['doneActions']++,
                'cancelled' => $improvementStats['cancelledActions']++,
                default => null,
            };
            if (!in_array($a->status, ['done', 'cancelled'], true) && $a->dueDate !== null && $a->dueDate < $todayLocal) { $improvementStats['overdueActions']++; }
        }

        $customerStats = ['organisations' => count($organisations), 'activeOrganisations' => 0, 'contracts' => count($contracts), 'activeContracts' => 0, 'expiringWithin90Days' => 0, 'affectedIncidents' => 0];
        foreach ($organisations as $o) { if ($o->status === 'active') { $customerStats['activeOrganisations']++; } }
        $in90 = (new \DateTimeImmutable($now))->modify('+90 days')->format('Y-m-d');
        foreach ($contracts as $c) {
            $isActive = $c->status === 'active' && ($c->endDate === null || $c->endDate === '' || $c->endDate >= $todayLocal);
            if ($isActive) {
                $customerStats['activeContracts']++;
                if ($c->endDate !== null && $c->endDate !== '' && $c->endDate <= $in90) { $customerStats['expiringWithin90Days']++; }
            }
        }
        foreach ($tickets as $t) { if ($t->customerOrganisationId !== null) { $customerStats['affectedIncidents']++; } }

        // Customer/contract dashboard rows derived from the same filtered tenant datasets.
        $feedbackByTicket = [];
        foreach ($feedbacks as $fb) {
            $feedbackByTicket[$fb->ticketId] ??= $fb;
        }
        $contractsByOrg = [];
        foreach ($contracts as $contract) {
            $contractsByOrg[$contract->organisationId][] = $contract;
        }
        $orgBreakdown = [];
        foreach ($organisations as $org) {
            $orgTickets = array_values(array_filter($tickets, static fn (TicketDTO $t): bool => $t->customerOrganisationId === $org->id));
            $openOrClosed = 0;
            $major = 0;
            $orgFeedback = [];
            foreach ($orgTickets as $t) {
                if (in_array($t->status, $activeStatuses, true)) {
                    $openOrClosed++;
                }
                if ($t->majorIncident) {
                    $major++;
                }
                if (isset($feedbackByTicket[$t->id])) {
                    $orgFeedback[] = $feedbackByTicket[$t->id];
                }
            }
            $orgRequests = array_filter($requests, static fn (ServiceRequestDTO $r): bool => $r->customerOrganisationId === $org->id);
            $orgRequestsOpen = count(array_filter($orgRequests, static fn (ServiceRequestDTO $r): bool => !in_array($r->status, ['fulfilled', 'rejected', 'cancelled'], true)));
            $orgContracts = $contractsByOrg[$org->id] ?? [];
            $orgActiveContracts = count(array_filter($orgContracts, static fn (ContractDTO $c): bool => $c->status === 'active' && ($c->endDate === null || $c->endDate === '' || $c->endDate >= $todayLocal)));
            $orgExpiring = count(array_filter($orgContracts, static function (ContractDTO $c) use ($todayLocal, $in90): bool {
                return $c->status === 'active' && $c->endDate !== null && $c->endDate !== '' && $c->endDate >= $todayLocal && $c->endDate <= $in90;
            }));
            $orgCsat = $this->summarizeFeedback($orgFeedback);
            $orgBreakdown[] = [
                'id' => $org->id,
                'name' => $org->name,
                'code' => $org->code,
                'status' => $org->status,
                'accountManagerId' => $org->accountManagerId,
                'contracts' => count($orgContracts),
                'activeContracts' => $orgActiveContracts,
                'expiringWithin90Days' => $orgExpiring,
                'incidents' => count($orgTickets),
                'openIncidents' => $openOrClosed,
                'majorIncidents' => $major,
                'serviceRequests' => count($orgRequests),
                'openServiceRequests' => $orgRequestsOpen,
                'satisfactionPercent' => $orgCsat['satisfactionPercent'],
                'csatAverage' => $orgCsat['averageScore'],
                'feedbackResponses' => $orgCsat['responses'],
            ];
        }
        usort($orgBreakdown, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $contractBreakdown = [];
        foreach ($contracts as $contract) {
            $contractTickets = array_values(array_filter($tickets, static fn (TicketDTO $t): bool => $t->contractId === $contract->id));
            $contractRequests = array_filter($requests, static fn (ServiceRequestDTO $r): bool => $r->contractId === $contract->id);
            $contractFeedback = [];
            foreach ($contractTickets as $t) {
                if (isset($feedbackByTicket[$t->id])) {
                    $contractFeedback[] = $feedbackByTicket[$t->id];
                }
            }
            $contractCsat = $this->summarizeFeedback($contractFeedback);
            $organisation = null;
            foreach ($organisations as $candidate) {
                if ($candidate->id === $contract->organisationId) {
                    $organisation = $candidate;
                    break;
                }
            }
            $contractBreakdown[] = [
                'id' => $contract->id,
                'reference' => $contract->reference,
                'name' => $contract->name,
                'organisationId' => $contract->organisationId,
                'organisationName' => $organisation?->name,
                'status' => $contract->status,
                'startDate' => $contract->startDate,
                'endDate' => $contract->endDate,
                'active' => $contract->status === 'active' && ($contract->endDate === null || $contract->endDate === '' || $contract->endDate >= $todayLocal),
                'coveredAssetCount' => count($contract->coveredAssetIds),
                'incidents' => count($contractTickets),
                'openIncidents' => count(array_filter($contractTickets, static fn (TicketDTO $t): bool => in_array($t->status, $activeStatuses, true))),
                'majorIncidents' => count(array_filter($contractTickets, static fn (TicketDTO $t): bool => $t->majorIncident)),
                'serviceRequests' => count($contractRequests),
                'openServiceRequests' => count(array_filter($contractRequests, static fn (ServiceRequestDTO $r): bool => !in_array($r->status, ['fulfilled', 'rejected', 'cancelled'], true))),
                'satisfactionPercent' => $contractCsat['satisfactionPercent'],
                'csatAverage' => $contractCsat['averageScore'],
                'feedbackResponses' => $contractCsat['responses'],
            ];
        }
        usort($contractBreakdown, static fn (array $a, array $b): int => strnatcasecmp((string) ($a['organisationName'] ?? ''), (string) ($b['organisationName'] ?? '')) ?: strcmp((string) $a['id'], (string) $b['id']));
        usort($optionOrgs, static fn (CustomerOrganisationDTO $a, CustomerOrganisationDTO $b): int => strnatcasecmp($a->name, $b->name));
        usort($optionContracts, static fn (ContractDTO $a, ContractDTO $b): int => strnatcasecmp(($a->reference ?: '') . ' ' . $a->name, ($b->reference ?: '') . ' ' . $b->name));
        $filterOptions = [
            'customerOrganisations' => array_map(static fn (CustomerOrganisationDTO $o): array => ['id' => $o->id, 'name' => $o->name, 'code' => $o->code], $optionOrgs),
            'contracts' => array_map(static fn (ContractDTO $c): array => ['id' => $c->id, 'name' => $c->name, 'reference' => $c->reference, 'organisationId' => $c->organisationId], $optionContracts),
        ];

        $truncated = false;
        foreach ($datasets as $d) { if ($d['truncated']) { $truncated = true; break; } }
        return [
            'generatedAt' => $now,
            'report' => 'kpis',
            'access' => $this->reportAccess($ctx),
            'filters' => $q->toApi(),
            'scope' => [
                'tenantId' => $tenantId,
                'driver' => $this->queries->driver(),
                'bounded' => true,
                'rowLimit' => $q->limit,
                'truncated' => $truncated,
                'datasets' => $datasets,
                'jsonModeLimits' => $limits,
            ],
            'definitions' => $meta['definitions'],
            'metricFormats' => $meta['metricFormats'],
            'filterOptions' => $filterOptions,
            'customerDetails' => ['organisations' => $orgBreakdown, 'contracts' => $contractBreakdown],
            'kpis' => [
                'incidents' => $incident,
                'service_requests' => $requestStats,
                'changes' => $changeStats,
                'releases' => $releaseStats,
                'problems' => $problemStats,
                'knowledge' => $knowledgeStats,
                'improvement' => $improvementStats,
                'customers' => $customerStats,
            ],
        ];
    }

    /** @return array{filename:string,content:string,contentType:string} */
    public function kpiCsv(AuthContextDTO $ctx, array $params = []): array
    {
        $report = $this->kpiReport($ctx, $params);
        $safe = static function (mixed $value): string {
            $text = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                return "'" . $text;
            }
            return $text;
        };
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['report', 'section', 'metric', 'value', 'unit', 'from', 'to', 'timezone'], ',', '"', '');
        $f = $report['filters'];
        $rows = [];
        foreach (['serviceId', 'groupId', 'customerOrganisationId', 'contractId', 'priority', 'category'] as $filterKey) {
            if (($f[$filterKey] ?? null) !== null && $f[$filterKey] !== '') {
                $rows[] = ['filters', 'filters', $filterKey, $safe((string) $f[$filterKey]), '', $safe($f['from']), $safe($f['to']), $safe($f['timezone'])];
            }
        }
        $formats = is_array($report['metricFormats'] ?? null) ? $report['metricFormats'] : [];
        $unitLabel = static function (string $metric) use ($formats): string {
            $unit = (string) ($formats[$metric]['unit'] ?? '');
            return match ($unit) {
                'percent' => '%',
                'minutes', 'hours', 'days' => $unit,
                default => '',
            };
        };
        foreach (($report['kpis'] ?? []) as $section => $metrics) {
            foreach ($metrics as $metric => $value) {
                if (is_array($value)) { $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
                $rows[] = ['kpis', $section, $metric, $safe($value), $unitLabel((string) $metric), $safe($f['from']), $safe($f['to']), $safe($f['timezone'])];
            }
        }
        foreach (($report['customerDetails']['organisations'] ?? []) as $org) {
            foreach ($org as $metric => $value) {
                if (is_array($value)) { $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
                $rows[] = ['customer_organisation', (string) ($org['id'] ?? ''), (string) $metric, $safe($value), '', $safe($f['from']), $safe($f['to']), $safe($f['timezone'])];
            }
        }
        foreach (($report['customerDetails']['contracts'] ?? []) as $contract) {
            foreach ($contract as $metric => $value) {
                if (is_array($value)) { $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
                $rows[] = ['customer_contract', (string) ($contract['id'] ?? ''), (string) $metric, $safe($value), '', $safe($f['from']), $safe($f['to']), $safe($f['timezone'])];
            }
        }
        foreach ($rows as $row) { fputcsv($fh, $row, ',', '"', ''); }
        rewind($fh);
        $content = (string) stream_get_contents($fh);
        fclose($fh);
        $filename = sprintf('tiny-tickets-kpis-%s-to-%s.csv', preg_replace('/[^0-9-]/', '', (string) $f['from']), preg_replace('/[^0-9-]/', '', (string) $f['to']));
        return ['filename' => $filename, 'content' => $content, 'contentType' => 'text/csv; charset=utf-8'];
    }

}
