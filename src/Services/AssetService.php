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
        private readonly ?DataListService $lists = null,
        private readonly ?CustomerService $customers = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /**
     * Staff with app:tiny_tickets:assets.view see the whole register; every other user sees
     * only the configuration items they own (for the "My CIs" owner view).
     *
     * @return AssetDTO[]
     */
    public function list(AuthContextDTO $ctx): array
    {
        $all = $this->assets->forTenant($ctx->tenant->id);
        if ($this->authorization === null) {
            return $all;
        }
        return array_values(array_filter($all, fn (AssetDTO $asset): bool => $this->assetVisible($ctx, $asset)));
    }

    /**
     * Detailed view of one CI. Users without tenant-wide asset access may open
     * CIs they own, manage or are scoped to (CI / support queue).
     */
    public function get(AuthContextDTO $ctx, string $id): AssetDTO
    {
        $asset = $this->assets->find($ctx->tenant->id, $id);
        if ($asset === null || !$this->assetVisible($ctx, $asset)) {
            throw HttpException::notFound('Configuration item not found.', 'asset_not_found');
        }
        return $asset;
    }

    private function assetCan(AuthContextDTO $ctx, string $operation, AssetDTO|array $asset): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        $object = $asset instanceof AssetDTO ? AssetPolicies::assetObject($asset) : $asset;
        return $this->authorization->can($ctx, 'asset', $operation, $object);
    }

    private function assetVisible(AuthContextDTO $ctx, AssetDTO $asset): bool
    {
        if ($this->authorization === null) {
            return true;
        }
        return $this->authorization->isVisible($ctx, 'asset', AssetPolicies::assetObject($asset), 'read');
    }

    private function allows(AuthContextDTO $ctx, string $operation, AssetDTO|array|null $asset = null): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        if ($asset === null) {
            return $this->authorization->can($ctx, 'asset', $operation);
        }
        return $this->assetCan($ctx, $operation, $asset);
    }

    /** @return array<string, array{total:int, open:int}> */
    public function stats(AuthContextDTO $ctx): array
    {
        return $this->tickets->assetLinkStats($ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): AssetDTO
    {
        if (!$this->allows($ctx, 'create')) {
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
            country: $clean['country'],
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
            category: $clean['category'],
            refreshDate: $clean['refreshDate'],
            vendorSupportEndDate: $clean['vendorSupportEndDate'],
            complianceStatus: $clean['complianceStatus'],
            complianceExpiry: $clean['complianceExpiry'],
            lastVerifiedAt: $clean['lastVerifiedAt'],
            rackCapacity: $clean['rackCapacity'],
            rackCapacityU: $clean['rackCapacityU'],
            heightU: $clean['heightU'],
            rackPositionU: $clean['rackPositionU'],
            powerDrawWatts: $clean['powerDrawWatts'],
            portCount: $clean['portCount'],
            roomId: $clean['roomId'],
            rackId: $clean['rackId'],
            networkId: $clean['networkId'],
            dependsOnIds: $clean['dependsOnIds'],
            networkInterfaces: $clean['networkInterfaces'],
            customFields: $clean['customFields'],
            decommissionedAt: null,
            decommissionReason: null,
            decommissionedById: null,
            createdAt: $now,
            updatedAt: $now,
            customerOrganisationId: $clean['customerOrganisationId'],
            siteId: $clean['siteId'],
            contractId: $clean['contractId'],
        );
        $this->assets->save($asset);
        return $asset;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): AssetDTO
    {
        if (!$this->allows($ctx, 'manage_capability')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
        $existing = $this->findOrFail($ctx, $id);
        if (!$this->assetCan($ctx, 'manage', $existing)) {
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
            country: $clean['country'],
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
            category: $clean['category'],
            refreshDate: $clean['refreshDate'],
            vendorSupportEndDate: $clean['vendorSupportEndDate'],
            complianceStatus: $clean['complianceStatus'],
            complianceExpiry: $clean['complianceExpiry'],
            lastVerifiedAt: $clean['lastVerifiedAt'],
            rackCapacity: $clean['rackCapacity'],
            rackCapacityU: $clean['rackCapacityU'],
            heightU: $clean['heightU'],
            rackPositionU: $clean['rackPositionU'],
            powerDrawWatts: $clean['powerDrawWatts'],
            portCount: $clean['portCount'],
            roomId: $clean['roomId'],
            rackId: $clean['rackId'],
            networkId: $clean['networkId'],
            dependsOnIds: $clean['dependsOnIds'],
            networkInterfaces: $clean['networkInterfaces'],
            customFields: $clean['customFields'],
            decommissionedAt: null,
            decommissionReason: null,
            decommissionedById: null,
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
            customerOrganisationId: $clean['customerOrganisationId'],
            siteId: $clean['siteId'],
            contractId: $clean['contractId'],
        );
        $this->assets->save($asset);
        return $asset;
    }

    public function decommission(AuthContextDTO $ctx, string $id, array $input): AssetDTO
    {
        if (!$this->allows($ctx, 'manage_asset_capability')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
        $existing = $this->findOrFail($ctx, $id);
        if (!$this->assetCan($ctx, 'manage_asset', $existing)) {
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
        if (!$this->allows($ctx, 'manage_asset_capability')) {
            throw HttpException::forbidden('You do not have permission to manage configuration items.');
        }
        $existing = $this->findOrFail($ctx, $id);
        if (!$this->assetCan($ctx, 'manage_asset', $existing)) {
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
            if (!in_array($rawType, ['server', 'switch', 'network'], true)) {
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
            if ($rawType !== 'room') {
                $raw['rackCapacity'] = null;
                $raw['country'] = null;
            }
            if ($rawType !== 'rack') {
                $raw['rackCapacityU'] = null;
                $raw['roomId'] = null;
            }
            if (!in_array($rawType, ['server', 'switch'], true)) {
                $raw['rackId'] = null;
                $raw['heightU'] = null;
                $raw['rackPositionU'] = null;
                $raw['powerDrawWatts'] = null;
                $raw['portCount'] = null;
            }
            if (!in_array($rawType, ['server', 'switch', 'network'], true)) {
                $raw['networkId'] = null;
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
        $environmentValid = $this->lists !== null
            ? $this->lists->isValid($tenantId, DataListService::ENVIRONMENTS, $environment)
            : in_array($environment, $this->config->environmentIds(), true);
        if (!$environmentValid && !($existing !== null && $existing->environment === $environment)) {
            $errors['environment'] = 'Select a valid environment.';
        }

        $description = $string('description', 'Description', 2000) ?? '';
        $location = $string('location', 'Location', 120);
        $country = $rawType === 'room' ? $string('country', 'Country', 80) : null;
        if ($country !== null && $this->lists !== null && !$this->lists->isValid($tenantId, 'asset_countries', $country) && !($existing !== null && $existing->country === $country)) {
            $errors['country'] = 'Select a valid country from the managed list.';
        }
        $serviceHours = $string('serviceHours', 'Service hours', 120);
        $availabilityTarget = $string('availabilityTarget', 'Availability target', 60);
        $vendor = $string('vendor', 'Vendor / manufacturer', 120);
        $version = $string('version', 'Version', 60);
        $hostname = $string('hostname', 'Hostname', 255);
        $operatingSystem = $string('operatingSystem', 'Operating system', 120);
        if ($this->lists !== null) {
            $listChecks = [
                'location' => ['asset_locations', $location, $existing?->location, 'Location'],
                'serviceHours' => ['service_hours', $serviceHours, $existing?->serviceHours, 'Service hours'],
                'availabilityTarget' => ['availability_targets', $availabilityTarget, $existing?->availabilityTarget, 'Availability target'],
                'vendor' => ['asset_vendors', $vendor, $existing?->vendor, 'Vendor / manufacturer'],
                'operatingSystem' => ['asset_operating_systems', $operatingSystem, $existing?->operatingSystem, 'Operating system'],
            ];
            foreach ($listChecks as $key => [$listKey, $value, $current, $label]) {
                if ($value === null || $value === '') {
                    continue;
                }
                if (!$this->lists->isValid($tenantId, $listKey, $value) && !($existing !== null && $current === $value)) {
                    $errors[$key] = sprintf('Select a valid %s from the managed list.', strtolower($label));
                }
            }
        }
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
            if ($owner === null || $owner->tenantId !== $tenantId) {
                $errors['ownerId'] = 'Select a user from this tenant.';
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

        // Customer organisation / site / contract links (optional).
        $customerOrganisationId = $string('customerOrganisationId', 'Customer organisation', 64);
        $siteId = $string('siteId', 'Customer site', 64);
        $contractId = $string('contractId', 'Contract', 64);
        if ($this->customers !== null) {
            if ($customerOrganisationId !== null && $this->customers->findOrganisation($tenantId, $customerOrganisationId) === null) {
                $errors['customerOrganisationId'] = 'Select a customer organisation in this tenant.';
            }
            if ($siteId !== null) {
                $site = $this->customers->findSite($tenantId, $siteId);
                if ($site === null) $errors['siteId'] = 'Select a customer site in this tenant.';
                elseif ($customerOrganisationId !== null && $site->organisationId !== $customerOrganisationId) $errors['siteId'] = 'The selected site does not belong to the selected customer organisation.';
                elseif ($customerOrganisationId === null) $customerOrganisationId = $site->organisationId;
            }
            if ($contractId !== null) {
                $contract = $this->customers->findContract($tenantId, $contractId);
                if ($contract === null) $errors['contractId'] = 'Select a contract in this tenant.';
                elseif ($customerOrganisationId !== null && $contract->organisationId !== $customerOrganisationId) $errors['contractId'] = 'The selected contract does not belong to the selected customer organisation.';
                elseif ($customerOrganisationId === null) $customerOrganisationId = $contract->organisationId;
            }
        } else {
            $customerOrganisationId = null; $siteId = null; $contractId = null;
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

        $category = $string('category', 'CI category', 60);
        $refreshDate = $date('refreshDate', 'Refresh date');
        $vendorSupportEndDate = $date('vendorSupportEndDate', 'Vendor support end date');
        $complianceExpiry = $date('complianceExpiry', 'Compliance expiry');
        $lastVerifiedAt = $date('lastVerifiedAt', 'Last verified date');
        $complianceStatus = $string('complianceStatus', 'Compliance status', 40);
        if ($complianceStatus !== null && !in_array($complianceStatus, $this->config->complianceStatusIds(), true)) {
            $errors['complianceStatus'] = 'Select a valid compliance status.';
        }
        $intField = function (string $key, string $label, int $min, int $max, bool $required = false) use (&$raw, &$errors): ?int {
            $value = $raw[$key] ?? null;
            if ($value === null || $value === '') {
                if ($required) $errors[$key] = $label . ' is required.';
                return null;
            }
            if (is_int($value)) $n = $value;
            elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) $n = (int) trim($value);
            else { $errors[$key] = $label . ' must be a whole number.'; return null; }
            if ($n < $min || $n > $max) { $errors[$key] = sprintf('%s must be between %d and %d.', $label, $min, $max); return null; }
            return $n;
        };
        $rackCapacity = $rawType === 'room' ? $intField('rackCapacity', 'Rack capacity', 1, 10000) : null;
        $rackCapacityU = $rawType === 'rack' ? ($intField('rackCapacityU', 'Rack capacity (U)', 1, 100) ?? 42) : null;
        $heightU = in_array($rawType, ['server', 'switch'], true) ? ($intField('heightU', 'Height (U)', 1, 100) ?? 1) : null;
        $rackPositionU = in_array($rawType, ['server', 'switch'], true) ? $intField('rackPositionU', 'Rack position (U)', 1, 100) : null;
        $powerDrawWatts = in_array($rawType, ['server', 'switch'], true) ? $intField('powerDrawWatts', 'Power draw (W)', 0, 1000000) : null;
        $portCount = $rawType === 'switch' ? $intField('portCount', 'Switch ports', 1, 4096) : null;
        $roomId = $rawType === 'rack' ? $string('roomId', 'Room', 64) : null;
        $rackId = in_array($rawType, ['server', 'switch'], true) ? $string('rackId', 'Rack', 64) : null;
        $networkId = in_array($rawType, ['server', 'switch', 'network'], true) ? $string('networkId', 'Network', 64) : null;
        $dependsOnIds = array_values(array_unique(array_filter(array_map('strval', is_array($raw['dependsOnIds'] ?? null) ? $raw['dependsOnIds'] : []), static fn($v) => $v !== '')));
        $networkInterfaces = is_array($raw['networkInterfaces'] ?? null) ? $raw['networkInterfaces'] : [];
        $customFields = is_array($raw['customFields'] ?? null) ? $raw['customFields'] : [];
        $allAssets = $this->assets->forTenant($tenantId);
        $assetById = [];
        foreach ($allAssets as $a) $assetById[$a->id] = $a;
        if ($roomId !== null) {
            $room = $assetById[$roomId] ?? null;
            if ($room === null || $room->type !== 'room') $errors['roomId'] = 'Select an existing data centre room CI.';
            elseif ($room->rackCapacity !== null && $room->id !== $existing?->id) {
                $count = 0; foreach ($allAssets as $a) { if ($a->type === 'rack' && $a->roomId === $room->id && $a->id !== $existing?->id && !$a->isDecommissioned()) $count++; }
                if ($count >= $room->rackCapacity) $errors['roomId'] = 'The selected room has reached its rack capacity.';
            }
        }
        $rack = null;
        if ($rackId !== null) {
            $rack = $assetById[$rackId] ?? null;
            if ($rack === null || $rack->type !== 'rack') $errors['rackId'] = 'Select an existing rack CI.';
            elseif ($rack->isDecommissioned()) $errors['rackId'] = 'Cannot place a CI in a decommissioned rack.';
        }
        if ($networkId !== null) {
            $net = $assetById[$networkId] ?? null;
            if ($net === null || $net->type !== 'network') $errors['networkId'] = 'Select an existing network CI.';
        }
        if ($rack !== null && !isset($errors['rackId']) && $heightU !== null && $rackPositionU !== null) {
            $capacity = $rack->rackCapacityU ?? 42;
            if ($rackPositionU + $heightU - 1 > $capacity) {
                $errors['rackPositionU'] = sprintf('This CI does not fit in the rack (rack capacity %dU).', $capacity);
            } else {
                foreach ($allAssets as $other) {
                    if ($other->id === $existing?->id || $other->isDecommissioned()) continue;
                    if (!in_array($other->type, ['server', 'switch'], true) || $other->rackId !== $rack->id) continue;
                    $oStart = $other->rackPositionU ?? 1; $oEnd = $oStart + ($other->heightU ?? 1) - 1;
                    $nStart = $rackPositionU; $nEnd = $rackPositionU + $heightU - 1;
                    if ($nStart <= $oEnd && $oStart <= $nEnd) { $errors['rackPositionU'] = sprintf('Slot overlaps with %s (%s).', $other->ciNumber, $other->name); break; }
                }
            }
        }
        foreach ($dependsOnIds as $depId) {
            if ($depId === ($existing?->id ?? '')) { $errors['dependsOnIds'] = 'A CI cannot depend on itself.'; break; }
            if (!isset($assetById[$depId])) { $errors['dependsOnIds'] = 'One or more dependency CIs do not exist in this tenant.'; break; }
        }
        if (count($networkInterfaces) > 64) $errors['networkInterfaces'] = 'At most 64 network interfaces are supported.';
        foreach ($networkInterfaces as $iface) {
            if (isset($iface['connectedSwitchId']) && is_string($iface['connectedSwitchId']) && $iface['connectedSwitchId'] !== '') {
                $sw = $assetById[$iface['connectedSwitchId']] ?? null;
                if ($sw === null || $sw->type !== 'switch') { $errors['networkInterfaces'] = 'A network interface references a switch CI that does not exist.'; break; }
            }
        }
        if (count($customFields) > 50) $errors['customFields'] = 'At most 50 custom fields are supported.';
        foreach ($customFields as $k => $v) {
            if (!is_string($k) || trim($k) === '' || mb_strlen($k) > 60) { $errors['customFields'] = 'Custom field keys must be non-empty strings of at most 60 characters.'; break; }
            if ($k === 'skywriter' && is_array($v)) {
                // Reserved Skywriter provenance/placement projection namespace:
                // a bounded, flat, metadata-only object updated by correlation.
                if (array_is_list($v) && $v !== []) { $errors['customFields'] = 'Skywriter integration metadata must be an object.'; break; }
                if (count($v) > 40) { $errors['customFields'] = 'Skywriter integration metadata accepts at most 40 fields.'; break; }
                foreach ($v as $skyKey => $skyValue) {
                    if (!is_string($skyKey) || trim($skyKey) === '' || mb_strlen($skyKey) > 60) { $errors['customFields'] = 'Skywriter integration metadata keys must be non-empty strings of at most 60 characters.'; break 2; }
                    if (preg_match('/(secret|password|passwd|private_?key|passphrase|credential|token)/i', $skyKey) === 1) { $errors['customFields'] = 'Secret values are not accepted in Skywriter integration metadata.'; break 2; }
                    if (!is_scalar($skyValue) && $skyValue !== null) { $errors['customFields'] = 'Skywriter integration metadata values must be text, numbers, booleans or null.'; break 2; }
                    if (is_string($skyValue) && mb_strlen($skyValue) > 500) { $errors['customFields'] = 'Skywriter integration metadata values must be 500 characters or fewer.'; break 2; }
                }
                continue;
            }
            if (!is_scalar($v) && $v !== null) { $errors['customFields'] = 'Custom field values must be text, numbers or booleans.'; break; }
            if (mb_strlen((string)$v) > 500) { $errors['customFields'] = 'Custom field values must be 500 characters or fewer.'; break; }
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
            'country' => $country,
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
            'category' => $category,
            'refreshDate' => $refreshDate,
            'vendorSupportEndDate' => $vendorSupportEndDate,
            'complianceStatus' => $complianceStatus,
            'complianceExpiry' => $complianceExpiry,
            'lastVerifiedAt' => $lastVerifiedAt,
            'rackCapacity' => $rackCapacity,
            'rackCapacityU' => $rackCapacityU,
            'heightU' => $heightU,
            'rackPositionU' => $rackPositionU,
            'powerDrawWatts' => $powerDrawWatts,
            'portCount' => $portCount,
            'roomId' => $roomId,
            'rackId' => $rackId,
            'networkId' => $networkId,
            'dependsOnIds' => $dependsOnIds,
            'networkInterfaces' => $networkInterfaces,
            'customFields' => $customFields,
            'customerOrganisationId' => $customerOrganisationId,
            'siteId' => $siteId,
            'contractId' => $contractId,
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
