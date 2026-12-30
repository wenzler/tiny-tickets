<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Curated guest OS image artifact metadata (no image binaries or credentials).
 *
 * Tenant-scoped artifacts are owned by one tenant; platform-scoped curated
 * artifacts are readable/selectable by all tenants but mutable only by platform
 * fleet administrators. Core stores metadata/references only and performs no
 * image download or build in request paths.
 */
final class SkywriterGuestImageDTO
{
    public const SCOPES = ['tenant', 'platform'];
    public const FORMATS = ['qcow2', 'raw', 'iso'];
    public const ARCHITECTURES = ['x86_64', 'aarch64'];
    public const FIRMWARES = ['bios', 'uefi'];
    public const SOURCE_TYPES = ['url', 'path', 'registry'];
    public const PROVISIONING_MODES = ['cloud_init', 'kickstart', 'preseed', 'autoinstall'];
    public const STATUSES = ['draft', 'active', 'deprecated', 'disabled'];

    /**
     * @param string[] $firmwares
     * @param string[] $provisioningModes
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $scope = 'tenant',
        public string $name = '',
        public string $description = '',
        public string $distro = '',
        public string $version = '',
        public string $release = '',
        public string $architecture = 'x86_64',
        public string $format = 'qcow2',
        public string $sourceType = 'path',
        public string $sourceLocator = '',
        public string $registryDigest = '',
        public string $checksum = '',
        public int $sizeBytes = 0,
        public array $firmwares = ['bios', 'uefi'],
        public bool $virtioDrivers = true,
        public bool $cloudInit = true,
        public bool $guestTools = true,
        public string $defaultUser = '',
        public array $provisioningModes = ['cloud_init'],
        public string $status = 'active',
        public array $metadata = [],
        public string $createdBy = '',
        public string $updatedBy = '',
        public string $createdAt = '',
        public string $updatedAt = '',
        public ?string $ownerId = null,
        public ?string $ownerTeamId = null,
        /** @var array<int,array<string,mixed>|string> */
        public array $sharedWith = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        $scope = (string) ($data['scope'] ?? 'tenant');
        if (!in_array($scope, self::SCOPES, true)) $scope = 'tenant';
        $format = strtolower(trim((string) ($data['format'] ?? 'qcow2')));
        if (!in_array($format, self::FORMATS, true)) $format = 'qcow2';
        $architecture = strtolower(trim((string) ($data['architecture'] ?? 'x86_64')));
        if (!in_array($architecture, self::ARCHITECTURES, true)) $architecture = 'x86_64';
        $sourceType = strtolower(trim((string) ($data['sourceType'] ?? 'path')));
        if (!in_array($sourceType, self::SOURCE_TYPES, true)) $sourceType = 'path';
        $status = strtolower(trim((string) ($data['status'] ?? 'active')));
        if (!in_array($status, self::STATUSES, true)) $status = 'active';
        $firmwares = [];
        foreach ((is_array($data['firmwares'] ?? null) ? $data['firmwares'] : []) as $fw) {
            $fw = strtolower(trim((string) $fw));
            if (in_array($fw, self::FIRMWARES, true) && !in_array($fw, $firmwares, true)) $firmwares[] = $fw;
        }
        if ($firmwares === []) $firmwares = ['bios', 'uefi'];
        $modes = [];
        foreach ((is_array($data['provisioningModes'] ?? null) ? $data['provisioningModes'] : []) as $mode) {
            $mode = strtolower(trim((string) $mode));
            if (in_array($mode, self::PROVISIONING_MODES, true) && !in_array($mode, $modes, true)) $modes[] = $mode;
        }
        if ($modes === []) $modes = ['cloud_init'];
        return new self(
            trim((string) ($data['id'] ?? '')),
            trim((string) ($data['tenantId'] ?? '')),
            $scope,
            trim((string) ($data['name'] ?? '')),
            trim((string) ($data['description'] ?? '')),
            strtolower(trim((string) ($data['distro'] ?? ''))),
            trim((string) ($data['version'] ?? '')),
            trim((string) ($data['release'] ?? '')),
            $architecture,
            $format,
            $sourceType,
            trim((string) ($data['sourceLocator'] ?? '')),
            trim((string) ($data['registryDigest'] ?? '')),
            trim((string) ($data['checksum'] ?? '')),
            max(0, (int) ($data['sizeBytes'] ?? 0)),
            $firmwares,
            ($data['virtioDrivers'] ?? true) !== false,
            ($data['cloudInit'] ?? true) !== false,
            ($data['guestTools'] ?? true) !== false,
            trim((string) ($data['defaultUser'] ?? '')),
            $modes,
            $status,
            is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            trim((string) ($data['createdBy'] ?? '')),
            trim((string) ($data['updatedBy'] ?? '')),
            trim((string) ($data['createdAt'] ?? '')),
            trim((string) ($data['updatedAt'] ?? '')),
            isset($data['ownerId']) && is_string($data['ownerId']) && trim((string) $data['ownerId']) !== '' ? trim((string) $data['ownerId']) : null,
            isset($data['ownerTeamId']) && is_string($data['ownerTeamId']) && trim((string) $data['ownerTeamId']) !== '' ? trim((string) $data['ownerTeamId']) : null,
            is_array($data['sharedWith'] ?? null) ? array_values($data['sharedWith']) : [],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'scope' => $this->scope,
            'name' => $this->name,
            'description' => $this->description,
            'distro' => $this->distro,
            'version' => $this->version,
            'release' => $this->release,
            'architecture' => $this->architecture,
            'format' => $this->format,
            'sourceType' => $this->sourceType,
            'sourceLocator' => $this->sourceLocator,
            'registryDigest' => $this->registryDigest,
            'checksum' => $this->checksum,
            'sizeBytes' => $this->sizeBytes,
            'firmwares' => array_values($this->firmwares),
            'virtioDrivers' => $this->virtioDrivers,
            'cloudInit' => $this->cloudInit,
            'guestTools' => $this->guestTools,
            'defaultUser' => $this->defaultUser,
            'provisioningModes' => array_values($this->provisioningModes),
            'status' => $this->status,
            'metadata' => $this->metadata,
            'createdBy' => $this->createdBy,
            'updatedBy' => $this->updatedBy,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'ownerId' => $this->ownerId,
            'ownerTeamId' => $this->ownerTeamId,
            'sharedWith' => array_values($this->sharedWith),
        ];
    }
}
