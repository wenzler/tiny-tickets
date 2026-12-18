<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\DataListService;
use TinyTickets\Support\ItsmConfig;

/**
 * Transforms AssetDTO configuration items into API view models and compact
 * select options. Resolves owner/group names, lifecycle labels and incident
 * link counts, and adds capability flags for the signed-in actor.
 */
final class AssetTransformer
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly ?DataListService $lists = null,
    ) {
    }

    /**
     * @param array{
     *   usersById?:array<string,UserDTO>,
     *   groupsById?:array<string,GroupDTO>,
     *   linkStats?:array<string,array{total:int,open:int}>
     * } $refs
     * @return array<string, mixed>
     */
    public function toApi(AssetDTO $asset, AuthContextDTO $actor, array $refs = []): array
    {
        $usersById = $refs['usersById'] ?? [];
        $groupsById = $refs['groupsById'] ?? [];
        $linkStats = $refs['linkStats'] ?? [];
        $owner = $asset->ownerId !== null ? ($usersById[$asset->ownerId] ?? null) : null;
        $group = $asset->supportGroupId !== null ? ($groupsById[$asset->supportGroupId] ?? null) : null;
        $decommissionedBy = $asset->decommissionedById !== null ? ($usersById[$asset->decommissionedById] ?? null) : null;
        $stats = $linkStats[$asset->id] ?? ['total' => 0, 'open' => 0];
        $decommissioned = $asset->isDecommissioned();
        $canManage = $actor->can('app:tiny_tickets:assets.manage');

        return [
            'id' => $asset->id,
            'tenantId' => $asset->tenantId,
            'ciNumber' => $asset->ciNumber,
            'name' => $asset->name,
            'type' => $asset->type,
            'typeLabel' => $this->config->assetTypeLabel($asset->type),
            'typeColor' => $this->config->assetTypeColor($asset->type),
            'typeIcon' => $this->config->assetTypeIcon($asset->type),
            'description' => $asset->description,
            'lifecycleStatus' => $asset->lifecycleStatus,
            'lifecycleLabel' => $this->config->assetLifecycleLabel($asset->lifecycleStatus),
            'lifecycleColor' => $this->config->assetLifecycleColor($asset->lifecycleStatus),
            'lifecycleIcon' => $this->config->assetLifecycleIcon($asset->lifecycleStatus),
            'criticality' => $asset->criticality,
            'criticalityLabel' => $this->config->criticalityLabel($asset->criticality),
            'criticalityColor' => $this->config->criticalityColor($asset->criticality),
            'criticalityIcon' => $this->config->criticalityIcon($asset->criticality),
            'environment' => $asset->environment,
            'environmentLabel' => $this->lists !== null
                ? $this->lists->labelFor($asset->tenantId, DataListService::ENVIRONMENTS, $asset->environment)
                : $this->config->environmentLabel($asset->environment),
            'ownerId' => $asset->ownerId,
            'ownerName' => $owner?->name,
            'ownerEmail' => $owner?->email,
            'supportGroupId' => $asset->supportGroupId,
            'supportGroupName' => $group?->name,
            'location' => $asset->location,
            'country' => $asset->country,
            'countryLabel' => $asset->country !== null && $this->lists !== null ? $this->lists->labelFor($asset->tenantId, 'asset_countries', $asset->country) : $asset->country,
            'locationLabel' => $asset->location !== null && $this->lists !== null ? $this->lists->labelFor($asset->tenantId, 'asset_locations', $asset->location) : $asset->location,
            'serviceHours' => $asset->serviceHours,
            'serviceHoursLabel' => $asset->serviceHours !== null && $this->lists !== null ? $this->lists->labelFor($asset->tenantId, 'service_hours', $asset->serviceHours) : $asset->serviceHours,
            'availabilityTarget' => $asset->availabilityTarget,
            'availabilityTargetLabel' => $asset->availabilityTarget !== null && $this->lists !== null ? $this->lists->labelFor($asset->tenantId, 'availability_targets', $asset->availabilityTarget) : $asset->availabilityTarget,
            'vendor' => $asset->vendor,
            'vendorLabel' => $asset->vendor !== null && $this->lists !== null ? $this->lists->labelFor($asset->tenantId, 'asset_vendors', $asset->vendor) : $asset->vendor,
            'version' => $asset->version,
            'licenseType' => $asset->licenseType,
            'licenseTypeLabel' => $this->config->licenseTypeLabel($asset->licenseType),
            'licenseCount' => $asset->licenseCount,
            'licenseExpiry' => $asset->licenseExpiry,
            'hostname' => $asset->hostname,
            'ipAddress' => $asset->ipAddress,
            'operatingSystem' => $asset->operatingSystem,
            'operatingSystemLabel' => $asset->operatingSystem !== null && $this->lists !== null ? $this->lists->labelFor($asset->tenantId, 'asset_operating_systems', $asset->operatingSystem) : $asset->operatingSystem,
            'model' => $asset->model,
            'serialNumber' => $asset->serialNumber,
            'assetTag' => $asset->assetTag,
            'goLiveDate' => $asset->goLiveDate,
            'endOfSupportDate' => $asset->endOfSupportDate,
            'reviewDate' => $asset->reviewDate,
            'notes' => $asset->notes,
            'category' => $asset->category,
            'refreshDate' => $asset->refreshDate,
            'vendorSupportEndDate' => $asset->vendorSupportEndDate,
            'complianceStatus' => $asset->complianceStatus,
            'complianceExpiry' => $asset->complianceExpiry,
            'lastVerifiedAt' => $asset->lastVerifiedAt,
            'rackCapacity' => $asset->rackCapacity,
            'rackCapacityU' => $asset->rackCapacityU,
            'heightU' => $asset->heightU,
            'rackPositionU' => $asset->rackPositionU,
            'powerDrawWatts' => $asset->powerDrawWatts,
            'portCount' => $asset->portCount,
            'roomId' => $asset->roomId,
            'rackId' => $asset->rackId,
            'networkId' => $asset->networkId,
            'dependsOnIds' => array_values($asset->dependsOnIds),
            'networkInterfaces' => array_values($asset->networkInterfaces),
            'customFields' => $asset->customFields,
            'decommissionedAt' => $asset->decommissionedAt,
            'decommissionReason' => $asset->decommissionReason,
            'decommissionedById' => $asset->decommissionedById,
            'decommissionedByName' => $decommissionedBy?->name,
            'isDecommissioned' => $decommissioned,
            'canEdit' => $canManage && !$decommissioned,
            'canDecommission' => $canManage && !$decommissioned,
            'canReactivate' => $canManage && $decommissioned,
            'incidentCount' => (int) ($stats['total'] ?? 0),
            'openIncidentCount' => (int) ($stats['open'] ?? 0),
            'createdAt' => $asset->createdAt,
            'updatedAt' => $asset->updatedAt,
        ];
    }

    /**
     * Compact option shape for metadata, ticket linking and form selects.
     *
     * @return array<string, mixed>
     */
    public function toOption(AssetDTO $asset): array
    {
        $typeLabel = $this->config->assetTypeLabel($asset->type);
        $decommissioned = $asset->isDecommissioned();
        return [
            'id' => $asset->id,
            'ciNumber' => $asset->ciNumber,
            'name' => $asset->name,
            'type' => $asset->type,
            'typeLabel' => $typeLabel,
            'typeIcon' => $this->config->assetTypeIcon($asset->type),
            'typeColor' => $this->config->assetTypeColor($asset->type),
            'lifecycleStatus' => $asset->lifecycleStatus,
            'lifecycleLabel' => $this->config->assetLifecycleLabel($asset->lifecycleStatus),
            'active' => !$decommissioned,
            'label' => sprintf(
                '%s · %s (%s)%s',
                $asset->ciNumber,
                $asset->name,
                $typeLabel,
                $decommissioned ? ' — decommissioned' : ''
            ),
        ];
    }

    /**
     * Summary used when a configuration item is embedded in an incident.
     *
     * @return array<string, mixed>
     */
    public function toSummary(AssetDTO $asset): array
    {
        return [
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
            'criticality' => $asset->criticality,
            'criticalityLabel' => $this->config->criticalityLabel($asset->criticality),
            'criticalityColor' => $this->config->criticalityColor($asset->criticality),
            'isDecommissioned' => $asset->isDecommissioned(),
        ];
    }
}
