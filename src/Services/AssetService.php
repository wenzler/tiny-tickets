<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Transformers\AssetInputTransformer;

/**
 * Basic ITIL CMDB service for configuration items (services, software and
 * servers): register, update, decommission and reactivate CIs.
 *
 * Lifecycle: planned -> active <-> maintenance -> decommissioned.
 * Decommissioning is a governed action (reason required, recorded timestamp
 * and actor). It is refused while open incidents are still linked to the CI,
 * and decommissioned CIs cannot be linked to new incidents, edited or
 * decommissioned again until they are reactivated. Historical links remain.
 */
final class AssetService
{
    public function __construct(
        private readonly AssetRepositoryInterface $assets,
        private readonly SequenceRepositoryInterface $sequences,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly TicketRepositoryInterface $tickets,
        private readonly AssetInputTransformer $input,
        private readonly ItsmConfig $config,
    ) {
    }

    /**
     * Staff with assets.view see the whole register; every other user sees
     * only the configuration items they own (for the "My CIs" owner view).
     *
     * @return AssetDTO[]
     */
    public function list(AuthContextDTO $ctx): array
    {
        $all = $this->assets->forTenant($ctx->tenant->id);
        if ($ctx->tenantCan('assets.view') || $ctx->tenantCan('assets.manage') || $ctx->tenantCan('ci.updateAny')) {
            return $all;
        }
        return array_values(array_filter($all, fn (AssetDTO $asset): bool => $this->canSeeAsset($ctx, $asset)));
    }

    /**
     * Detailed view of one CI. Users without tenant-wide asset access may open
     * CIs they own, manage or are scoped to (CI / support queue).
     */
    public function get(AuthContextDTO $ctx, string $id): AssetDTO
    {
        $asset = $this->assets->find($ctx->tenant->id, $id);
        if ($asset === null || !$this->canSeeAsset($ctx, $asset)) {
            throw HttpException::notFound('Configuration item not found.', 'asset_not_found');
        }
        return $asset;
    }

    private function canSeeAsset(AuthContextDTO $ctx, AssetDTO $asset): bool
    {
        if ($ctx->tenantCan('assets.view') || $ctx->tenantCan('assets.manage') || $ctx->tenantCan('ci.updateAny')) {
            return true;
        }
        if ($asset->ownerId === $ctx->user->id) {
            return true;
        }
        $ciIds = [$asset->id];
        $queueIds = $asset->supportGroupId !== null ? [$asset->supportGroupId] : [];
        return $ctx->allowsScoped('assets.view', 'ci', $ciIds)
            || $ctx->allowsScoped('assets.manage', 'ci', $ciIds)
            || $ctx->allowsScoped('assets.view', 'queue', $queueIds)
            || $ctx->allowsScoped('assets.manage', 'queue', $queueIds);
    }

    private function canManageAsset(AuthContextDTO $ctx, AssetDTO $asset, bool $allowDiscoveryUpdate = false): bool
    {
        if ($ctx->tenantCan('assets.manage')) {
            return true;
        }
        if ($ctx->can('assets.manage')) {
            $ciIds = [$asset->id];
            $queueIds = $asset->supportGroupId !== null ? [$asset->supportGroupId] : [];
            if ($ctx->allowsScoped('assets.manage', 'ci', $ciIds) || $ctx->allowsScoped('assets.manage', 'queue', $queueIds)) {
                return true;
            }
        }
        return $allowDiscoveryUpdate && $ctx->can('ci.updateAny') && $ctx->tenantCan('ci.updateAny');
    }

