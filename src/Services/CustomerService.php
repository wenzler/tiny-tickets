<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\CustomerContactRepositoryInterface;
use TinyTickets\Contracts\CustomerOrganisationRepositoryInterface;
use TinyTickets\Contracts\CustomerSiteRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Dto\CustomerSiteDTO;
use TinyTickets\Dto\TenantDirectoryDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Customer organisations, contacts, sites and contracts/entitlements.
 * Also owns lazy LDAP-backed contact/organisation linking: directory users
 * become contacts only when they log in or an agent selects/logs a request for
 * them, never by bulk-importing the whole directory tree.
 */
final class CustomerService
{
    public function __construct(
        private readonly CustomerOrganisationRepositoryInterface $organisations,
        private readonly CustomerContactRepositoryInterface $contacts,
        private readonly CustomerSiteRepositoryInterface $sites,
        private readonly ContractRepositoryInterface $contracts,
        private readonly UserRepositoryInterface $users,
        private readonly AssetRepositoryInterface $assets,
        private readonly ItsmConfig $config,
        private readonly ?DataListService $dataLists = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?FieldAccessService $fields = null,
    ) {
    }

    public function allows(AuthContextDTO $ctx, string $objectType, string $operation, mixed $object = null): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, $objectType, $operation, $object);
        }
        $permissions = match ($operation) {
            'read' => $objectType === 'contract'
                ? ['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view']
                : ['app:tiny_tickets:customers.view'],
            'create', 'update' => $objectType === 'contract'
                ? ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:contracts.manage']
                : ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:customers.manage'],
            'provider_read' => $objectType === 'contract'
                ? ['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read']
                : ['app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read'],
            'provider_transfer' => [
                'app:tiny_tickets:data.manage',
                'app:tiny_tickets:data.approve',
                'app:tiny_tickets:customers.manage',
                'app:tiny_tickets:customers.sale_sail.transfer',
            ],
            'reference' => $objectType === 'contract'
                ? ['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view']
                : ['app:tiny_tickets:customers.view', 'app:tiny_tickets:contracts.view', 'app:tiny_tickets:tickets.update', 'app:tiny_tickets:service_requests.manage', 'app:tiny_tickets:assets.manage'],
            default => [],
        };
        return $ctx->canAny($permissions);
    }

    /** @return array<string, bool> */
    public function organisationAccess(AuthContextDTO $ctx, CustomerOrganisationDTO $org): array
    {
        return $this->accessMap($ctx, 'customer_organisation', CustomerPolicies::organisationObject($org));
    }

    /** @return array<string, bool> */
    public function contactAccess(AuthContextDTO $ctx, CustomerContactDTO $contact): array
    {
        return $this->accessMap($ctx, 'customer_contact', CustomerPolicies::contactObject($contact));
    }

    /** @return array<string, bool> */
    public function siteAccess(AuthContextDTO $ctx, CustomerSiteDTO $site): array
    {
        return $this->accessMap($ctx, 'customer_site', CustomerPolicies::siteObject($site));
    }

    /** @return array<string, bool> */
    public function contractAccess(AuthContextDTO $ctx, ContractDTO $contract): array
    {
        return $this->accessMap($ctx, 'contract', CustomerPolicies::contractObject($contract));
    }

    /** @return array<string, bool> */
    private function accessMap(AuthContextDTO $ctx, string $type, array $object): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, $type, $object, CustomerPolicies::ACCESS_OPERATIONS);
        }
        $out = [];
        foreach (CustomerPolicies::ACCESS_OPERATIONS as $operation) {
            $out[$operation] = $this->allows($ctx, $type, $operation, $object);
        }
        return $out;
    }

    /** @return CustomerOrganisationDTO[] */
    public function organisations(string $tenantId, bool $activeOnly = false): array
    {
        return array_values(array_filter(
            $this->organisations->forTenant($tenantId),
            static fn (CustomerOrganisationDTO $o): bool => !$activeOnly || $o->status === 'active'
        ));
    }

    /** @return CustomerContactDTO[] */
    public function contacts(string $tenantId, bool $activeOnly = false): array
    {
        return array_values(array_filter(
            $this->contacts->forTenant($tenantId),
            static fn (CustomerContactDTO $c): bool => !$activeOnly || $c->active
        ));
    }

    /** @return CustomerSiteDTO[] */
    public function sites(string $tenantId, bool $activeOnly = false): array
    {
        return array_values(array_filter(
            $this->sites->forTenant($tenantId),
            static fn (CustomerSiteDTO $s): bool => !$activeOnly || $s->active
        ));
    }

    /** @return ContractDTO[] */
    public function allContracts(string $tenantId): array
    {
        return $this->contracts->forTenant($tenantId);
    }

    /** @return ContractDTO[] */
    public function contracts(string $tenantId, bool $activeOnly = false): array
    {
        return array_values(array_filter(
            $this->contracts->forTenant($tenantId),
            static fn (ContractDTO $c): bool => !$activeOnly || $c->status === 'active'
        ));
    }

    public function findOrganisation(string $tenantId, string $id): ?CustomerOrganisationDTO
    {
        return $this->organisations->find($tenantId, $id);
    }

    public function findContact(string $tenantId, string $id): ?CustomerContactDTO
    {
        return $this->contacts->find($tenantId, $id);
    }

    public function findSite(string $tenantId, string $id): ?CustomerSiteDTO
    {
        return $this->sites->find($tenantId, $id);
    }

    public function findContract(string $tenantId, string $id): ?ContractDTO
    {
        return $this->contracts->find($tenantId, $id);
    }

    /** @return array<int, array<string, mixed>> */
    public function organisationsApi(AuthContextDTO $ctx): array
    {
        $this->requireCustomersView($ctx);
        $users = $this->userNames($ctx->tenant->id);
        $counts = ['contacts' => [], 'sites' => [], 'contracts' => []];
        foreach ($this->contacts($ctx->tenant->id) as $c) {
            $counts['contacts'][$c->organisationId] = ($counts['contacts'][$c->organisationId] ?? 0) + 1;
        }
        foreach ($this->sites($ctx->tenant->id) as $s) {
            $counts['sites'][$s->organisationId] = ($counts['sites'][$s->organisationId] ?? 0) + 1;
        }
        foreach ($this->contracts($ctx->tenant->id) as $c) {
            $counts['contracts'][$c->organisationId] = ($counts['contracts'][$c->organisationId] ?? 0) + 1;
        }
        return array_map(function (CustomerOrganisationDTO $o) use ($ctx, $users, $counts): array {
            $data = $o->toArray();
            $data['accountManagerName'] = $o->accountManagerId !== null ? ($users[$o->accountManagerId] ?? null) : null;
            $data['contactCount'] = $counts['contacts'][$o->id] ?? 0;
            $data['siteCount'] = $counts['sites'][$o->id] ?? 0;
            $data['contractCount'] = $counts['contracts'][$o->id] ?? 0;
            $data['access'] = $this->organisationAccess($ctx, $o);
            return $data;
        }, $this->organisations($ctx->tenant->id));
    }

    /** @return array<int, array<string, mixed>> */
    public function contactsApi(AuthContextDTO $ctx): array
    {
        $this->requireCustomersView($ctx);
        $orgs = $this->organisationNames($ctx->tenant->id);
        $users = $this->userNames($ctx->tenant->id);
        return array_map(function (CustomerContactDTO $c) use ($ctx, $orgs, $users): array {
            $data = $c->toArray();
            $data['organisationName'] = $orgs[$c->organisationId] ?? null;
            $data['userName'] = $c->userId !== null ? ($users[$c->userId] ?? null) : null;
            $data['access'] = $this->contactAccess($ctx, $c);
            return $data;
        }, $this->contacts($ctx->tenant->id));
    }

    /** @return array<int, array<string, mixed>> */
    public function sitesApi(AuthContextDTO $ctx): array
    {
        $this->requireCustomersView($ctx);
        $orgs = $this->organisationNames($ctx->tenant->id);
        return array_map(function (CustomerSiteDTO $s) use ($ctx, $orgs): array {
            $data = $s->toArray();
            $data['organisationName'] = $orgs[$s->organisationId] ?? null;
            $data['access'] = $this->siteAccess($ctx, $s);
            return $data;
        }, $this->sites($ctx->tenant->id));
    }

    /** @return array<int, array<string, mixed>> */
    public function contractsApi(AuthContextDTO $ctx): array
    {
        $this->requireContractsView($ctx);
        $orgs = $this->organisationNames($ctx->tenant->id);
        $users = $this->userNames($ctx->tenant->id);
        $assets = [];
        foreach ($this->assets->forTenant($ctx->tenant->id) as $asset) {
            $assets[$asset->id] = ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name];
        }
        return array_map(function (ContractDTO $c) use ($ctx, $orgs, $users, $assets): array {
            $data = $c->toArray();
            $data['organisationName'] = $orgs[$c->organisationId] ?? null;
            $data['ownerName'] = $c->ownerId !== null ? ($users[$c->ownerId] ?? null) : null;
            $data['coveredAssets'] = array_values(array_filter(array_map(static fn (string $id): ?array => $assets[$id] ?? null, $c->coveredAssetIds)));
            $data['coveredAssetCount'] = count($data['coveredAssets']);
            $data['access'] = $this->contractAccess($ctx, $c);
            if ($this->fields !== null) {
                $data['fieldAccess'] = $this->fields->accessMap($ctx);
                $data = $this->fields->redact($data, $ctx, 'contractTerms', ['serviceHours', 'availabilityTarget', 'incidentResponseMinutes', 'incidentResolutionMinutes', 'notes']);
            }
            return $data;
        }, $this->contracts($ctx->tenant->id));
    }

    public function createOrganisation(AuthContextDTO $ctx, array $input): CustomerOrganisationDTO
    {
        $this->requireCustomersManage($ctx);
        return $this->persistNewOrganisation($ctx, $input, 'manual');
    }

    /**
     * Provider-safe creation used by the Sale Sail transfer boundary. The caller
     * must hold either the narrow provider permission or normal customer
     * management rights; no general Tiny Tickets Customers UI access is granted.
     */
    public function createProviderOrganisation(AuthContextDTO $ctx, array $input): CustomerOrganisationDTO
    {
        $this->requireProviderTransfer($ctx);
        return $this->persistNewOrganisation($ctx, $input, 'sale_sail');
    }

    private function persistNewOrganisation(AuthContextDTO $ctx, array $input, string $source): CustomerOrganisationDTO
    {
        $errors = [];
        $clean = $this->validateOrganisation($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $org = new CustomerOrganisationDTO(
            id: Ids::new('org'),
            tenantId: $ctx->tenant->id,
            name: $clean['name'],
            code: $clean['code'],
            status: $clean['status'],
            accountManagerId: $clean['accountManagerId'],
            description: $clean['description'],
            directoryId: null,
            directoryScope: null,
            source: $source,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->organisations->save($org);
        return $org;
    }

    public function updateOrganisation(AuthContextDTO $ctx, string $id, array $input): CustomerOrganisationDTO
    {
        $this->requireCustomersManage($ctx);
        $existing = $this->organisations->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Customer organisation not found.', 'customer_organisation_not_found');
        }
        $raw = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateOrganisation($ctx, $raw, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $org = new CustomerOrganisationDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            name: $clean['name'],
            code: $clean['code'],
            status: $clean['status'],
            accountManagerId: $clean['accountManagerId'],
            description: $clean['description'],
            directoryId: $existing->directoryId,
            directoryScope: $existing->directoryScope,
            source: $existing->source,
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        $this->organisations->save($org);
        return $org;
    }

    public function createContact(AuthContextDTO $ctx, array $input): CustomerContactDTO
    {
        $this->requireCustomersManage($ctx);
        return $this->persistNewContact($ctx, $input, 'manual');
    }

    public function createProviderContact(AuthContextDTO $ctx, array $input): CustomerContactDTO
    {
        $this->requireProviderTransfer($ctx, 'customer_contact');
        return $this->persistNewContact($ctx, $input, 'sale_sail');
    }

    private function persistNewContact(AuthContextDTO $ctx, array $input, string $source): CustomerContactDTO
    {
        $errors = [];
        $clean = $this->validateContact($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $contact = new CustomerContactDTO(
            id: Ids::new('ctc'),
            tenantId: $ctx->tenant->id,
            organisationId: $clean['organisationId'],
            userId: $clean['userId'],
            name: $clean['name'],
            email: $clean['email'],
            phone: $clean['phone'],
            jobTitle: $clean['jobTitle'],
            location: $clean['location'],
            preferredContactMethod: $clean['preferredContactMethod'],
            vip: $clean['vip'],
            active: $clean['active'],
            source: $source,
            externalId: null,
            notes: $clean['notes'],
            createdAt: $now,
            updatedAt: $now,
        );
        $this->contacts->save($contact);
        return $contact;
    }

    public function updateContact(AuthContextDTO $ctx, string $id, array $input): CustomerContactDTO
    {
        $this->requireCustomersManage($ctx);
        $existing = $this->contacts->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Customer contact not found.', 'customer_contact_not_found');
        }
        $errors = [];
        $clean = $this->validateContact($ctx, array_merge($existing->toArray(), $input), $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $contact = new CustomerContactDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            organisationId: $clean['organisationId'],
            userId: $clean['userId'],
            name: $clean['name'],
            email: $clean['email'],
            phone: $clean['phone'],
            jobTitle: $clean['jobTitle'],
            location: $clean['location'],
            preferredContactMethod: $clean['preferredContactMethod'],
            vip: $clean['vip'],
            active: $clean['active'],
            source: $existing->source,
            externalId: $existing->externalId,
            notes: $clean['notes'],
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        $this->contacts->save($contact);
        return $contact;
    }

    public function createSite(AuthContextDTO $ctx, array $input): CustomerSiteDTO
    {
        $this->requireCustomersManage($ctx);
        $errors = [];
        $clean = $this->validateSite($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $site = new CustomerSiteDTO(
            id: Ids::new('site'),
            tenantId: $ctx->tenant->id,
            organisationId: $clean['organisationId'],
            name: $clean['name'],
            country: $clean['country'],
            location: $clean['location'],
            address: $clean['address'],
            timezone: $clean['timezone'],
            serviceHours: $clean['serviceHours'],
            active: $clean['active'],
            createdAt: $now,
            updatedAt: $now,
        );
        $this->sites->save($site);
        return $site;
    }

    public function updateSite(AuthContextDTO $ctx, string $id, array $input): CustomerSiteDTO
    {
        $this->requireCustomersManage($ctx);
        $existing = $this->sites->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Customer site not found.', 'customer_site_not_found');
        }
        $errors = [];
        $clean = $this->validateSite($ctx, array_merge($existing->toArray(), $input), $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $site = new CustomerSiteDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            organisationId: $clean['organisationId'],
            name: $clean['name'],
            country: $clean['country'],
            location: $clean['location'],
            address: $clean['address'],
            timezone: $clean['timezone'],
            serviceHours: $clean['serviceHours'],
            active: $clean['active'],
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        $this->sites->save($site);
        return $site;
    }

    public function createContract(AuthContextDTO $ctx, array $input): ContractDTO
    {
        $this->requireContractsManage($ctx);
        $this->fields?->assertCanWrite($ctx, 'contractTerms');
        return $this->persistNewContract($ctx, $input);
    }

    public function createProviderContract(AuthContextDTO $ctx, array $input): ContractDTO
    {
        $this->requireProviderTransfer($ctx, 'contract');
        return $this->persistNewContract($ctx, $input);
    }

    private function persistNewContract(AuthContextDTO $ctx, array $input): ContractDTO
    {
        $errors = [];
        $clean = $this->validateContract($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $contract = new ContractDTO(
            id: Ids::new('ctr'),
            tenantId: $ctx->tenant->id,
            organisationId: $clean['organisationId'],
            name: $clean['name'],
            reference: $clean['reference'],
            status: $clean['status'],
            startDate: $clean['startDate'],
            endDate: $clean['endDate'],
            serviceHours: $clean['serviceHours'],
            availabilityTarget: $clean['availabilityTarget'],
            incidentResponseMinutes: $clean['incidentResponseMinutes'],
            incidentResolutionMinutes: $clean['incidentResolutionMinutes'],
            coveredAssetIds: $clean['coveredAssetIds'],
            ownerId: $clean['ownerId'],
            notes: $clean['notes'],
            createdAt: $now,
            updatedAt: $now,
        );
        $this->contracts->save($contract);
        return $contract;
    }

    /** Remove records just created by an incomplete provider transfer (compensation). */
    public function deleteProviderContact(AuthContextDTO $ctx, string $id): void
    {
        $this->requireProviderTransfer($ctx, 'customer_contact');
        $this->contacts->delete($ctx->tenant->id, $id);
    }

    public function deleteProviderContract(AuthContextDTO $ctx, string $id): void
    {
        $this->requireProviderTransfer($ctx, 'contract');
        $this->contracts->delete($ctx->tenant->id, $id);
    }

    public function deleteProviderOrganisation(AuthContextDTO $ctx, string $id): void
    {
        $this->requireProviderTransfer($ctx, 'customer_organisation');
        $this->organisations->delete($ctx->tenant->id, $id);
    }

    public function updateContract(AuthContextDTO $ctx, string $id, array $input): ContractDTO
    {
        $this->requireContractsManage($ctx);
        $this->fields?->assertCanWrite($ctx, 'contractTerms');
        $existing = $this->contracts->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Contract not found.', 'contract_not_found');
        }
        $errors = [];
        $clean = $this->validateContract($ctx, array_merge($existing->toArray(), $input), $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $contract = new ContractDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            organisationId: $clean['organisationId'],
            name: $clean['name'],
            reference: $clean['reference'],
            status: $clean['status'],
            startDate: $clean['startDate'],
            endDate: $clean['endDate'],
            serviceHours: $clean['serviceHours'],
            availabilityTarget: $clean['availabilityTarget'],
            incidentResponseMinutes: $clean['incidentResponseMinutes'],
            incidentResolutionMinutes: $clean['incidentResolutionMinutes'],
            coveredAssetIds: $clean['coveredAssetIds'],
            ownerId: $clean['ownerId'],
            notes: $clean['notes'],
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        $this->contracts->save($contract);
        return $contract;
    }

    /**
     * Resolve active contracts applicable to an organisation and optional CIs.
     *
     * @param string[] $assetIds
     * @return ContractDTO[]
     */
    public function applicableContracts(string $tenantId, string $organisationId, array $assetIds = [], ?string $onDate = null): array
    {
        $onDate = $onDate ?? Dates::day(Dates::now());
        $out = [];
        foreach ($this->contracts($tenantId) as $contract) {
            if ($contract->status !== 'active' || $contract->organisationId !== $organisationId) {
                continue;
            }
            if ($contract->startDate !== null && $contract->startDate > $onDate) {
                continue;
            }
            if ($contract->endDate !== null && $contract->endDate < $onDate) {
                continue;
            }
            if ($contract->coveredAssetIds !== [] && $assetIds !== [] && array_intersect($contract->coveredAssetIds, $assetIds) === []) {
                continue;
            }
            if ($contract->coveredAssetIds !== [] && $assetIds === []) {
                continue;
            }
            $out[] = $contract;
        }
        usort($out, static fn (ContractDTO $a, ContractDTO $b): int => strcmp($a->id, $b->id));
        return $out;
    }

    /**
     * Validate and normalise optional customer/contract links for a ticket-like
     * record. Derives the organisation from contact/site/contract when omitted
     * and auto-selects an applicable active contract for the organisation/CIs.
     *
     * @param array<string, mixed> $input
     * @param string[] $assetIds
     * @return array{values:array<string,?string>,contract:?ContractDTO,override:array{responseMinutes:?int,resolutionMinutes:?int}}
     */
    public function resolveLinks(AuthContextDTO $ctx, array $input, array $assetIds = [], ?string $currentOrgId = null, ?string $currentContactId = null, ?string $currentSiteId = null, ?string $currentContractId = null): array
    {
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $pick = static function (string $key, ?string $fallback) use ($input): ?string {
            if (array_key_exists($key, $input)) {
                $value = $input[$key];
                if ($value === null) {
                    return null;
                }
                if (is_string($value)) {
                    $value = trim($value);
                    return $value !== '' ? $value : null;
                }
                return null;
            }
            return $fallback;
        };
        $orgId = $pick('customerOrganisationId', $currentOrgId);
        $contactId = $pick('customerContactId', $currentContactId);
        $siteId = $pick('siteId', $currentSiteId);
        $contractId = $pick('contractId', $currentContractId);

        $org = null;
        if ($orgId !== null) {
            $org = $this->organisations->find($tenantId, $orgId);
            if ($org === null) {
                $errors['customerOrganisationId'] = 'Select a customer organisation in this tenant.';
            }
        }
        $contact = null;
        if ($contactId !== null) {
            $contact = $this->contacts->find($tenantId, $contactId);
            if ($contact === null) {
                $errors['customerContactId'] = 'Select a customer contact in this tenant.';
            } elseif ($org !== null && $contact->organisationId !== $org->id) {
                $errors['customerContactId'] = 'The selected contact does not belong to the selected customer organisation.';
            } elseif ($org === null) {
                $orgId = $contact->organisationId;
                $org = $this->organisations->find($tenantId, $orgId);
            }
        }
        $site = null;
        if ($siteId !== null) {
            $site = $this->sites->find($tenantId, $siteId);
            if ($site === null) {
                $errors['siteId'] = 'Select a customer site in this tenant.';
            } elseif ($org !== null && $site->organisationId !== $org->id) {
                $errors['siteId'] = 'The selected site does not belong to the selected customer organisation.';
            } elseif ($org === null) {
                $orgId = $site->organisationId;
                $org = $this->organisations->find($tenantId, $orgId);
            }
        }
        $contract = null;
        if ($contractId !== null) {
            $contract = $this->contracts->find($tenantId, $contractId);
            if ($contract === null) {
                $errors['contractId'] = 'Select a contract in this tenant.';
            } elseif ($org !== null && $contract->organisationId !== $org->id) {
                $errors['contractId'] = 'The selected contract does not belong to the selected customer organisation.';
            } elseif ($org === null) {
                $orgId = $contract->organisationId;
                $org = $this->organisations->find($tenantId, $orgId);
            }
        }
        if ($orgId !== null && $org === null && !isset($errors['customerOrganisationId'])) {
            $errors['customerOrganisationId'] = 'Select a customer organisation in this tenant.';
        }
        if ($contract === null && $org !== null && !isset($errors['contractId'])) {
            $applicable = $this->applicableContracts($tenantId, $org->id, $assetIds);
            if (count($applicable) === 1) {
                $contract = $applicable[0];
                $contractId = $contract->id;
            } elseif (count($applicable) > 1) {
                // Leave contract empty rather than guessing between multiple entitlements.
                $contractId = null;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'values' => [
                'customerOrganisationId' => $orgId,
                'customerContactId' => $contactId,
                'siteId' => $siteId,
                'contractId' => $contractId,
            ],
            'contract' => $contract,
            'override' => $contract !== null ? $contract->slaOverride() : ['responseMinutes' => null, 'resolutionMinutes' => null],
        ];
    }

    /**
     * Find or create the customer organisation represented by an LDAP/AD tree
     * scope for a directory user. The organisation is keyed by company attribute
     * when configured, otherwise by directory/tenant scope.
     *
     * @param array<string, mixed> $entry normalized LDAP entry (organisation key)
     */
    public function ensureDirectoryOrganisation(TenantDTO $tenant, TenantDirectoryDTO $directory, array $entry): CustomerOrganisationDTO
    {
        $attrOrg = trim((string) ($entry['organisation'] ?? ''));
        $name = $attrOrg !== '' ? $attrOrg : ($directory->organisationName !== '' ? $directory->organisationName : $tenant->name);
        if (mb_strlen($name) < 2) {
            $name = $directory->organisationName !== '' ? $directory->organisationName : $tenant->name;
        }
        $needle = mb_strtolower($name);
        foreach ($this->organisations->forTenant($tenant->id) as $existing) {
            if (mb_strtolower($existing->name) === $needle) {
                if ($existing->source !== 'ldap' || $existing->directoryId !== $directory->id || $existing->directoryScope !== $directory->baseDn) {
                    $updated = new CustomerOrganisationDTO(
                        id: $existing->id,
                        tenantId: $existing->tenantId,
                        name: $existing->name,
                        code: $existing->code,
                        status: $existing->status,
                        accountManagerId: $existing->accountManagerId,
                        description: $existing->description,
                        directoryId: $existing->directoryId ?? $directory->id,
                        directoryScope: $existing->directoryScope ?? $directory->baseDn,
                        source: $existing->source === 'manual' ? 'manual' : 'ldap',
                        createdAt: $existing->createdAt,
                        updatedAt: Dates::now(),
                    );
                    $this->organisations->save($updated);
                    return $updated;
                }
                return $existing;
            }
        }
        $now = Dates::now();
        $org = new CustomerOrganisationDTO(
            id: Ids::new('org'),
            tenantId: $tenant->id,
            name: $name,
            code: $this->uniqueOrganisationCode($tenant->id, Input::slugify($name, '_') ?: 'org'),
            status: 'active',
            accountManagerId: null,
            description: 'Auto-discovered from LDAP/AD directory scope ' . $directory->baseDn,
            directoryId: $directory->id,
            directoryScope: $directory->baseDn,
            source: 'ldap',
            createdAt: $now,
            updatedAt: $now,
        );
        $this->organisations->save($org);
        return $org;
    }

    /**
     * Find or create the customer contact for a directory user, linked to the
     * tenant user and directory-scoped organisation.
     *
     * @param array<string, mixed> $entry
     */
    public function ensureDirectoryContact(TenantDTO $tenant, TenantDirectoryDTO $directory, array $entry, ?UserDTO $user = null): CustomerContactDTO
    {
        $org = $this->ensureDirectoryOrganisation($tenant, $directory, $entry);
        $email = strtolower(trim((string) ($entry['email'] ?? ($user?->email ?? ''))));
        if ($email === '') {
            throw HttpException::validation(['email' => 'The directory entry has no email address.']);
        }
        $existing = $this->contacts->findByEmail($tenant->id, $email);
        $name = trim((string) ($entry['name'] ?? ($user?->name ?? ''))) ?: explode('@', $email)[0];
        $title = trim((string) ($entry['title'] ?? '')) ?: ($user?->title ?? null);
        $phone = trim((string) ($entry['phone'] ?? '')) ?: ($user?->phone ?? null);
        $location = trim((string) ($entry['location'] ?? '')) ?: ($user?->location ?? null);
        $externalId = trim((string) ($entry['dn'] ?? '')) ?: ($user?->externalId ?? null);
        $now = Dates::now();
        if ($existing !== null) {
            $contact = new CustomerContactDTO(
                id: $existing->id,
                tenantId: $existing->tenantId,
                organisationId: $existing->organisationId,
                userId: $user?->id ?? $existing->userId,
                name: $name !== '' ? $name : $existing->name,
                email: $existing->email,
                phone: $phone !== null && $phone !== '' ? $phone : $existing->phone,
                jobTitle: $title !== null && $title !== '' ? $title : $existing->jobTitle,
                location: $location !== null && $location !== '' ? $location : $existing->location,
                preferredContactMethod: $existing->preferredContactMethod,
                vip: $existing->vip,
                active: $existing->active,
                source: $existing->source === 'ldap' || $existing->source === 'manual' ? $existing->source : 'ldap',
                externalId: $existing->externalId ?? $externalId,
                notes: $existing->notes,
                createdAt: $existing->createdAt,
                updatedAt: $now,
            );
            $this->contacts->save($contact);
            return $contact;
        }
        $contact = new CustomerContactDTO(
            id: Ids::new('ctc'),
            tenantId: $tenant->id,
            organisationId: $org->id,
            userId: $user?->id,
            name: $name,
            email: $email,
            phone: $phone !== null && $phone !== '' ? $phone : null,
            jobTitle: $title !== null && $title !== '' ? $title : null,
            location: $location !== null && $location !== '' ? $location : null,
            preferredContactMethod: 'email',
            vip: false,
            active: true,
            source: 'ldap',
            externalId: $externalId,
            notes: '',
            createdAt: $now,
            updatedAt: $now,
        );
        $this->contacts->save($contact);
        return $contact;
    }

    /**
     * Search customer contacts + tenant users for requester autocomplete.
     *
     * @return array<int, array<string, mixed>>
     */
    public function lookupContacts(string $tenantId, string $query, int $limit = 20): array
    {
        $q = mb_strtolower(trim($query));
        $out = [];
        foreach ($this->contacts($tenantId, true) as $contact) {
            $hay = mb_strtolower(implode(' ', [$contact->name, $contact->email, (string) $contact->jobTitle, (string) $contact->phone, (string) $contact->location]));
            if ($q !== '' && !str_contains($hay, $q)) {
                continue;
            }
            $org = $this->organisations->find($tenantId, $contact->organisationId);
            $out[] = [
                'id' => $contact->id,
                'contactId' => $contact->id,
                'userId' => $contact->userId,
                'name' => $contact->name,
                'email' => $contact->email,
                'title' => $contact->jobTitle ?? '',
                'phone' => $contact->phone,
                'location' => $contact->location,
                'organisationName' => $org?->name,
                'source' => $contact->source,
                'customerContact' => true,
            ];
            if (count($out) >= $limit) {
                return $out;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $validated */
    private function uniqueOrganisationCode(string $tenantId, string $base): string
    {
        $base = substr($base, 0, 24) ?: 'org';
        $code = $base;
        $suffix = 2;
        while ($this->organisationCodeExists($tenantId, $code)) {
            $code = substr($base, 0, 24) . '_' . $suffix++;
        }
        return $code;
    }

    private function organisationCodeExists(string $tenantId, string $code, ?string $exceptId = null): bool
    {
        foreach ($this->organisations->forTenant($tenantId) as $o) {
            if ($o->id !== $exceptId && strcasecmp($o->code, $code) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,string> */
    private function organisationNames(string $tenantId): array
    {
        $out = [];
        foreach ($this->organisations->forTenant($tenantId) as $o) {
            $out[$o->id] = $o->name;
        }
        return $out;
    }

    /** @return array<string,string> */
    private function userNames(string $tenantId): array
    {
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $out[$user->id] = $user->name;
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function validateOrganisation(AuthContextDTO $ctx, array $input, ?CustomerOrganisationDTO $existing, array &$errors): array
    {
        $name = Input::str($input, 'name', '') ?? '';
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Organisation name must be between 2 and 120 characters.';
        }
        $code = strtoupper(trim(Input::str($input, 'code', '') ?? ''));
        if ($code === '') {
            $code = strtoupper(Input::slugify($name, '_'));
        }
        if ($code !== '' && preg_match('/^[A-Z0-9][A-Z0-9_\-]{1,31}$/', $code) !== 1) {
            $errors['code'] = 'Use 2-32 letters, numbers, underscores or hyphens.';
        } elseif ($code !== '' && $this->organisationCodeExists($ctx->tenant->id, $code, $existing?->id)) {
            $errors['code'] = 'Another customer organisation already uses this code.';
        }
        $status = Input::str($input, 'status', $existing?->status ?? 'active') ?? 'active';
        if (!in_array($status, ['active', 'inactive'], true)) {
            $errors['status'] = 'Select active or inactive.';
        }
        $managerId = Input::str($input, 'accountManagerId', $existing?->accountManagerId ?? '') ?? '';
        if ($managerId !== '') {
            $manager = $this->users->findById($managerId);
            if ($manager === null || $manager->tenantId !== $ctx->tenant->id) {
                $errors['accountManagerId'] = 'Select a tenant user as account manager.';
            }
        }
        $description = trim(Input::str($input, 'description', $existing?->description ?? '') ?? '');
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        return [
            'name' => trim($name),
            'code' => $code,
            'status' => $status,
            'accountManagerId' => $managerId !== '' ? $managerId : null,
            'description' => $description,
        ];
    }

    /** @return array<string,mixed> */
    private function validateContact(AuthContextDTO $ctx, array $input, ?CustomerContactDTO $existing, array &$errors): array
    {
        $orgId = trim((string) ($input['organisationId'] ?? ''));
        if ($orgId === '' || $this->organisations->find($ctx->tenant->id, $orgId) === null) {
            $errors['organisationId'] = 'Select a customer organisation in this tenant.';
        }
        $name = trim(Input::str($input, 'name', '') ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Contact name must be between 2 and 120 characters.';
        }
        $email = strtolower(trim(Input::str($input, 'email', '') ?? ''));
        if (!Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid email address.';
        } else {
            $owner = $this->contacts->findByEmail($ctx->tenant->id, $email);
            if ($owner !== null && $owner->id !== $existing?->id) {
                $errors['email'] = 'A customer contact with this email already exists in this tenant.';
            }
        }
        $phone = trim(Input::str($input, 'phone', '') ?? '');
        if (mb_strlen($phone) > 60) {
            $errors['phone'] = 'Phone must be 60 characters or fewer.';
        }
        $jobTitle = trim(Input::str($input, 'jobTitle', '') ?? '');
        if (mb_strlen($jobTitle) > 100) {
            $errors['jobTitle'] = 'Job title must be 100 characters or fewer.';
        }
        $location = trim(Input::str($input, 'location', '') ?? '');
        if (mb_strlen($location) > 120) {
            $errors['location'] = 'Location must be 120 characters or fewer.';
        }
        $method = Input::str($input, 'preferredContactMethod', $existing?->preferredContactMethod ?? 'email') ?? 'email';
        if (!in_array($method, ['email', 'phone', 'portal'], true)) {
            $errors['preferredContactMethod'] = 'Select email, phone or portal.';
        }
        $userId = trim(Input::str($input, 'userId', $existing?->userId ?? '') ?? '');
        if ($userId !== '') {
            $user = $this->users->findById($userId);
            if ($user === null || $user->tenantId !== $ctx->tenant->id) {
                $errors['userId'] = 'Select a tenant user to link, or leave blank.';
            }
        }
        $notes = trim(Input::str($input, 'notes', $existing?->notes ?? '') ?? '');
        if (mb_strlen($notes) > 2000) {
            $errors['notes'] = 'Notes must be 2000 characters or fewer.';
        }
        return [
            'organisationId' => $orgId,
            'userId' => $userId !== '' ? $userId : null,
            'name' => $name,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'jobTitle' => $jobTitle !== '' ? $jobTitle : null,
            'location' => $location !== '' ? $location : null,
            'preferredContactMethod' => $method,
            'vip' => array_key_exists('vip', $input) ? Input::bool($input['vip'], false) : ($existing?->vip ?? false),
            'active' => array_key_exists('active', $input) ? Input::bool($input['active'], true) : ($existing?->active ?? true),
            'notes' => $notes,
        ];
    }

    /** @return array<string,mixed> */
    private function validateSite(AuthContextDTO $ctx, array $input, ?CustomerSiteDTO $existing, array &$errors): array
    {
        $orgId = trim((string) ($input['organisationId'] ?? ''));
        if ($orgId === '' || $this->organisations->find($ctx->tenant->id, $orgId) === null) {
            $errors['organisationId'] = 'Select a customer organisation in this tenant.';
        }
        $name = trim(Input::str($input, 'name', '') ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Site name must be between 2 and 120 characters.';
        }
        $timezone = trim(Input::str($input, 'timezone', '') ?? '');
        if ($timezone !== '' && !in_array($timezone, $this->config->timezones(), true)) {
            $errors['timezone'] = 'Select a supported timezone or leave blank.';
        }
        $texts = [];
        foreach (['country' => 100, 'location' => 120, 'address' => 500] as $key => $max) {
            $value = trim(Input::str($input, $key, '') ?? '');
            if (mb_strlen($value) > $max) {
                $errors[$key] = ucfirst($key) . " must be {$max} characters or fewer.";
            }
            $texts[$key] = $value !== '' ? $value : null;
        }
        $siteHours = trim(Input::str($input, 'serviceHours', '') ?? '');
        if ($siteHours !== '' && $this->dataLists !== null && !$this->dataLists->isValid($ctx->tenant->id, 'service_hours', $siteHours)) {
            $errors['serviceHours'] = 'Select a service-hours option from data management, or leave blank.';
        }
        $texts['serviceHours'] = $siteHours !== '' ? $siteHours : null;
        return [
            'organisationId' => $orgId,
            'name' => $name,
            'country' => $texts['country'],
            'location' => $texts['location'],
            'address' => $texts['address'],
            'timezone' => $timezone !== '' ? $timezone : null,
            'serviceHours' => $texts['serviceHours'],
            'active' => array_key_exists('active', $input) ? Input::bool($input['active'], true) : ($existing?->active ?? true),
        ];
    }

    /** @return array<string,mixed> */
    private function validateContract(AuthContextDTO $ctx, array $input, ?ContractDTO $existing, array &$errors): array
    {
        $orgId = trim((string) ($input['organisationId'] ?? ''));
        if ($orgId === '' || $this->organisations->find($ctx->tenant->id, $orgId) === null) {
            $errors['organisationId'] = 'Select a customer organisation in this tenant.';
        }
        $name = trim(Input::str($input, 'name', '') ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Contract name must be between 2 and 120 characters.';
        }
        $reference = trim(Input::str($input, 'reference', '') ?? '');
        if (mb_strlen($reference) < 2 || mb_strlen($reference) > 60) {
            $errors['reference'] = 'Contract reference must be between 2 and 60 characters.';
        } else {
            foreach ($this->contracts->forTenant($ctx->tenant->id) as $c) {
                if ($c->id !== $existing?->id && strcasecmp($c->reference, $reference) === 0) {
                    $errors['reference'] = 'Another contract already uses this reference.';
                    break;
                }
            }
        }
        $status = Input::str($input, 'status', $existing?->status ?? 'active') ?? 'active';
        if (!in_array($status, ['draft', 'active', 'expired', 'cancelled'], true)) {
            $errors['status'] = 'Select a valid contract status.';
        }
        $dates = [];
        foreach (['startDate' => 'start date', 'endDate' => 'end date'] as $key => $label) {
            $value = trim(Input::str($input, $key, '') ?? '');
            if ($value !== '') {
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                    $errors[$key] = 'Enter a valid ' . $label . ' (YYYY-MM-DD) or leave blank.';
                }
            }
            $dates[$key] = $value !== '' ? $value : null;
        }
        if (!isset($errors['startDate'], $errors['endDate']) && $dates['startDate'] !== null && $dates['endDate'] !== null && $dates['endDate'] < $dates['startDate']) {
            $errors['endDate'] = 'End date must be on or after the start date.';
        }
        $minutes = [];
        foreach (['incidentResponseMinutes' => 'Response SLA (minutes)', 'incidentResolutionMinutes' => 'Resolution SLA (minutes)'] as $key => $label) {
            $raw = $input[$key] ?? null;
            if ($raw === null || $raw === '') {
                $minutes[$key] = null;
                continue;
            }
            $value = Input::int($raw);
            if ($value === null || $value < 1 || $value > 525600) {
                $errors[$key] = $label . ' must be between 1 and 525600 minutes.';
                $minutes[$key] = null;
            } else {
                $minutes[$key] = $value;
            }
        }
        $covered = Input::stringList($input['coveredAssetIds'] ?? []);
        foreach ($covered as $assetId) {
            if ($this->assets->find($ctx->tenant->id, $assetId) === null) {
                $errors['coveredAssetIds'] = 'One or more selected configuration items do not exist in this tenant.';
                break;
            }
        }
        $ownerId = trim(Input::str($input, 'ownerId', '') ?? '');
        if ($ownerId !== '') {
            $owner = $this->users->findById($ownerId);
            if ($owner === null || $owner->tenantId !== $ctx->tenant->id) {
                $errors['ownerId'] = 'Select a contract owner from this tenant.';
            }
        }
        $texts = [];
        $serviceHours = trim(Input::str($input, 'serviceHours', '') ?? '');
        if ($serviceHours !== '' && $this->dataLists !== null && !$this->dataLists->isValid($ctx->tenant->id, 'service_hours', $serviceHours)) {
            $errors['serviceHours'] = 'Select a support-hours option from data management.';
        }
        $availabilityTarget = trim(Input::str($input, 'availabilityTarget', '') ?? '');
        if ($availabilityTarget !== '' && $this->dataLists !== null && !$this->dataLists->isValid($ctx->tenant->id, 'availability_targets', $availabilityTarget)) {
            $errors['availabilityTarget'] = 'Select an availability-target option from data management.';
        }
        $notes = trim(Input::str($input, 'notes', '') ?? '');
        if (mb_strlen($notes) > 3000) {
            $errors['notes'] = 'Notes must be 3000 characters or fewer.';
        }
        $texts['serviceHours'] = $serviceHours !== '' ? $serviceHours : null;
        $texts['availabilityTarget'] = $availabilityTarget !== '' ? $availabilityTarget : null;
        $texts['notes'] = $notes;
        return [
            'organisationId' => $orgId,
            'name' => $name,
            'reference' => $reference,
            'status' => $status,
            'startDate' => $dates['startDate'],
            'endDate' => $dates['endDate'],
            'serviceHours' => $texts['serviceHours'],
            'availabilityTarget' => $texts['availabilityTarget'],
            'incidentResponseMinutes' => $minutes['incidentResponseMinutes'],
            'incidentResolutionMinutes' => $minutes['incidentResolutionMinutes'],
            'coveredAssetIds' => $covered,
            'ownerId' => $ownerId !== '' ? $ownerId : null,
            'notes' => $texts['notes'] ?? '',
        ];
    }

    private function requireCustomersView(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'customer_organisation', 'read')) {
            throw HttpException::forbidden('You do not have permission to view customer records.');
        }
    }

    private function requireCustomersManage(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'customer_organisation', 'update')) {
            throw HttpException::forbidden('You do not have permission to manage customer records.');
        }
    }

    private function requireProviderTransfer(AuthContextDTO $ctx, string $type = 'customer_organisation'): void
    {
        if (!$this->allows($ctx, $type, 'provider_transfer')) {
            throw HttpException::forbidden('You do not have permission to transfer customer records.', 'sale_sail_customer_forbidden');
        }
    }

    private function requireContractsView(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'contract', 'read')) {
            throw HttpException::forbidden('You do not have permission to view contracts.');
        }
    }

    private function requireContractsManage(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'contract', 'update')) {
            throw HttpException::forbidden('You do not have permission to manage contracts.');
        }
    }
}
