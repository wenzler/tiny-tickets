<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\FeedbackDTO;
use TinyTickets\Support\Dates;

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
    ) {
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
        $snapshot = $this->serviceProfiles->snapshot($tenantId);
        $allAssets = $snapshot['assets'];
        $canViewAll = $ctx->can('app:tiny_tickets:reports.view');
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
}
