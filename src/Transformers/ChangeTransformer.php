<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\SlaService;
use TinyTickets\Support\Dates;
use TinyTickets\Support\ItsmConfig;

/**
 * Transforms ChangeDTO aggregates into three API projections:
 *  - toSummary(): full overview cards/lists for change roles;
 *  - toApi(): full change detail including plans, approvals, events, collisions
 *    and capability flags for app:tiny_tickets:change_coordinator / app:tiny_tickets:change_manager / core:master_administrator;
 *  - toBasic(): minimal information for CI owners about approved or past
 *    changes affecting only the CIs they own (no plans, approvals, collision
 *    details, actors or audit timeline).
 */
final class ChangeTransformer
{
    public function __construct(private readonly ItsmConfig $config, private readonly ?SlaService $sla = null)
    {
    }

    /**
     * @param array{usersById?:array<string,UserDTO>, assetsById?:array<string,AssetDTO>} $refs
     * @param array<int, array<string, mixed>> $collisions
     * @param array<int, array<string, mixed>> $freezes
     * @return array<string, mixed>
     */
    public function toSummary(ChangeDTO $change, array $refs = [], array $collisions = [], array $freezes = []): array
    {
        $refs = $this->normalizeRefs($refs);
        $creator = $refs['usersById'][$change->createdById] ?? null;
        return [
            'id' => $change->id,
            'tenantId' => $change->tenantId,
            'reference' => $change->reference,
            'title' => $change->title,
            'type' => $change->type,
            'typeLabel' => $this->config->changeTypeLabel($change->type),
            'typeColor' => $this->config->changeTypeColor($change->type),
            'typeIcon' => $this->config->changeTypeIcon($change->type),
            'status' => $change->status,
            'statusLabel' => $this->config->changeStatusLabel($change->status),
            'statusColor' => $this->config->changeStatusColor($change->status),
            'statusIcon' => $this->config->changeStatusIcon($change->status),
            'statusGroup' => $this->config->changeStatusGroup($change->status),
            'risk' => $change->risk,
            'riskLabel' => $this->config->changeRiskLabel($change->risk),
            'riskColor' => $this->config->changeRiskColor($change->risk),
            'riskIcon' => $this->config->changeRiskIcon($change->risk),
            'impact' => $change->impact,
            'impactLabel' => $this->config->changeImpactLabel($change->impact),
            'impactShortLabel' => $this->config->changeImpactShortLabel($change->impact),
            'category' => $change->category,
            'categoryLabel' => $this->config->changeCategoryLabel($change->category),
            'plannedStart' => $change->plannedStart,
            'plannedEnd' => $change->plannedEnd,
            'assetIds' => array_values($change->assetIds),
            'assets' => $this->assetSummaries($change->assetIds, $refs['assetsById']),
            'assetCount' => count($change->assetIds),
            'createdById' => $change->createdById,
            'createdByName' => $creator?->name,
            'submittedAt' => $change->submittedAt,
            'decidedAt' => $change->decidedAt,
            'decisionNote' => $change->decisionNote,
            'collisionCount' => count($collisions),
            'hasCollisions' => $collisions !== [],
            'freezeCount' => count($freezes),
            'hasFreezeConflict' => $freezes !== [],
            'templateId' => $change->templateId,
            'templateName' => $change->templateName,
            'templateVersion' => $change->templateVersion,
            'preApproved' => $change->preApproved,
            'customerOrganisationId' => $change->customerOrganisationId,
            'contractId' => $change->contractId,
            'createdAt' => $change->createdAt,
            'updatedAt' => $change->updatedAt,
            'archived' => $change->archived,
            'sla' => $change->sla !== null && $this->sla !== null ? $this->sla->describeChange($change->sla, $change->status, Dates::now(), $change->tenantId) : null,
        ];
    }