    /** @return array<string, array{total:int, open:int}> */
    public function stats(AuthContextDTO $ctx): array
    {
        return $this->tickets->assetLinkStats($ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): AssetDTO
    {
        if (!$ctx->can('assets.manage') && !$ctx->can('ci.register')) {
            throw HttpException::forbidden('You do not have permission to register configuration items.');
        }
        $now = Dates::now();
        $errors = [];
        $raw = $this->input->createRaw($input);
        $clean = $this->cleanAndValidate($raw, $ctx->tenant->id, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $asset = new AssetDTO(
            id: Ids::new('ast'),
            tenantId: $ctx->tenant->id,
            ciNumber: $this->sequences->nextAssetNumber($ctx->tenant->id),
            name: $clean['name'],
            type: $clean['type'],
            description: $clean['description'],
            lifecycleStatus: $clean['lifecycleStatus'],
            criticality: $clean['criticality'],
            environment: $clean['environment'],
            ownerId: $clean['ownerId'],
            supportGroupId: $clean['supportGroupId'],
            location: $clean['location'],
            serviceHours: $clean['serviceHours'],
            availabilityTarget: $clean['availabilityTarget'],
            vendor: $clean['vendor'],
            version: $clean['version'],
            licenseType: $clean['licenseType'],
            licenseCount: $clean['licenseCount'],
            licenseExpiry: $clean['licenseExpiry'],
            hostname: $clean['hostname'],
            ipAddress: $clean['ipAddress'],
            operatingSystem: $clean['operatingSystem'],
            model: $clean['model'],
            serialNumber: $clean['serialNumber'],
            assetTag: $clean['assetTag'],
            goLiveDate: $clean['goLiveDate'],
            endOfSupportDate: $clean['endOfSupportDate'],
            reviewDate: $clean['reviewDate'],
            notes: $clean['notes'],
            decommissionedAt: null,
            decommissionReason: null,
            decommissionedById: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->assets->save($asset);
        return $asset;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): AssetDTO
    {
        if (!$ctx->can('assets.manage') && !$ctx->can('ci.updateAny')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
        $existing = $this->findOrFail($ctx, $id);
        if (!$this->canManageAsset($ctx, $existing, true)) {
            throw HttpException::forbidden('You do not have permission to manage this configuration item.');
        }
        if ($existing->isDecommissioned()) {
            throw HttpException::conflict('Reactivate this configuration item before editing it.', 'asset_decommissioned');
        }

        $changes = $this->input->patchRaw($input);
        if ($changes === []) {
            return $existing;
        }

        $errors = [];
        $raw = array_merge($existing->toArray(), $changes);
        $clean = $this->cleanAndValidate($raw, $ctx->tenant->id, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $asset = new AssetDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            ciNumber: $existing->ciNumber,
            name: $clean['name'],
            type: $clean['type'],
            description: $clean['description'],
            lifecycleStatus: $clean['lifecycleStatus'],
            criticality: $clean['criticality'],
            environment: $clean['environment'],
            ownerId: $clean['ownerId'],
            supportGroupId: $clean['supportGroupId'],
            location: $clean['location'],
            serviceHours: $clean['serviceHours'],
            availabilityTarget: $clean['availabilityTarget'],
            vendor: $clean['vendor'],
            version: $clean['version'],
            licenseType: $clean['licenseType'],
            licenseCount: $clean['licenseCount'],
            licenseExpiry: $clean['licenseExpiry'],
            hostname: $clean['hostname'],
            ipAddress: $clean['ipAddress'],
            operatingSystem: $clean['operatingSystem'],
            model: $clean['model'],
            serialNumber: $clean['serialNumber'],
            assetTag: $clean['assetTag'],
            goLiveDate: $clean['goLiveDate'],
            endOfSupportDate: $clean['endOfSupportDate'],
            reviewDate: $clean['reviewDate'],
            notes: $clean['notes'],
            decommissionedAt: null,
            decommissionReason: null,
            decommissionedById: null,
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        $this->assets->save($asset);
        return $asset;
    }

    public function decommission(AuthContextDTO $ctx, string $id, array $input): AssetDTO
    {
        if (!$ctx->can('assets.manage')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
        $existing = $this->findOrFail($ctx, $id);
        if (!$this->canManageAsset($ctx, $existing, false)) {
            throw HttpException::forbidden('You do not have permission to manage this configuration item.');
        }
        if ($existing->isDecommissioned()) {
            throw HttpException::conflict('This configuration item is already decommissioned.', 'already_decommissioned');
        }

        $reason = Input::str($input, 'reason', '') ?? '';
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw HttpException::validation([
                'reason' => 'Enter a decommission reason between 3 and 500 characters.',
            ]);
        }

        $stats = $this->tickets->assetLinkStats($ctx->tenant->id);
        $openIncidents = (int) ($stats[$existing->id]['open'] ?? 0);
        if ($openIncidents > 0) {
            throw HttpException::conflict(
                sprintf(
                    'This configuration item is linked to %d open incident%s. Resolve or close %s before decommissioning.',
                    $openIncidents,
                    $openIncidents === 1 ? '' : 's',
                    $openIncidents === 1 ? 'it' : 'them'
                ),
                'asset_in_use',
                ['openIncidents' => $openIncidents]
            );
        }

        $now = Dates::now();
        $existing->lifecycleStatus = 'decommissioned';
        $existing->decommissionedAt = $now;
        $existing->decommissionReason = $reason;
        $existing->decommissionedById = $ctx->user->id;
        $existing->updatedAt = $now;
        $this->assets->save($existing);
        return $existing;
    }

    public function reactivate(AuthContextDTO $ctx, string $id): AssetDTO
    {
        if (!$ctx->can('assets.manage')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
        $existing = $this->findOrFail($ctx, $id);
        if (!$this->canManageAsset($ctx, $existing, false)) {
            throw HttpException::forbidden('You do not have permission to manage this configuration item.');
        }
        if (!$existing->isDecommissioned()) {
            throw HttpException::conflict('This configuration item is not decommissioned.', 'asset_not_decommissioned');
        }

        $existing->lifecycleStatus = 'active';
        $existing->decommissionedAt = null;
        $existing->decommissionReason = null;
        $existing->decommissionedById = null;
        $existing->updatedAt = Dates::now();
        $this->assets->save($existing);
        return $existing;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): AssetDTO
    {
        $asset = $this->assets->find($ctx->tenant->id, $id);
        if ($asset === null) {
            throw HttpException::notFound('Configuration item not found.', 'asset_not_found');
        }
        return $asset;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->can('assets.manage')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
    }

    /**
     * Validate a raw asset array (all fields) and return clean typed values.
     *
     * @return array<string, mixed>
     */
    private function cleanAndValidate(array $raw, string $tenantId, ?AssetDTO $existing, array &$errors): array
    {
        $typeIds = $this->config->assetTypeIds();
        $rawType = is_string($raw['type'] ?? null) ? trim($raw['type']) : '';
        $hasValidType = in_array($rawType, $typeIds, true);

        // Fields that do not belong to the selected CI class are cleared, so
        // changing an asset's type never leaves stale server/software/service
        // attributes behind.
        if ($hasValidType) {
            if ($rawType !== 'service') {
                $raw['serviceHours'] = null;
                $raw['availabilityTarget'] = null;
            }
            if ($rawType !== 'software') {
                $raw['version'] = null;
                $raw['licenseType'] = null;
                $raw['licenseCount'] = null;
                $raw['licenseExpiry'] = null;
            }
            if ($rawType !== 'server') {
                $raw['hostname'] = null;
                $raw['ipAddress'] = null;
                $raw['operatingSystem'] = null;
                $raw['model'] = null;
                $raw['serialNumber'] = null;
                $raw['assetTag'] = null;
            }
            if ($rawType === 'service') {
                $raw['vendor'] = null;
            }
        }

        $string = function (string $key, string $label, int $max, bool $required = false, int $min = 0, ?string $requiredMessage = null) use (&$raw, &$errors): ?string {
            $value = $raw[$key] ?? null;
            if ($value === null) {
                if ($required) {
                    $errors[$key] = $requiredMessage ?? ($label . ' is required.');
                }
                return null;
            }
            if (!is_string($value)) {
                $errors[$key] = $label . ' must be text.';
                return null;
            }
            $value = trim($value);
            if ($value === '') {
                if ($required) {
                    $errors[$key] = $requiredMessage ?? ($label . ' is required.');
                }
                return null;
            }
            if (mb_strlen($value) < $min) {
                $errors[$key] = sprintf('%s must be at least %d characters.', $label, $min);
            } elseif (mb_strlen($value) > $max) {
                $errors[$key] = sprintf('%s must be %d characters or fewer.', $label, $max);
            }
            return $value;
        };

        $name = $string('name', 'Configuration item name', 120, true, 2, 'Enter a configuration item name.') ?? '';

        $type = $rawType;
        if (!$hasValidType) {
            $errors['type'] = 'Select a valid configuration item type.';
        }

        $lifecycle = is_string($raw['lifecycleStatus'] ?? null) ? trim($raw['lifecycleStatus']) : '';
        if ($lifecycle === 'decommissioned') {
            $errors['lifecycleStatus'] = 'Use the Decommission action to retire a configuration item.';
        } elseif (!in_array($lifecycle, $this->config->editableAssetLifecycleIds(), true)) {
            $errors['lifecycleStatus'] = 'Select a valid lifecycle status.';
        }

        $criticality = is_string($raw['criticality'] ?? null) ? trim($raw['criticality']) : '';
        if (!in_array($criticality, $this->config->criticalityIds(), true)) {
            $errors['criticality'] = 'Select a valid criticality.';
        }

        $environment = is_string($raw['environment'] ?? null) ? trim($raw['environment']) : '';
        if (!in_array($environment, $this->config->environmentIds(), true)) {
            $errors['environment'] = 'Select a valid environment.';
        }

        $description = $string('description', 'Description', 2000) ?? '';
        $location = $string('location', 'Location', 120);
        $serviceHours = $string('serviceHours', 'Service hours', 120);
        $availabilityTarget = $string('availabilityTarget', 'Availability target', 60);
        $vendor = $string('vendor', 'Vendor / manufacturer', 120);
        $version = $string('version', 'Version', 60);
        $hostname = $string('hostname', 'Hostname', 255);
        $operatingSystem = $string('operatingSystem', 'Operating system', 120);
        $model = $string('model', 'Model', 120);
        $serialNumber = $string('serial number', 'Serial number', 120);
        $assetTag = $string('assetTag', 'Asset tag', 120);
        $notes = $string('notes', 'Notes', 2000);

        // Licence type
        $licenseType = $string('licenseType', 'Licence type', 40);
        if ($licenseType !== null && !in_array($licenseType, $this->config->licenseTypeIds(), true)) {
            $errors['licenseType'] = 'Select a valid licence type.';
        }

        // Licence count
        $licenseCount = null;
        $rawCount = $raw['licenseCount'] ?? null;
        if ($rawCount !== null && $rawCount !== '') {
            if (is_int($rawCount)) {
                $licenseCount = $rawCount;
            } elseif (is_string($rawCount) && preg_match('/^-?\d+$/', trim($rawCount)) === 1) {
                $licenseCount = (int) trim($rawCount);
            } else {
                $errors['licenseCount'] = 'Enter a whole number of licences.';
            }
            if ($licenseCount !== null && ($licenseCount < 0 || $licenseCount > 1_000_000)) {
                $errors['licenseCount'] = 'Licence count must be between 0 and 1,000,000.';
            }
        }

        // Calendar dates (YYYY-MM-DD)
        $date = function (string $key, string $label) use (&$raw, &$errors): ?string {
            $value = $raw[$key] ?? null;
            if ($value === null || $value === '') {
                return null;
            }
            if (!is_string($value) || !self::isValidDate(trim($value))) {
                $errors[$key] = sprintf('%s must be a valid date (YYYY-MM-DD).', $label);
                return null;
            }
            return trim($value);
        };
        $licenseExpiry = $date('licenseExpiry', 'Licence expiry');
        $goLiveDate = $date('goLiveDate', 'Go-live date');
        $endOfSupportDate = $date('endOfSupportDate', 'End-of-support date');
        $reviewDate = $date('reviewDate', 'Review date');
        if ($goLiveDate !== null && $endOfSupportDate !== null
            && !isset($errors['goLiveDate']) && !isset($errors['endOfSupportDate'])
            && $endOfSupportDate < $goLiveDate) {
            $errors['endOfSupportDate'] = 'End-of-support date cannot be before the go-live date.';
        }

        // IP address (v4 or v6)
        $ipAddress = $string('ipAddress', 'IP address', 45);
        if ($ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            $errors['ipAddress'] = 'Enter a valid IPv4 or IPv6 address.';
        }

        // Owner: an active user in the tenant (an existing inactive owner may be kept).
        $ownerId = $string('ownerId', 'Owner', 64);
        if ($ownerId !== null) {
            $owner = $this->users->findById($ownerId);
            if ($owner === null || $owner->tenantId !== $tenantId || $owner->apiOnly || $owner->accountType === 'service') {
                $errors['ownerId'] = 'Select a person from this tenant.';
            } elseif (!$owner->active && $ownerId !== $existing?->ownerId) {
                $errors['ownerId'] = 'Select an active user.';
            }
        }

        // Support group: must exist; an existing inactive group may be kept.
        $supportGroupId = $string('supportGroupId', 'Support group', 64);
        if ($supportGroupId !== null) {
            $group = $this->groups->find($tenantId, $supportGroupId);
            if ($group === null) {
                $errors['supportGroupId'] = 'Select an existing support group.';
            } elseif (!$group->active && $supportGroupId !== $existing?->supportGroupId) {
                $errors['supportGroupId'] = 'Select an active support group.';
            }
        }

        // Asset tag must be unique within the tenant when provided.
        if ($assetTag !== null) {
            foreach ($this->assets->forTenant($tenantId) as $other) {
                if ($other->id !== $existing?->id && $other->assetTag !== null && strcasecmp($other->assetTag, $assetTag) === 0) {
                    $errors['assetTag'] = 'This asset tag is already used by another configuration item.';
                    break;
                }
            }
        }

        return [
            'name' => $name,
            'type' => $type,
            'description' => $description,
            'lifecycleStatus' => $lifecycle,
            'criticality' => $criticality,
            'environment' => $environment,
            'ownerId' => $ownerId,
            'supportGroupId' => $supportGroupId,
            'location' => $location,
            'serviceHours' => $serviceHours,
            'availabilityTarget' => $availabilityTarget,
            'vendor' => $vendor,
            'version' => $version,
            'licenseType' => $licenseType,
            'licenseCount' => $licenseCount,
            'licenseExpiry' => $licenseExpiry,
            'hostname' => $hostname,
            'ipAddress' => $ipAddress,
            'operatingSystem' => $operatingSystem,
            'model' => $model,
            'serialNumber' => $serialNumber,
            'assetTag' => $assetTag,
            'goLiveDate' => $goLiveDate,
            'endOfSupportDate' => $endOfSupportDate,
            'reviewDate' => $reviewDate,
            'notes' => $notes,
        ];
    }

    private static function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
