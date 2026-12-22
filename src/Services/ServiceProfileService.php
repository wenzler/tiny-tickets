<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\CustomerOrganisationRepositoryInterface;
use TinyTickets\Contracts\CustomerSiteRepositoryInterface;
use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\ImprovementActionRepositoryInterface;
use TinyTickets\Contracts\KnowledgeRepositoryInterface;
use TinyTickets\Contracts\PirRepositoryInterface;
use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Support\Dates;

/**
 * Service-centric read model used by the service profile workspace and the
 * service-owner report. It computes live from current CMDB/incident/change/
 * problem/request/knowledge/feedback/vulnerability data so there is one
 * shared aggregation instead of drifting report and profile calculations.
 */
final class ServiceProfileService
{
    private const OPEN_TICKET_STATUSES = ['new', 'assigned', 'in_progress', 'on_hold'];
    private const ACTIVE_CHANGE_STATUSES = ['draft', 'submitted', 'approved', 'in_progress'];

    public function __construct(
        private readonly AssetRepositoryInterface $assets,
        private readonly TicketRepositoryInterface $tickets,
        private readonly ChangeRepositoryInterface $changes,
        private readonly ProblemRepositoryInterface $problems,
        private readonly ServiceRequestRepositoryInterface $serviceRequests,
        private readonly KnowledgeRepositoryInterface $knowledge,
        private readonly FeedbackRepositoryInterface $feedback,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly CustomerOrganisationRepositoryInterface $customerOrganisations,
        private readonly CustomerSiteRepositoryInterface $customerSites,
        private readonly ContractRepositoryInterface $contracts,
        private readonly ImprovementActionRepositoryInterface $improvementActions,
        private readonly PirRepositoryInterface $pirs,
        private readonly SlaLevelService $slaLevels,
        private readonly AssetService $assetService,
        private readonly ?VulnerabilityService $vulnerabilities = null,
        private readonly ?DataListService $dataLists = null,
        private readonly ?SlaService $sla = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /**
     * Load the tenant dataset once for one or many service summaries.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $tenantId): array
    {
        $now = Dates::now();
        $tickets = $this->tickets->search(new TicketFilterDTO(tenantId: $tenantId, scope: 'all', archiveScope: 'include'), 0, 1_000_000)->items;
        $assets = $this->assets->forTenant($tenantId);
        $assetsById = [];
        foreach ($assets as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        $findings = $this->vulnerabilities !== null ? $this->vulnerabilities->findingsForTenant($tenantId) : [];
        return [
            'tenantId' => $tenantId,
            'generatedAt' => $now,
            'assets' => $assets,
            'assetsById' => $assetsById,
            'tickets' => $tickets,
            'feedback' => $this->feedback->forTenant($tenantId),
            'changes' => $this->changes->forTenant($tenantId),
            'problems' => $this->problems->forTenant($tenantId),
            'serviceRequests' => $this->serviceRequests->forTenant($tenantId),
            'knowledge' => $this->knowledge->forTenant($tenantId),
            'findings' => $findings,
            'allFindings' => $findings,
        ];
    }

    /**
     * Load the tenant dataset then narrow it to objects the actor may read.
     * Report/service-owner callers can opt into all CMDB assets when reports.view
     * grants tenant-wide service reporting.
     *
     * @return array<string, mixed>
     */
    public function visibleSnapshot(AuthContextDTO $ctx, bool $allAssets = false): array
    {
        $snapshot = $this->snapshot($ctx->tenant->id);
        if ($this->authorization === null) {
            return $snapshot;
        }
        $auth = $this->authorization;
        $allAssetMap = $snapshot['assetsById'];
        $assets = $allAssets
            ? $snapshot['assets']
            : array_values(array_filter($snapshot['assets'], static fn (AssetDTO $asset): bool => $auth->isVisible($ctx, 'asset', AssetPolicies::assetObject($asset), 'read')));
        $assetsById = [];
        foreach ($assets as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        $tickets = array_values(array_filter($snapshot['tickets'], static fn (TicketDTO $ticket): bool => $auth->isVisible($ctx, 'incident', IncidentPolicies::ticketObject($ticket), 'read')));
        $changes = array_values(array_filter($snapshot['changes'], static function ($change) use ($auth, $ctx, $allAssetMap): bool {
            $object = ChangePolicies::changeObject($change, $allAssetMap);
            return $auth->isVisible($ctx, 'change', $object, 'read_full')
                || $auth->isVisible($ctx, 'change', $object, 'read_basic');
        }));
        $problems = array_values(array_filter($snapshot['problems'], static fn ($problem): bool => $auth->isVisible($ctx, 'problem', ProblemPolicies::problemObject($problem), 'read')));
        $requests = array_values(array_filter($snapshot['serviceRequests'], static fn ($request): bool => $auth->isVisible($ctx, 'service_request', IncidentPolicies::serviceRequestObject($request), 'read')));
        $knowledge = array_values(array_filter($snapshot['knowledge'], static fn ($article): bool => $auth->isVisible($ctx, 'knowledge_article', KnowledgePolicies::articleObject($article), 'read')));
        $feedback = array_values(array_filter($snapshot['feedback'], static fn ($row): bool => $auth->isVisible($ctx, 'feedback', ImprovementPolicies::feedbackObject($row), 'read')));
        $findings = array_values(array_filter($snapshot['findings'], static fn (array $finding): bool => isset($assetsById[$finding['asset']['id']])));
        return array_merge($snapshot, [
            'assets' => array_values($assets),
            'assetsById' => $assetsById,
            'tickets' => $tickets,
            'feedback' => $feedback,
            'changes' => $changes,
            'problems' => $problems,
            'serviceRequests' => $requests,
            'knowledge' => $knowledge,
            'findings' => $findings,
        ]);
    }

    /** @param array<string, mixed> $snapshot @return array<string, mixed> */
    public function analyzeService(AssetDTO $asset, array $snapshot): array
    {
        $tenantId = $asset->tenantId;
        $now = (string) $snapshot['generatedAt'];
        $allTickets = $snapshot['tickets'];
        $allFeedback = $snapshot['feedback'];
        $allChanges = $snapshot['changes'];
        $allProblems = $snapshot['problems'];
        $allRequests = $snapshot['serviceRequests'];
        $allKnowledge = $snapshot['knowledge'];
        $allFindings = $snapshot['findings'];
        $assetById = $snapshot['assetsById'];
        $currentYear = (int) gmdate('Y', strtotime($now));
        $lastYear = $currentYear - 1;

        $sla = $this->slaLevels->findFor($tenantId, $asset->criticality, $asset->environment);
        $linked = array_values(array_filter($allTickets, static fn (TicketDTO $t): bool => in_array($asset->id, $t->assetIds, true)));

        $years = [];
        foreach ([$lastYear, $currentYear] as $year) {
            $rows = array_values(array_filter($linked, static fn (TicketDTO $t): bool => (int) substr($t->createdAt, 0, 4) === $year));
            $years[(string) $year] = $this->slaYearStats($rows, $now);
        }

        $publishedKb = array_values(array_filter($allKnowledge, static fn ($k): bool => $k->status === 'published' && in_array($asset->id, $k->assetIds, true)));
        $draftKb = array_values(array_filter($allKnowledge, static fn ($k): bool => in_array($k->status, ['draft', 'in_review'], true) && in_array($asset->id, $k->assetIds, true)));
        $serviceChanges = array_values(array_filter($allChanges, static fn ($c): bool => in_array($asset->id, $c->assetIds, true)));
        $activeChanges = array_values(array_filter($serviceChanges, static fn ($c): bool => in_array($c->status, self::ACTIVE_CHANGE_STATUSES, true)));
        $problemsAffecting = array_values(array_filter($allProblems, static fn ($p): bool => in_array($asset->id, $p->assetIds, true)));
        $openProblems = array_values(array_filter($problemsAffecting, static fn ($p): bool => !in_array($p->status, ['closed', 'cancelled'], true)));
        $requestsAffecting = array_values(array_filter($allRequests, static fn ($r): bool => in_array($asset->id, $r->assetIds, true)));
        $openRequests = array_values(array_filter($requestsAffecting, static fn ($r): bool => !in_array($r->status, ['fulfilled', 'rejected', 'cancelled'], true)));
        $openIncidents = array_values(array_filter($linked, static fn (TicketDTO $t): bool => in_array($t->status, self::OPEN_TICKET_STATUSES, true)));

        $closure = $this->dependencyClosure($assetById, [$asset->id]);
        $findings = array_values(array_filter($allFindings, static fn (array $f): bool => isset($closure[$f['asset']['id']])));
        $linkedTicketIds = [];
        foreach ($linked as $ticket) {
            $linkedTicketIds[$ticket->id] = true;
        }
        $serviceFeedback = array_values(array_filter($allFeedback, static fn (FeedbackDTO $f): bool => isset($linkedTicketIds[$f->ticketId])));

        $trend = [
            'lastYear' => $lastYear,
            'currentYear' => $currentYear,
            'totalDelta' => $years[(string) $currentYear]['total'] - $years[(string) $lastYear]['total'],
            'resolutionComplianceDelta' => ($years[(string) $currentYear]['resolutionCompliance'] ?? 0) - ($years[(string) $lastYear]['resolutionCompliance'] ?? 0),
        ];

        return [
            'asset' => $asset,
            'slaLevel' => $sla?->toArray(),
            'years' => $years,
            'trend' => $trend,
            'publishedKb' => $publishedKb,
            'draftKb' => $draftKb,
            'serviceChanges' => $serviceChanges,
            'activeChanges' => $activeChanges,
            'problemsAffecting' => $problemsAffecting,
            'openProblems' => $openProblems,
            'requestsAffecting' => $requestsAffecting,
            'openRequests' => $openRequests,
            'linkedTickets' => $linked,
            'openIncidents' => $openIncidents,
            'serviceFeedback' => $serviceFeedback,
            'closureIds' => array_keys(array_filter($closure, static fn (bool $v, string $id): bool => $id !== $asset->id, ARRAY_FILTER_USE_BOTH)),
            'findings' => $findings,
            'satisfaction' => $this->summarizeFeedback($serviceFeedback),
            'vulnerabilities' => [
                'summary' => $this->vulnerabilities !== null
                    ? $this->vulnerabilities->summarize($findings)
                    : ['total' => 0, 'bySeverity' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0], 'affectedCiCount' => 0],
                'findings' => $findings,
            ],
        ];
    }

    /** @param array<string, mixed> $analysis @return array<string, mixed> */
    public function publicSummary(array $analysis): array
    {
        $asset = $analysis['asset'];
        $publishedKb = $analysis['publishedKb'];
        $draftKb = $analysis['draftKb'];
        return [
            'id' => $asset->id,
            'satisfaction' => $analysis['satisfaction'],
            'ciNumber' => $asset->ciNumber,
            'name' => $asset->name,
            'criticality' => $asset->criticality,
            'environment' => $asset->environment,
            'slaLevel' => $analysis['slaLevel'],
            'years' => $analysis['years'],
            'trend' => $analysis['trend'],
            'kcs' => [
                'publishedCount' => count($publishedKb),
                'published' => array_map(static fn ($k): array => ['id' => $k->id, 'reference' => $k->reference, 'title' => $k->title], $publishedKb),
                'missingCoverage' => count($publishedKb) === 0,
                'draftCount' => count($draftKb),
            ],
            'counts' => [
                'incidents' => $analysis['linkedTickets'],
                'openIncidents' => count($analysis['openIncidents']),
                'activeChanges' => count($analysis['activeChanges']),
                'openProblems' => count($analysis['openProblems']),
                'openServiceRequests' => count($analysis['openRequests']),
            ],
            'vulnerabilities' => $analysis['vulnerabilities'],
        ];
    }

    /** @return array{items: array<int, array<string, mixed>>} */
    public function listServices(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $snapshot = $this->visibleSnapshot($ctx);
        $users = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $users[$user->id] = $user;
        }
        $groups = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groups[$group->id] = $group;
        }
        $items = [];
        foreach ($this->assetService->list($ctx) as $asset) {
            if ($asset->type !== 'service') {
                continue;
            }
            $analysis = $this->analyzeService($asset, $snapshot);
            $current = $analysis['years'][(string) $analysis['trend']['currentYear']] ?? [];
            $items[] = [
                'id' => $asset->id,
                'ciNumber' => $asset->ciNumber,
                'name' => $asset->name,
                'description' => $asset->description,
                'criticality' => $asset->criticality,
                'environment' => $asset->environment,
                'lifecycleStatus' => $asset->lifecycleStatus,
                'ownerId' => $asset->ownerId,
                'ownerName' => $asset->ownerId !== null ? ($users[$asset->ownerId]->name ?? null) : null,
                'supportGroupId' => $asset->supportGroupId,
                'supportGroupName' => $asset->supportGroupId !== null ? ($groups[$asset->supportGroupId]->name ?? null) : null,
                'openIncidents' => count($analysis['openIncidents']),
                'activeChanges' => count($analysis['activeChanges']),
                'openProblems' => count($analysis['openProblems']),
                'openServiceRequests' => count($analysis['openRequests']),
                'resolutionCompliance' => $current['resolutionCompliance'] ?? null,
                'satisfactionPercent' => $analysis['satisfaction']['satisfactionPercent'],
                'satisfactionResponses' => $analysis['satisfaction']['responses'],
                'vulnerabilityCount' => $analysis['vulnerabilities']['summary']['total'] ?? 0,
                'kcsMissingCoverage' => count($analysis['publishedKb']) === 0,
                'access' => $this->authorization !== null
                    ? $this->authorization->accessMap($ctx, 'asset', AssetPolicies::assetObject($asset), AssetPolicies::ACCESS_OPERATIONS)
                    : ['read' => true],
            ];
        }
        usort($items, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));
        return ['items' => $items];
    }

    /** @return array<string, mixed> */
    public function operationsDashboard(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $snapshot = $this->visibleSnapshot($ctx);
        $now = (string) $snapshot['generatedAt'];
        $currentYear = (int) gmdate('Y', strtotime($now));
        $users = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $users[$user->id] = $user;
        }
        $groups = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groups[$group->id] = $group;
        }
        $visibleServices = array_values(array_filter($this->assetService->list($ctx), static fn (AssetDTO $a): bool => $a->type === 'service'));
        $serviceIds = [];
        foreach ($visibleServices as $service) {
            $serviceIds[$service->id] = true;
        }
        $analyses = [];
        $serviceRows = [];
        $allRisks = [];
        $riskCounts = ['high' => 0, 'medium' => 0, 'low' => 0];
        $unionFindings = [];
        $servicesWithRisks = 0;
        $servicesKcsGap = 0;
        $servicesBelowSlo = 0;
        foreach ($visibleServices as $service) {
            $analysis = $this->analyzeService($service, $snapshot);
            $analyses[$service->id] = $analysis;
            $summary = $this->publicSummary($analysis);
            $serviceRisks = $this->risksForAnalysis($analysis, $snapshot);
            if ($serviceRisks !== []) {
                $servicesWithRisks++;
                foreach ($serviceRisks as $risk) {
                    $riskCounts[$risk['severity']] = ($riskCounts[$risk['severity']] ?? 0) + 1;
                    $allRisks[] = $risk + ['serviceId' => $service->id, 'serviceCiNumber' => $service->ciNumber, 'serviceName' => $service->name];
                }
            }
            if ($summary['kcs']['missingCoverage']) {
                $servicesKcsGap++;
            }
            $current = $analysis['years'][(string) $currentYear] ?? [];
            if (($current['resolutionCompliance'] ?? null) !== null && $current['resolutionCompliance'] < 90) {
                $servicesBelowSlo++;
            }
            foreach ($analysis['findings'] as $finding) {
                $unionFindings[$finding['cveId'] . '|' . $finding['asset']['id']] = $finding;
            }
            $majorOpen = count(array_filter($analysis['openIncidents'], static fn (TicketDTO $t): bool => $t->majorIncident));
            $breachedOpen = count(array_filter($analysis['openIncidents'], static fn (TicketDTO $t): bool => $t->resolvedAt === null && Dates::isPast($t->sla->resolutionDueAt, $now)));
            $serviceRows[] = [
                'id' => $service->id,
                'ciNumber' => $service->ciNumber,
                'name' => $service->name,
                'criticality' => $service->criticality,
                'environment' => $service->environment,
                'lifecycleStatus' => $service->lifecycleStatus,
                'ownerName' => $service->ownerId !== null ? ($users[$service->ownerId]->name ?? null) : null,
                'supportGroupName' => $service->supportGroupId !== null ? ($groups[$service->supportGroupId]->name ?? null) : null,
                'openIncidents' => count($analysis['openIncidents']),
                'majorOpenIncidents' => $majorOpen,
                'breachedOpenIncidents' => $breachedOpen,
                'activeChanges' => count($analysis['activeChanges']),
                'openProblems' => count($analysis['openProblems']),
                'openServiceRequests' => count($analysis['openRequests']),
                'resolutionCompliance' => $current['resolutionCompliance'] ?? null,
                'responseCompliance' => $current['responseCompliance'] ?? null,
                'satisfactionPercent' => $summary['satisfaction']['satisfactionPercent'],
                'satisfactionResponses' => $summary['satisfaction']['responses'],
                'vulnerabilityCount' => $summary['vulnerabilities']['summary']['total'] ?? 0,
                'kcsMissingCoverage' => $summary['kcs']['missingCoverage'],
                'riskCounts' => [
                    'high' => count(array_filter($serviceRisks, static fn (array $r): bool => $r['severity'] === 'high')),
                    'medium' => count(array_filter($serviceRisks, static fn ($r): bool => $r['severity'] === 'medium')),
                    'low' => count(array_filter($serviceRisks, static fn ($r): bool => $r['severity'] === 'low')),
                ],
                'access' => $this->authorization !== null
                    ? $this->authorization->accessMap($ctx, 'asset', AssetPolicies::assetObject($service), AssetPolicies::ACCESS_OPERATIONS)
                    : ['read' => true],
            ];
        }

        // Tickets linked to visible services (deduplicated across services).
        $visibleTickets = array_values(array_filter($snapshot['tickets'], static function (TicketDTO $ticket) use ($serviceIds): bool {
            foreach ($ticket->assetIds as $assetId) {
                if (isset($serviceIds[$assetId])) {
                    return true;
                }
            }
            return false;
        }));
        $openTickets = array_values(array_filter($visibleTickets, static fn (TicketDTO $t): bool => in_array($t->status, self::OPEN_TICKET_STATUSES, true)));
        $majorOpen = array_values(array_filter($openTickets, static fn (TicketDTO $t): bool => $t->majorIncident));
        $breachedOpen = array_values(array_filter($openTickets, static fn (TicketDTO $t): bool => $t->resolvedAt === null && Dates::isPast($t->sla->resolutionDueAt, $now)));
        $unassignedOpen = array_values(array_filter($openTickets, static fn (TicketDTO $t): bool => $t->assigneeId === null));
        $onHoldOpen = array_values(array_filter($openTickets, static fn (TicketDTO $t): bool => $t->status === 'on_hold'));
        $visibleTicketIds = [];
        foreach ($visibleTickets as $ticket) {
            $visibleTicketIds[$ticket->id] = true;
        }
        $visibleFeedback = array_values(array_filter($snapshot['feedback'], static fn (FeedbackDTO $f): bool => isset($visibleTicketIds[$f->ticketId])));
        $visibleFindings = array_values($unionFindings);

        // Workload by support group and assignee across open visible-service incidents.
        $byGroup = [];
        $byAssignee = [];
        foreach ($openTickets as $ticket) {
            $gid = $ticket->groupId ?? '_unrouted';
            if (!isset($byGroup[$gid])) {
                $byGroup[$gid] = [
                    'groupId' => $ticket->groupId,
                    'groupName' => $ticket->groupId !== null ? ($groups[$ticket->groupId]->name ?? 'Unknown group') : 'Unrouted',
                    'open' => 0, 'unassigned' => 0, 'major' => 0, 'onHold' => 0,
                ];
            }
            $byGroup[$gid]['open']++;
            if ($ticket->assigneeId === null) {
                $byGroup[$gid]['unassigned']++;
            }
            if ($ticket->majorIncident) {
                $byGroup[$gid]['major']++;
            }
            if ($ticket->status === 'on_hold') {
                $byGroup[$gid]['onHold']++;
            }
            $aid = $ticket->assigneeId ?? '_unassigned';
            if (!isset($byAssignee[$aid])) {
                $byAssignee[$aid] = [
                    'userId' => $ticket->assigneeId,
                    'name' => $ticket->assigneeId !== null ? ($users[$ticket->assigneeId]->name ?? 'Unknown user') : 'Unassigned',
                    'open' => 0, 'major' => 0,
                ];
            }
            $byAssignee[$aid]['open']++;
            if ($ticket->majorIncident) {
                $byAssignee[$aid]['major']++;
            }
        }
        $groupWorkload = array_values($byGroup);
        usort($groupWorkload, static fn (array $a, array $b): int => $b['open'] <=> $a['open'] ?: strcmp($a['groupName'], $b['groupName']));
        $assigneeWorkload = array_values($byAssignee);
        usort($assigneeWorkload, static fn (array $a, array $b): int => $b['open'] <=> $a['open'] ?: strcmp($a['name'], $b['name']));
        $assigneeWorkload = array_slice($assigneeWorkload, 0, 10);

        $severityRank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($allRisks, static fn (array $a, array $b): int => ($severityRank[$a['severity']] ?? 9) <=> ($severityRank[$b['severity']] ?? 9) ?: strcmp($a['serviceName'], $b['serviceName']));

        $ticketShape = static function (TicketDTO $t) use ($users, $groups, $now): array {
            return [
                'id' => $t->id,
                'reference' => $t->number,
                'title' => $t->title,
                'status' => $t->status,
                'priority' => $t->priority,
                'majorIncident' => $t->majorIncident,
                'groupId' => $t->groupId,
                'groupName' => $t->groupId !== null ? ($groups[$t->groupId]->name ?? 'Unknown group') : 'Unrouted',
                'assigneeId' => $t->assigneeId,
                'assigneeName' => $t->assigneeId !== null ? ($users[$t->assigneeId]->name ?? 'Unknown user') : null,
                'createdAt' => $t->createdAt,
                'updatedAt' => $t->updatedAt,
                'resolutionDueAt' => $t->sla->resolutionDueAt,
                'breached' => in_array($t->status, self::OPEN_TICKET_STATUSES, true) && Dates::isPast($t->sla->resolutionDueAt, $now),
                'serviceIds' => array_values(array_filter($t->assetIds, static fn (string $id): bool => isset($serviceIds[$id]))),
            ];
        };
        $priorityTickets = array_map($ticketShape, $openTickets);
        usort($priorityTickets, static function (array $a, array $b): int {
            $score = static fn (array $t): int => ((int) $t['majorIncident'] * 8) + ((int) $t['breached'] * 4) + (($t['assigneeId'] === null ? 1 : 0) * 2) + ($t['priority'] === 'critical' ? 2 : ($t['priority'] === 'high' ? 1 : 0));
            return $score($b) <=> $score($a) ?: strcmp($b['updatedAt'], $a['updatedAt']);
        });

        $visibleChanges = array_values(array_filter($snapshot['changes'], static function ($change) use ($serviceIds): bool {
            foreach ($change->assetIds as $assetId) {
                if (isset($serviceIds[$assetId])) {
                    return true;
                }
            }
            return false;
        }));
        $activeChanges = array_values(array_filter($visibleChanges, static fn ($change): bool => in_array($change->status, self::ACTIVE_CHANGE_STATUSES, true)));
        usort($activeChanges, static fn ($a, $b): int => strcmp((string) $a->plannedStart, (string) $b->plannedStart));
        $activeChangeRows = array_map(static fn ($change): array => [
            'id' => $change->id, 'reference' => $change->reference, 'title' => $change->title,
            'status' => $change->status, 'plannedStart' => $change->plannedStart, 'plannedEnd' => $change->plannedEnd,
        ], array_slice($activeChanges, 0, 10));

        $visibleProblems = array_values(array_filter($snapshot['problems'], static function ($problem) use ($serviceIds): bool {
            foreach ($problem->assetIds as $assetId) {
                if (isset($serviceIds[$assetId])) {
                    return true;
                }
            }
            return false;
        }));
        $visibleRequests = array_values(array_filter($snapshot['serviceRequests'], static function ($request) use ($serviceIds): bool {
            foreach ($request->assetIds as $assetId) {
                if (isset($serviceIds[$assetId])) {
                    return true;
                }
            }
            return false;
        }));
        $currentSlo = $this->slaYearStats(array_values(array_filter($visibleTickets, static fn (TicketDTO $t): bool => (int) substr($t->createdAt, 0, 4) === $currentYear)), $now);

        return [
            'generatedAt' => $now,
            'scope' => ['visibleServices' => count($visibleServices), 'ticketScope' => 'tickets linked to visible services'],
            'metrics' => [
                'services' => count($visibleServices),
                'servicesWithRisks' => $servicesWithRisks,
                'servicesKcsGap' => $servicesKcsGap,
                'servicesBelowSlo90' => $servicesBelowSlo,
                'openIncidents' => count($openTickets),
                'majorOpenIncidents' => count($majorOpen),
                'breachedOpenIncidents' => count($breachedOpen),
                'unassignedOpenIncidents' => count($unassignedOpen),
                'onHoldIncidents' => count($onHoldOpen),
                'activeChanges' => count($activeChanges),
                'openProblems' => count(array_filter($visibleProblems, static fn ($p): bool => !in_array($p->status, ['closed', 'cancelled'], true))),
                'openServiceRequests' => count(array_filter($visibleRequests, static fn ($r): bool => !in_array($r->status, ['fulfilled', 'rejected', 'cancelled'], true))),
                'riskCounts' => $riskCounts,
                'sloCurrentYear' => $currentSlo,
            ],
            'satisfaction' => $this->summarizeFeedback($visibleFeedback),
            'vulnerabilities' => [
                'summary' => $this->vulnerabilities !== null
                    ? $this->vulnerabilities->summarize($visibleFindings)
                    : ['total' => 0, 'bySeverity' => ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0], 'affectedCiCount' => 0],
                'findings' => $visibleFindings,
            ],
            'risks' => array_slice($allRisks, 0, 15),
            'serviceHealth' => $serviceRows,
            'workload' => ['groups' => $groupWorkload, 'assignees' => $assigneeWorkload],
            'priorityIncidents' => array_slice($priorityTickets, 0, 12),
            'activeChanges' => $activeChangeRows,
        ];
    }

    /** @param array<string, mixed> $snapshot @return array<int, array<string, mixed>> */
    private function risksForAnalysis(array $analysis, array $snapshot): array
    {
        $asset = $analysis['asset'];
        $assetById = $snapshot['assetsById'];
        $assets = [$asset];
        foreach ($analysis['closureIds'] as $id) {
            if (isset($assetById[$id])) {
                $assets[] = $assetById[$id];
            }
        }
        $health = ['refreshDue' => [], 'eol' => [], 'vendorSupport' => [], 'compliance' => []];
        $today = substr((string) $snapshot['generatedAt'], 0, 10);
        $soon = static function (?string $date) use ($today): ?array {
            if ($date === null || $date === '') {
                return null;
            }
            $days = (int) floor((strtotime($date . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
            if ($days > 90) {
                return null;
            }
            return ['daysUntil' => $days, 'overdue' => $days < 0];
        };
        foreach ($assets as $candidate) {
            $base = ['id' => $candidate->id, 'ciNumber' => $candidate->ciNumber, 'name' => $candidate->name];
            foreach (['refreshDate' => 'refreshDue', 'endOfSupportDate' => 'eol', 'vendorSupportEndDate' => 'vendorSupport', 'complianceExpiry' => 'compliance'] as $field => $bucket) {
                $date = $candidate->$field;
                $info = $date !== null ? $soon($date) : null;
                if ($info !== null) {
                    $health[$bucket][] = $base + ['date' => $date] + $info;
                }
            }
            if ($candidate->complianceStatus === 'non_compliant') {
                $health['compliance'][] = $base + ['date' => $candidate->complianceExpiry, 'daysUntil' => null, 'overdue' => true, 'status' => $candidate->complianceStatus];
            }
        }
        $risks = [];
        foreach ($health as $bucket => $rows) {
            foreach ($rows as $row) {
                $overdue = (bool) ($row['overdue'] ?? false);
                $risks[] = [
                    'type' => $bucket === 'compliance' && ($row['status'] ?? '') === 'non_compliant' ? 'compliance' : $bucket,
                    'severity' => $overdue ? 'high' : 'medium',
                    'title' => match ($bucket) {
                        'refreshDue' => 'CI refresh/revalidation due',
                        'eol' => 'End of support approaching',
                        'vendorSupport' => 'Vendor support ending',
                        default => 'Compliance issue/expiry',
                    },
                    'detail' => ($row['name'] ?? '') . ' (' . ($row['ciNumber'] ?? '') . ')' . (!empty($row['date']) ? ' - ' . $row['date'] : ''),
                    'assetId' => $row['id'] ?? null,
                    'date' => $row['date'] ?? null,
                    'daysUntil' => $row['daysUntil'] ?? null,
                ];
            }
        }
        $vulnSummary = $analysis['vulnerabilities']['summary'];
        $criticalVuln = (int) ($vulnSummary['bySeverity']['critical'] ?? 0);
        $highVuln = (int) ($vulnSummary['bySeverity']['high'] ?? 0);
        if ($criticalVuln > 0 || $highVuln > 0) {
            $risks[] = [
                'type' => 'vulnerability',
                'severity' => $criticalVuln > 0 ? 'high' : 'medium',
                'title' => 'Vulnerability exposure',
                'detail' => sprintf('%d critical and %d high findings across the service and its dependencies.', $criticalVuln, $highVuln),
                'assetId' => null, 'date' => null, 'daysUntil' => null,
            ];
        }
        if (count($analysis['publishedKb']) === 0) {
            $risks[] = [
                'type' => 'kcs', 'severity' => 'medium', 'title' => 'Knowledge coverage gap',
                'detail' => 'No published KCS article covers this service.', 'assetId' => null, 'date' => null, 'daysUntil' => null,
            ];
        }
        $majorOpen = count(array_filter($analysis['openIncidents'], static fn (TicketDTO $t): bool => $t->majorIncident));
        if ($majorOpen > 0) {
            $risks[] = [
                'type' => 'major_incident', 'severity' => 'high', 'title' => 'Open major incident',
                'detail' => sprintf('%d open major incident(s) linked to this service.', $majorOpen), 'assetId' => null, 'date' => null, 'daysUntil' => null,
            ];
        }
        $breachedOpen = count(array_filter($analysis['openIncidents'], static fn (TicketDTO $t): bool => $t->resolvedAt === null && Dates::isPast($t->sla->resolutionDueAt, (string) $snapshot['generatedAt'])));
        if ($breachedOpen > 0) {
            $risks[] = [
                'type' => 'sla', 'severity' => 'high', 'title' => 'SLA resolution breach on open incidents',
                'detail' => sprintf('%d open incident(s) are past their resolution due time.', $breachedOpen), 'assetId' => null, 'date' => null, 'daysUntil' => null,
            ];
        }
        $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($risks, static fn (array $a, array $b): int => ($rank[$a['severity']] ?? 9) <=> ($rank[$b['severity']] ?? 9));
        return $risks;
    }

    /** @param TicketDTO[] $rows @return array<string, mixed> */
    private function slaYearStats(array $rows, string $now): array
    {
        $responseTotal = 0; $responseMet = 0; $resolutionTotal = 0; $resolutionMet = 0; $resolved = 0; $breached = 0; $nearBreach = 0; $pausedTotalMs = 0;
        foreach ($rows as $ticket) {
            $state = $this->sla?->describe($ticket->sla, $ticket, $now);
            if ($ticket->sla->firstResponseAt !== null) {
                $responseTotal++;
                if ($state !== null ? !($state['responseBreached'] ?? false) : $ticket->sla->firstResponseAt <= $ticket->sla->responseDueAt) {
                    $responseMet++;
                }
            }
            if ($ticket->resolvedAt !== null) {
                $resolved++;
                $resolutionTotal++;
                if ($state !== null ? !($state['resolutionBreached'] ?? false) : $ticket->resolvedAt <= $ticket->sla->resolutionDueAt) {
                    $resolutionMet++;
                }
            } elseif ($state !== null ? ($state['resolutionBreached'] ?? false) : Dates::isPast($ticket->sla->resolutionDueAt, $now)) {
                $breached++;
            }
            if ($state !== null) {
                if (in_array($ticket->status, self::OPEN_TICKET_STATUSES, true) && !empty($state['nearBreach'])) { $nearBreach++; }
                $pausedTotalMs += (int) ($state['pausedMs'] ?? 0);
            }
        }
        return [
            'total' => count($rows),
            'open' => count(array_filter($rows, static fn (TicketDTO $t): bool => in_array($t->status, self::OPEN_TICKET_STATUSES, true))),
            'resolved' => $resolved,
            'breached' => $breached,
            'nearBreach' => $nearBreach,
            'pausedTotalHours' => round($pausedTotalMs / 3600000, 2),
            'responseCompliance' => $responseTotal > 0 ? (int) round($responseMet / $responseTotal * 100) : null,
            'resolutionCompliance' => $resolutionTotal > 0 ? (int) round($resolutionMet / $resolutionTotal * 100) : null,
            'responseMet' => $responseMet,
            'responseTotal' => $responseTotal,
            'resolutionMet' => $resolutionMet,
            'resolutionTotal' => $resolutionTotal,
        ];
    }

    /** @return array<string, mixed> */
    public function profile(AuthContextDTO $ctx, string $serviceId): array
    {
        $asset = $this->assetService->get($ctx, $serviceId);
        if ($asset->type !== 'service') {
            throw HttpException::notFound('Service profile not found.', 'service_not_found');
        }
        $tenantId = $ctx->tenant->id;
        $snapshot = $this->visibleSnapshot($ctx);
        $analysis = $this->analyzeService($asset, $snapshot);
        $summary = $this->publicSummary($analysis);

        $users = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $users[$user->id] = $user;
        }
        $groups = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groups[$group->id] = $group;
        }
        $owner = $asset->ownerId !== null ? ($users[$asset->ownerId] ?? null) : null;
        $supportGroup = $asset->supportGroupId !== null ? ($groups[$asset->supportGroupId] ?? null) : null;
        $organisation = $asset->customerOrganisationId !== null ? $this->customerOrganisations->find($tenantId, $asset->customerOrganisationId) : null;
        $site = $asset->siteId !== null ? $this->customerSites->find($tenantId, $asset->siteId) : null;
        $contract = $asset->contractId !== null ? $this->contracts->find($tenantId, $asset->contractId) : null;

        $assetById = $snapshot['assetsById'];
        $shapeAsset = static fn (AssetDTO $a): array => [
            'id' => $a->id,
            'ciNumber' => $a->ciNumber,
            'name' => $a->name,
            'type' => $a->type,
            'criticality' => $a->criticality,
            'environment' => $a->environment,
            'lifecycleStatus' => $a->lifecycleStatus,
        ];
        $dependsOn = [];
        foreach ($asset->dependsOnIds as $depId) {
            if (isset($assetById[$depId])) {
                $dependsOn[] = $shapeAsset($assetById[$depId]);
            }
        }
        $dependents = [];
        foreach ($snapshot['assets'] as $candidate) {
            if ($candidate->id !== $asset->id && in_array($asset->id, $candidate->dependsOnIds, true)) {
                $dependents[] = $shapeAsset($candidate);
            }
        }
        $closureAssets = [];
        foreach ($analysis['closureIds'] as $closureId) {
            if (isset($assetById[$closureId])) {
                $closureAssets[] = $assetById[$closureId];
            }
        }

        // CMDB health for the service and its dependency closure.
        $health = ['refreshDue' => [], 'eol' => [], 'vendorSupport' => [], 'compliance' => []];
        $today = substr((string) $snapshot['generatedAt'], 0, 10);
        $soon = static function (?string $date) use ($today): ?array {
            if ($date === null || $date === '') {
                return null;
            }
            $days = (int) floor((strtotime($date . ' 00:00:00 UTC') - strtotime($today . ' 00:00:00 UTC')) / 86400);
            if ($days > 90) {
                return null;
            }
            return ['daysUntil' => $days, 'overdue' => $days < 0, 'dueSoon' => $days >= 0];
        };
        $healthAssets = array_merge([$asset], $closureAssets);
        $seenHealthAssets = [];
        foreach ($healthAssets as $candidate) {
            if (isset($seenHealthAssets[$candidate->id])) {
                continue;
            }
            $seenHealthAssets[$candidate->id] = true;
            $base = $shapeAsset($candidate);
            foreach (['refreshDate' => 'refreshDue', 'endOfSupportDate' => 'eol', 'vendorSupportEndDate' => 'vendorSupport', 'complianceExpiry' => 'compliance'] as $field => $bucket) {
                $date = $candidate->$field;
                $info = $date !== null ? $soon($date) : null;
                if ($info !== null) {
                    $health[$bucket][] = $base + ['date' => $date] + $info;
                }
            }
            if ($candidate->complianceStatus === 'non_compliant') {
                $health['compliance'][] = $base + ['date' => $candidate->complianceExpiry, 'daysUntil' => null, 'overdue' => true, 'status' => $candidate->complianceStatus];
            }
        }

        $risks = $this->risksForAnalysis($analysis, $snapshot);

        // Recent linked activity.
        $byUpdatedDesc = static fn (object $a, object $b): int => strcmp((string) ($b->updatedAt ?? ''), (string) ($a->updatedAt ?? ''));
        $ticketsRecent = $analysis['linkedTickets'];
        usort($ticketsRecent, $byUpdatedDesc);
        $recentIncidents = array_map(static fn (TicketDTO $t): array => [
            'id' => $t->id, 'reference' => $t->number, 'title' => $t->title, 'status' => $t->status,
            'priority' => $t->priority, 'majorIncident' => $t->majorIncident, 'createdAt' => $t->createdAt, 'updatedAt' => $t->updatedAt,
        ], array_slice($ticketsRecent, 0, 8));
        $changesRecent = $analysis['serviceChanges'];
        usort($changesRecent, $byUpdatedDesc);
        $recentChanges = array_map(static fn ($c): array => [
            'id' => $c->id, 'reference' => $c->reference, 'title' => $c->title, 'status' => $c->status,
            'plannedStart' => $c->plannedStart, 'plannedEnd' => $c->plannedEnd, 'updatedAt' => $c->updatedAt,
        ], array_slice($changesRecent, 0, 6));
        $problemsRecent = $analysis['problemsAffecting'];
        usort($problemsRecent, $byUpdatedDesc);
        $recentProblems = array_map(static fn ($p): array => [
            'id' => $p->id, 'reference' => $p->reference, 'title' => $p->title, 'status' => $p->status,
            'priority' => $p->priority, 'updatedAt' => $p->updatedAt,
        ], array_slice($problemsRecent, 0, 6));
        $requestsRecent = $analysis['requestsAffecting'];
        usort($requestsRecent, $byUpdatedDesc);
        $recentRequests = array_map(static fn ($r): array => [
            'id' => $r->id, 'reference' => $r->reference, 'title' => $r->title, 'status' => $r->status,
            'priority' => $r->priority, 'updatedAt' => $r->updatedAt,
        ], array_slice($requestsRecent, 0, 6));

        // PIRs and improvement actions linked through incidents/problems/changes/requests/PIRs.
        $linkedProblemIds = array_fill_keys(array_map(static fn ($p): string => $p->id, $analysis['problemsAffecting']), true);
        $linkedChangeIds = array_fill_keys(array_map(static fn ($c): string => $c->id, $analysis['serviceChanges']), true);
        $linkedRequestIds = array_fill_keys(array_map(static fn ($r): string => $r->id, $analysis['requestsAffecting']), true);
        $linkedTicketIds = array_fill_keys(array_map(static fn (TicketDTO $t): string => $t->id, $analysis['linkedTickets']), true);
        $linkedTicketNumbers = array_fill_keys(array_map(static fn (TicketDTO $t): string => $t->number, $analysis['linkedTickets']), true);
        $linkedPirs = array_values(array_filter($this->pirs->forTenant($tenantId), function ($p) use ($ctx, $linkedTicketIds): bool {
            if ($p->ticketId === null || !isset($linkedTicketIds[$p->ticketId])) {
                return false;
            }
            return $this->authorization === null || $this->authorization->isVisible($ctx, 'pir', ImprovementPolicies::pirObject($p), 'read');
        }));
        $linkedPirIds = array_fill_keys(array_map(static fn ($p): string => $p->id, $linkedPirs), true);
        $linkedIds = $linkedProblemIds + $linkedChangeIds + $linkedRequestIds + $linkedPirIds + $linkedTicketIds + $linkedTicketNumbers;
        $todayDay = Dates::day((string) $snapshot['generatedAt']);
        $actions = [];
        foreach ($this->improvementActions->forTenant($tenantId) as $action) {
            if ($action->sourceId === null || !isset($linkedIds[$action->sourceId])) {
                continue;
            }
            if ($this->authorization !== null && !$this->authorization->isVisible($ctx, 'improvement_action', ImprovementPolicies::actionObject($action), 'read')) {
                continue;
            }
            $actions[] = [
                'id' => $action->id,
                'title' => $action->title,
                'description' => $action->description,
                'sourceType' => $action->sourceType,
                'sourceLabel' => $action->sourceLabel,
                'priority' => $action->priority,
                'status' => $action->status,
                'ownerId' => $action->ownerId,
                'ownerName' => $action->ownerId !== null ? ($users[$action->ownerId]->name ?? null) : null,
                'dueDate' => $action->dueDate,
                'overdue' => !in_array($action->status, ['done', 'cancelled'], true) && $action->dueDate !== null && $action->dueDate < $todayDay,
                'benefit' => $action->benefit,
                'progressNotes' => $action->progressNotes,
            ];
        }
        usort($actions, static fn (array $a, array $b): int => ((int) $b['overdue'] <=> (int) $a['overdue']) ?: strcmp((string) ($a['dueDate'] ?? '9999'), (string) ($b['dueDate'] ?? '9999')));

        return [
            'generatedAt' => $snapshot['generatedAt'],
            'access' => $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'asset', AssetPolicies::assetObject($asset), AssetPolicies::ACCESS_OPERATIONS)
                : ['read' => true],
            'service' => [
                'id' => $asset->id,
                'ciNumber' => $asset->ciNumber,
                'name' => $asset->name,
                'description' => $asset->description,
                'type' => $asset->type,
                'criticality' => $asset->criticality,
                'environment' => $asset->environment,
                'lifecycleStatus' => $asset->lifecycleStatus,
                'location' => $asset->location,
                'country' => $asset->country,
                'category' => $asset->category,
                'ownerId' => $asset->ownerId,
                'owner' => $owner !== null ? ['id' => $owner->id, 'name' => $owner->name, 'email' => $owner->email] : null,
                'supportGroupId' => $asset->supportGroupId,
                'supportGroup' => $supportGroup !== null ? ['id' => $supportGroup->id, 'name' => $supportGroup->name, 'code' => $supportGroup->code] : null,
                'serviceHours' => $asset->serviceHours,
                'availabilityTarget' => $asset->availabilityTarget,
                'goLiveDate' => $asset->goLiveDate,
                'endOfSupportDate' => $asset->endOfSupportDate,
                'refreshDate' => $asset->refreshDate,
                'vendorSupportEndDate' => $asset->vendorSupportEndDate,
                'complianceStatus' => $asset->complianceStatus,
                'complianceExpiry' => $asset->complianceExpiry,
                'lastVerifiedAt' => $asset->lastVerifiedAt,
                'notes' => $asset->notes,
                'customFields' => $asset->customFields,
                'updatedAt' => $asset->updatedAt,
            ],
            'commitments' => [
                'slaLevel' => $analysis['slaLevel'],
                'serviceHours' => $asset->serviceHours,
                'availabilityTarget' => $asset->availabilityTarget,
                'customerOrganisation' => $organisation !== null ? ['id' => $organisation->id, 'name' => $organisation->name, 'code' => $organisation->code, 'status' => $organisation->status] : null,
                'site' => $site !== null ? ['id' => $site->id, 'name' => $site->name, 'location' => $site->location, 'country' => $site->country, 'timezone' => $site->timezone, 'serviceHours' => $site->serviceHours] : null,
                'contract' => $contract !== null ? [
                    'id' => $contract->id, 'name' => $contract->name, 'reference' => $contract->reference, 'status' => $contract->status,
                    'startDate' => $contract->startDate, 'endDate' => $contract->endDate,
                    'serviceHours' => $contract->serviceHours,
                    'availabilityTarget' => $contract->availabilityTarget,
                    'incidentResponseMinutes' => $contract->incidentResponseMinutes,
                    'incidentResolutionMinutes' => $contract->incidentResolutionMinutes,
                ] : null,
            ],
            'satisfaction' => $summary['satisfaction'],
            'slaLevel' => $summary['slaLevel'],
            'years' => $summary['years'],
            'trend' => $summary['trend'],
            'kcs' => $summary['kcs'] + ['published' => array_map(static fn ($k): array => ['id' => $k->id, 'reference' => $k->reference, 'title' => $k->title], $analysis['publishedKb']), 'draft' => array_map(static fn ($k): array => ['id' => $k->id, 'reference' => $k->reference, 'title' => $k->title], $analysis['draftKb'])],
            'counts' => [
                'incidentsTotal' => count($analysis['linkedTickets']),
                'openIncidents' => count($analysis['openIncidents']),
                'activeChanges' => count($analysis['activeChanges']),
                'openProblems' => count($analysis['openProblems']),
                'openServiceRequests' => count($analysis['openRequests']),
                'knowledgePublished' => count($analysis['publishedKb']),
                'knowledgeDraft' => count($analysis['draftKb']),
            ],
            'vulnerabilities' => $analysis['vulnerabilities'],
            'cmdbHealth' => $health,
            'dependencies' => ['dependsOn' => $dependsOn, 'dependents' => $dependents, 'closure' => array_map($shapeAsset, $closureAssets)],
            'risks' => $risks,
            'backlog' => [
                'incidents' => array_map(static fn (TicketDTO $t): array => ['id' => $t->id, 'reference' => $t->number, 'title' => $t->title, 'status' => $t->status, 'priority' => $t->priority, 'majorIncident' => $t->majorIncident], $analysis['openIncidents']),
                'changes' => array_map(static fn ($c): array => ['id' => $c->id, 'reference' => $c->reference, 'title' => $c->title, 'status' => $c->status, 'plannedStart' => $c->plannedStart], $analysis['activeChanges']),
                'problems' => array_map(static fn ($p): array => ['id' => $p->id, 'reference' => $p->reference, 'title' => $p->title, 'status' => $p->status], $analysis['openProblems']),
                'serviceRequests' => array_map(static fn ($r): array => ['id' => $r->id, 'reference' => $r->reference, 'title' => $r->title, 'status' => $r->status], $analysis['openRequests']),
            ],
            'recent' => [
                'incidents' => $recentIncidents,
                'changes' => $recentChanges,
                'problems' => $recentProblems,
                'serviceRequests' => $recentRequests,
                'pirs' => array_map(static fn ($p): array => ['id' => $p->id, 'title' => $p->title, 'status' => $p->status, 'ticketId' => $p->ticketId, 'ticketNumber' => $p->ticketNumber, 'publishedAt' => $p->publishedAt], $linkedPirs),
            ],
            'improvementActions' => $actions,
        ];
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

    /** @param array<string, AssetDTO> $assetById @param string[] $startIds @return array<string, bool> */
    private function dependencyClosure(array $assetById, array $startIds): array
    {
        $ids = [];
        $queue = $startIds;
        while ($queue !== []) {
            $id = array_shift($queue);
            if (!is_string($id) || isset($ids[$id]) || !isset($assetById[$id])) {
                continue;
            }
            $ids[$id] = true;
            foreach ($assetById[$id]->dependsOnIds as $dependency) {
                $queue[] = $dependency;
            }
        }
        return $ids;
    }
}
