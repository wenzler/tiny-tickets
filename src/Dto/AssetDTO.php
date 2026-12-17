<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A configuration item (CI) in the lightweight CMDB: a service, a piece of
 * software or a server. Common fields follow ITIL-style CI attributes
 * (identity, classification, ownership, criticality, environment, lifecycle
 * dates and decommission details) with a small set of type-specific fields.
 *
 * One AssetDTO maps to one JSON document in assets.json.
 */
final class AssetDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $ciNumber,
        public string $name,
        public string $type,
        public string $description,
        public string $lifecycleStatus,
        public string $criticality,
        public string $environment,
        public ?string $ownerId,
        public ?string $supportGroupId,
        public ?string $location,
        public ?string $country,
        // Service-specific fields
        public ?string $serviceHours,
        public ?string $availabilityTarget,
        // Software / server product fields
        public ?string $vendor,
        public ?string $version,
        public ?string $licenseType,
        public ?int $licenseCount,
        public ?string $licenseExpiry,
        // Server-specific fields
        public ?string $hostname,
        public ?string $ipAddress,
        public ?string $operatingSystem,
        public ?string $model,
        public ?string $serialNumber,
        public ?string $assetTag,
        // Governance & notes (common)
        public ?string $goLiveDate,
        public ?string $endOfSupportDate,
        public ?string $reviewDate,
        public ?string $notes,
        // Extended CMDB / DCIM / compliance / custom fields
        public ?string $category,
        public ?string $refreshDate,
        public ?string $vendorSupportEndDate,
        public ?string $complianceStatus,
        public ?string $complianceExpiry,
        public ?string $lastVerifiedAt,
        public ?int $rackCapacity,
        public ?int $rackCapacityU,
        public ?int $heightU,
        public ?int $rackPositionU,
        public ?int $powerDrawWatts,
        public ?int $portCount,
        public ?string $roomId,
        public ?string $rackId,
        public ?string $networkId,
        /** @var string[] */
        public array $dependsOnIds,
        /** @var array<int, array<string, mixed>> */
        public array $networkInterfaces,
        /** @var array<string, mixed> */
        public array $customFields,
        // Decommission record
        public ?string $decommissionedAt,
        public ?string $decommissionReason,
        public ?string $decommissionedById,
        public string $createdAt,
        public string $updatedAt,
        public ?string $customerOrganisationId = null,
        public ?string $siteId = null,
        public ?string $contractId = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            ciNumber: (string) ($data['ciNumber'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            type: (string) ($data['type'] ?? 'service'),
            description: (string) ($data['description'] ?? ''),
            lifecycleStatus: (string) ($data['lifecycleStatus'] ?? 'active'),
            criticality: (string) ($data['criticality'] ?? 'medium'),
            environment: (string) ($data['environment'] ?? 'production'),
            ownerId: self::nullableString($data, 'ownerId'),
            supportGroupId: self::nullableString($data, 'supportGroupId'),
            location: self::nullableString($data, 'location'),
            country: self::nullableString($data, 'country'),
            serviceHours: self::nullableString($data, 'serviceHours'),
            availabilityTarget: self::nullableString($data, 'availabilityTarget'),
            vendor: self::nullableString($data, 'vendor'),
            version: self::nullableString($data, 'version'),
            licenseType: self::nullableString($data, 'licenseType'),
            licenseCount: isset($data['licenseCount']) && $data['licenseCount'] !== '' ? (int) $data['licenseCount'] : null,
            licenseExpiry: self::nullableString($data, 'licenseExpiry'),
            hostname: self::nullableString($data, 'hostname'),
            ipAddress: self::nullableString($data, 'ipAddress'),
            operatingSystem: self::nullableString($data, 'operatingSystem'),
            model: self::nullableString($data, 'model'),
            serialNumber: self::nullableString($data, 'serialNumber'),
            assetTag: self::nullableString($data, 'assetTag'),
            goLiveDate: self::nullableString($data, 'goLiveDate'),
            endOfSupportDate: self::nullableString($data, 'endOfSupportDate'),
            reviewDate: self::nullableString($data, 'reviewDate'),
            notes: self::nullableString($data, 'notes'),
            category: self::nullableString($data, 'category'),
            refreshDate: self::nullableString($data, 'refreshDate'),
            vendorSupportEndDate: self::nullableString($data, 'vendorSupportEndDate'),
            complianceStatus: self::nullableString($data, 'complianceStatus'),
            complianceExpiry: self::nullableString($data, 'complianceExpiry'),
            lastVerifiedAt: self::nullableString($data, 'lastVerifiedAt'),
            rackCapacity: isset($data['rackCapacity']) && $data['rackCapacity'] !== '' && $data['rackCapacity'] !== null ? (int) $data['rackCapacity'] : null,
            rackCapacityU: isset($data['rackCapacityU']) && $data['rackCapacityU'] !== '' && $data['rackCapacityU'] !== null ? (int) $data['rackCapacityU'] : null,
            heightU: isset($data['heightU']) && $data['heightU'] !== '' && $data['heightU'] !== null ? (int) $data['heightU'] : null,
            rackPositionU: isset($data['rackPositionU']) && $data['rackPositionU'] !== '' && $data['rackPositionU'] !== null ? (int) $data['rackPositionU'] : null,
            powerDrawWatts: isset($data['powerDrawWatts']) && $data['powerDrawWatts'] !== '' && $data['powerDrawWatts'] !== null ? (int) $data['powerDrawWatts'] : null,
            portCount: isset($data['portCount']) && $data['portCount'] !== '' && $data['portCount'] !== null ? (int) $data['portCount'] : null,
            roomId: self::nullableString($data, 'roomId'),
            rackId: self::nullableString($data, 'rackId'),
            networkId: self::nullableString($data, 'networkId'),
            dependsOnIds: self::stringList($data['dependsOnIds'] ?? []),
            networkInterfaces: is_array($data['networkInterfaces'] ?? null) ? array_values($data['networkInterfaces']) : [],
            customFields: is_array($data['customFields'] ?? null) ? $data['customFields'] : [],
            decommissionedAt: self::nullableString($data, 'decommissionedAt'),
            decommissionReason: self::nullableString($data, 'decommissionReason'),
            decommissionedById: self::nullableString($data, 'decommissionedById'),
            createdAt: (string) ($data['createdAt'] ?? ''),
            updatedAt: (string) ($data['updatedAt'] ?? ''),
            customerOrganisationId: self::nullableString($data, 'customerOrganisationId'),
            siteId: self::nullableString($data, 'siteId'),
            contractId: self::nullableString($data, 'contractId'),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'ciNumber' => $this->ciNumber,
            'name' => $this->name,
            'type' => $this->type,
            'description' => $this->description,
            'lifecycleStatus' => $this->lifecycleStatus,
            'criticality' => $this->criticality,
            'environment' => $this->environment,
            'ownerId' => $this->ownerId,
            'supportGroupId' => $this->supportGroupId,
            'location' => $this->location,
            'country' => $this->country,
            'serviceHours' => $this->serviceHours,
            'availabilityTarget' => $this->availabilityTarget,
            'vendor' => $this->vendor,
            'version' => $this->version,
            'licenseType' => $this->licenseType,
            'licenseCount' => $this->licenseCount,
            'licenseExpiry' => $this->licenseExpiry,
            'hostname' => $this->hostname,
            'ipAddress' => $this->ipAddress,
            'operatingSystem' => $this->operatingSystem,
            'model' => $this->model,
            'serialNumber' => $this->serialNumber,
            'assetTag' => $this->assetTag,
            'goLiveDate' => $this->goLiveDate,
            'endOfSupportDate' => $this->endOfSupportDate,
            'reviewDate' => $this->reviewDate,
            'notes' => $this->notes,
            'category' => $this->category,
            'refreshDate' => $this->refreshDate,
            'vendorSupportEndDate' => $this->vendorSupportEndDate,
            'complianceStatus' => $this->complianceStatus,
            'complianceExpiry' => $this->complianceExpiry,
            'lastVerifiedAt' => $this->lastVerifiedAt,
            'rackCapacity' => $this->rackCapacity,
            'rackCapacityU' => $this->rackCapacityU,
            'heightU' => $this->heightU,
            'rackPositionU' => $this->rackPositionU,
            'powerDrawWatts' => $this->powerDrawWatts,
            'portCount' => $this->portCount,
            'roomId' => $this->roomId,
            'rackId' => $this->rackId,
            'networkId' => $this->networkId,
            'dependsOnIds' => array_values($this->dependsOnIds),
            'networkInterfaces' => array_values($this->networkInterfaces),
            'customFields' => $this->customFields,
            'decommissionedAt' => $this->decommissionedAt,
            'decommissionReason' => $this->decommissionReason,
            'decommissionedById' => $this->decommissionedById,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'customerOrganisationId' => $this->customerOrganisationId,
            'siteId' => $this->siteId,
            'contractId' => $this->contractId,
        ];
    }

    public function isDecommissioned(): bool
    {
        return $this->lifecycleStatus === 'decommissioned';
    }

    private static function nullableString(array $data, string $key): ?string
    {
        return isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
    }

    /** @return string[] */
    private static function stringList(mixed $raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        foreach ($raw as $value) {
            if (is_string($value) && $value !== '' && !in_array($value, $out, true)) {
                $out[] = $value;
            }
        }
        return $out;
    }
}