    /**
     * @param array{usersById?:array<string,UserDTO>, assetsById?:array<string,AssetDTO>} $refs
     * @param array<int, array<string, mixed>> $collisions
     * @param array<int, array<string, mixed>> $freezes
     * @return array<string, mixed>
     */
    public function toApi(ChangeDTO $change, AuthContextDTO $actor, array $refs = [], array $collisions = [], array $freezes = []): array
    {
        $refs = $this->normalizeRefs($refs);
        $data = $this->toSummary($change, $refs, $collisions, $freezes);
        $userName = static function (?string $id) use ($refs): ?string {
            if ($id === null) {
                return null;
            }
            $user = $refs['usersById'][$id] ?? null;
            return $user?->name;
        };
        $canManage = $actor->can('app:tiny_tickets:changes.manage');
        // ChangeService::show() applies the shared approval policy (peers, sole approver and strict four-eyes) and scope checks.
        $canApprove = $actor->can('app:tiny_tickets:changes.approve') && $change->status === 'submitted';

        $data['description'] = $change->description;
        $data['reason'] = $change->reason;
        $data['implementationPlan'] = $change->implementationPlan;
        $data['rollbackPlan'] = $change->rollbackPlan;
        $data['testPlan'] = $change->testPlan;
        $data['submittedById'] = $change->submittedById;
        $data['submittedByName'] = $userName($change->submittedById);
        $data['decidedById'] = $change->decidedById;
        $data['decidedByName'] = $userName($change->decidedById);
        $data['startedAt'] = $change->startedAt;
        $data['startedById'] = $change->startedById;
        $data['startedByName'] = $userName($change->startedById);
        $data['actualEndAt'] = $change->actualEndAt;
        $data['outcome'] = $change->outcome;
        $data['implementationNotes'] = $change->implementationNotes;
        $data['cancelledAt'] = $change->cancelledAt;
        $data['cancelledById'] = $change->cancelledById;
        $data['cancelledByName'] = $userName($change->cancelledById);
        $data['cancelReason'] = $change->cancelReason;
        $data['collisions'] = array_values($collisions);
        $data['freezeConflicts'] = array_values($freezes);
        $data['events'] = array_map(static fn ($event): array => $event->toArray(), $change->events);
        $data['permissions'] = [
            'canEdit' => $canManage && in_array($change->status, ['draft', 'submitted', 'rejected'], true),
            'canSubmit' => $canManage && in_array($change->status, ['draft', 'rejected'], true),
            'canApprove' => $canApprove,
            'canReject' => $canApprove,
            'canStart' => $canManage && $change->status === 'approved',
            'canComplete' => $canManage && $change->status === 'in_progress',
            'canCancel' => $canManage && in_array($change->status, ['draft', 'submitted', 'approved'], true),
        ];
        return $data;
    }

    /**
     * Basic projection for CI owners: only changes affecting CIs they own, and
     * only their own CIs are listed. No plans, approvals, collisions or audit
     * data are exposed.
     *
     * @param array<string,AssetDTO> $assetsById
     * @return array<string, mixed>
     */
    public function toBasic(ChangeDTO $change, AuthContextDTO $owner, array $assetsById = []): array
    {
        $ownedAssetIds = [];
        foreach ($change->assetIds as $assetId) {
            $asset = $assetsById[$assetId] ?? null;
            if ($asset !== null && $asset->ownerId === $owner->user->id) {
                $ownedAssetIds[] = $assetId;
            }
        }

        return [
            'id' => $change->id,
            'reference' => $change->reference,
            'title' => $change->title,
            'description' => $change->description,
            'reason' => $change->reason,
            'type' => $change->type,
            'typeLabel' => $this->config->changeTypeLabel($change->type),
            'typeColor' => $this->config->changeTypeColor($change->type),
            'typeIcon' => $this->config->changeTypeIcon($change->type),
            'status' => $change->status,
            'statusLabel' => $this->config->changeStatusLabel($change->status),
            'statusColor' => $this->config->changeStatusColor($change->status),
            'statusIcon' => $this->config->changeStatusIcon($change->status),
            'statusGroup' => $this->config->changeStatusGroup($change->status),
            'risk' => $change->risk,
            'riskLabel' => $this->config->changeRiskLabel($change->risk),
            'riskColor' => $this->config->changeRiskColor($change->risk),
            'impactShortLabel' => $this->config->changeImpactShortLabel($change->impact),
            'plannedStart' => $change->plannedStart,
            'plannedEnd' => $change->plannedEnd,
            'assets' => $this->assetSummaries($ownedAssetIds, $assetsById),
            'scope' => 'basic',
        ];
    }

    /**
     * @param string[] $assetIds
     * @param array<string,AssetDTO> $assetsById
     * @return array<int, array<string, mixed>>
     */
    private function assetSummaries(array $assetIds, array $assetsById): array
    {
        $out = [];
        foreach ($assetIds as $assetId) {
            $asset = $assetsById[$assetId] ?? null;
            if ($asset === null) {
                continue;
            }
            $out[] = [
                'id' => $asset->id,
                'ciNumber' => $asset->ciNumber,
                'name' => $asset->name,
                'type' => $asset->type,
                'typeLabel' => $this->config->assetTypeLabel($asset->type),
                'typeIcon' => $this->config->assetTypeIcon($asset->type),
                'typeColor' => $this->config->assetTypeColor($asset->type),
                'lifecycleStatus' => $asset->lifecycleStatus,
                'lifecycleLabel' => $this->config->assetLifecycleLabel($asset->lifecycleStatus),
                'lifecycleColor' => $this->config->assetLifecycleColor($asset->lifecycleStatus),
                'lifecycleIcon' => $this->config->assetLifecycleIcon($asset->lifecycleStatus),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $refs
     * @return array{usersById:array<string,UserDTO>, assetsById:array<string,AssetDTO>}
     */
    private function normalizeRefs(array $refs): array
    {
        return [
            'usersById' => is_array($refs['usersById'] ?? null) ? $refs['usersById'] : [],
            'assetsById' => is_array($refs['assetsById'] ?? null) ? $refs['assetsById'] : [],
        ];
    }
}
