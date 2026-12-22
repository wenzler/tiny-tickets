<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\AssetPolicies;
use TinyTickets\Services\AuthorizationService;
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
        private readonly ?AuthorizationService $authorization = null,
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
        $access = $this->authorization !== null
            ? $this->authorization->accessMap($actor, 'asset', AssetPolicies::assetObject($asset), AssetPolicies::ACCESS_OPERATIONS)
            : [
                'read' => true,
                'update' => $actor->can('app:tiny_tickets:assets.manage') && !$decommissioned,
                'decommission' => $actor->can('app:tiny_tickets:assets.manage') && !$decommissioned,
                'reactivate' => $actor->can('app:tiny_tickets:assets.manage') && $decommissioned,
                'upload_attachment' => $actor->can('app:tiny_tickets:assets.manage') || $actor->can('app:tiny_tickets:ci.updateAny'),
                'delete_attachment' => $actor->can('app:tiny_tickets:assets.manage') || $actor->can('app:tiny_tickets:ci.updateAny'),
            ];
        $canManage = (bool) ($access['update'] ?? false);
        $canDecommission = (bool) ($access['decommission'] ?? false);
        $canReactivate = (bool) ($access['reactivate'] ?? false);

        return [
            'id' => $asset->id,
            'tenantId' => $asset->tenantId,
            'ciNumber' => $asset->ciNumber,
            'name' => $asset->name,
            'type' => $asset->type,
            'description' => $asset->description,
            'lifecycleStatus' => $asset->lifecycleStatus,
            'criticality' => $asset->criticality,
            'environment' => $asset->environment,
            'ownerId' => $asset->ownerId,
            'ownerName' => $owner?->name,
            'ownerEmail' => $owner?->email,
            'supportGroupId' => $asset->supportGroupId,
            'supportGroupName' => $group?->name,
            'location' => $asset->location,
            'country' => $asset->country,
            'serviceHours' => $asset->serviceHours,
            'availabilityTarget' => $asset->availabilityTarget,
            'vendor' => $asset->vendor,
            'version' => $asset->version,
            'licenseType' => $asset->licenseType,
            'licenseCount' => $asset->licenseCount,
            'licenseExpiry' => $asset->licenseExpiry,
            'hostname' => $asset->hostname,
            'ipAddress' => $asset->ipAddress,
            'operatingSystem' => $asset->operatingSystem,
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
            'canEdit' => $canManage,
            'canDecommission' => $canDecommission,
            'canReactivate' => $canReactivate,
            'access' => $access,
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
        $decommissioned = $asset->isDecommissioned();
        return [
            'id' => $asset->id,
            'ciNumber' => $asset->ciNumber,
            'name' => $asset->name,
            'type' => $asset->type,
            'lifecycleStatus' => $asset->lifecycleStatus,
            'active' => !$decommissioned,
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
            'lifecycleStatus' => $asset->lifecycleStatus,
            'criticality' => $asset->criticality,
            'isDecommissioned' => $asset->isDecommissioned(),
        ];
    }
}
