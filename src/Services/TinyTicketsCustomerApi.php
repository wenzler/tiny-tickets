<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Support\Input;

/**
 * Tiny Tickets provider API for the Sale Sail app (and other CRM-style
 * consumers). Every operation checks the tenant's cross-app grant for the
 * calling app, the delegated app-token scopes when present, and the acting
 * user's own Tiny Tickets permissions before returning safe projections or
 * creating transferred customer records.
 */
final class TinyTicketsCustomerApi
{
    public function __construct(
        private readonly CustomerService $customers,
        private readonly AppGrantService $grants,
    ) {
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function organisations(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['customers:read'], 'customers.organisations');
        $this->requirePermission($ctx, ['app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read'], 'You do not have permission to view customer records.');
        $search = $this->searchTerm($params);
        $contactCounts = [];
        foreach ($this->customers->contacts($ctx->tenant->id) as $contact) {
            $contactCounts[$contact->organisationId] = ($contactCounts[$contact->organisationId] ?? 0) + 1;
        }
        $contractCounts = [];
        foreach ($this->customers->contracts($ctx->tenant->id) as $contract) {
            $contractCounts[$contract->organisationId] = ($contractCounts[$contract->organisationId] ?? 0) + 1;
        }
        $items = array_map(
            fn (CustomerOrganisationDTO $o): array => $this->safeOrganisation($o, $contactCounts[$o->id] ?? 0, $contractCounts[$o->id] ?? 0),
            $this->customers->organisations($ctx->tenant->id)
        );
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (array $row): bool => str_contains(mb_strtolower($row['name'] . ' ' . $row['code']), $search)));
        }
        usort($items, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return ['items' => $items, 'total' => count($items)];
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function contacts(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['customers:read'], 'customers.contacts');
        $this->requirePermission($ctx, ['app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read'], 'You do not have permission to view customer records.');
        $search = $this->searchTerm($params);
        $orgs = $this->organisationNames($ctx->tenant->id);
        $items = array_map(fn (CustomerContactDTO $c): array => $this->safeContact($c, $orgs), $this->customers->contacts($ctx->tenant->id));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (array $row): bool => str_contains(mb_strtolower($row['name'] . ' ' . $row['email'] . ' ' . $row['organisationName']), $search)));
        }
        usort($items, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return ['items' => $items, 'total' => count($items)];
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function contracts(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['contracts:read'], 'customers.contracts');
        $this->requirePermission($ctx, ['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read'], 'You do not have permission to view contracts.');
        $search = $this->searchTerm($params);
        $orgs = $this->organisationNames($ctx->tenant->id);
        $items = array_map(fn (ContractDTO $c): array => $this->safeContract($c, $orgs), $this->customers->contracts($ctx->tenant->id));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (array $row): bool => str_contains(mb_strtolower($row['name'] . ' ' . $row['reference'] . ' ' . $row['organisationName']), $search)));
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['updatedAt'], $a['updatedAt']));
        return ['items' => $items, 'total' => count($items)];
    }

    /**
     * Create a Tiny Tickets customer organisation and contact (and optionally a
     * draft contract) from a converted Sale Sail lead.
     *
     * @param array<string, mixed> $input
     * @return array{organisation:array<string,mixed>,contact:array<string,mixed>,contract:?array<string,mixed>}
     */
    public function transfer(AuthContextDTO $ctx, string $callingApp, array $input): array
    {
        $wantsContract = trim((string) ($input['createContract'] ?? '')) !== '' || !empty($input['createContract']);
        if (is_string($input['createContract'] ?? null)) {
            $wantsContract = Input::bool($input['createContract'], false);
        }
        $transferPermissions = [
            'app:tiny_tickets:data.manage',
            'app:tiny_tickets:data.approve',
            'app:tiny_tickets:customers.manage',
            'app:tiny_tickets:customers.sale_sail.transfer',
        ];
        $this->authorize($ctx, $callingApp, $wantsContract ? ['customers:write', 'contracts:write'] : ['customers:write'], 'customers.transfer');
        $this->requirePermission($ctx, $transferPermissions, 'You do not have permission to transfer customer records.');
        if ($wantsContract) {
            $this->requirePermission($ctx, $transferPermissions, 'You do not have permission to transfer contract records.');
        }

        $companyName = trim((string) ($input['companyName'] ?? ''));
        $contactName = trim((string) ($input['contactName'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $phone = trim((string) ($input['phone'] ?? ''));
        $jobTitle = trim((string) ($input['jobTitle'] ?? ''));
        $notes = trim((string) ($input['notes'] ?? ''));
        $description = trim((string) ($input['description'] ?? 'Transferred from Sale Sail.'));
        $errors = [];
        if (mb_strlen($companyName) < 2 || mb_strlen($companyName) > 120) {
            $errors['companyName'] = 'Company name must be between 2 and 120 characters to transfer this lead.';
        }
        if (mb_strlen($contactName) < 2 || mb_strlen($contactName) > 120) {
            $errors['contactName'] = 'Contact name must be between 2 and 120 characters to transfer this lead.';
        }
        if (!Input::isEmail($email)) {
            $errors['email'] = 'A valid contact email address is required to transfer this lead.';
        }
        if (mb_strlen($phone) > 60) {
            $errors['phone'] = 'Phone must be 60 characters or fewer.';
        }
        if (mb_strlen($jobTitle) > 100) {
            $errors['jobTitle'] = 'Job title must be 100 characters or fewer.';
        }
        if (mb_strlen($notes) > 5000) {
            $errors['notes'] = 'Notes must be 5000 characters or fewer.';
        }
        $notes = mb_substr($notes, 0, 2000);
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        $contractName = '';
        $reference = '';
        if ($wantsContract) {
            $contractName = trim((string) ($input['contractName'] ?? ''));
            if ($contractName === '') {
                $contractName = $companyName . ' agreement';
            }
            if (mb_strlen($contractName) < 2 || mb_strlen($contractName) > 120) {
                $errors['contractName'] = 'Contract name must be between 2 and 120 characters.';
            }
            $reference = trim((string) ($input['contractReference'] ?? ''));
            if ($reference !== '' && (mb_strlen($reference) < 2 || mb_strlen($reference) > 60)) {
                $errors['contractReference'] = 'Contract reference must be between 2 and 60 characters.';
            }
        }
        if (!isset($errors['email']) && $this->customers->contacts($ctx->tenant->id) !== []) {
            foreach ($this->customers->contacts($ctx->tenant->id) as $existingContact) {
                if (strcasecmp($existingContact->email, $email) === 0) {
                    $errors['email'] = 'A Tiny Tickets customer contact with this email already exists in this tenant.';
                    break;
                }
            }
        }
        if ($wantsContract && $reference !== '' && !isset($errors['contractReference'])) {
            foreach ($this->customers->contracts($ctx->tenant->id) as $existingContract) {
                if (strcasecmp($existingContract->reference, $reference) === 0) {
                    $errors['contractReference'] = 'Another Tiny Tickets contract already uses this reference.';
                    break;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $orgPayload = [
            'name' => $companyName,
            'status' => 'active',
            'description' => $description,
        ];
        if (trim((string) ($input['accountManagerId'] ?? '')) !== '') {
            $orgPayload['accountManagerId'] = (string) $input['accountManagerId'];
        }
        $org = $this->customers->createProviderOrganisation($ctx, $orgPayload);
        try {
            $contact = $this->customers->createProviderContact($ctx, [
                'organisationId' => $org->id,
                'name' => $contactName,
                'email' => $email,
                'phone' => $phone,
                'jobTitle' => $jobTitle,
                'notes' => $notes,
            ]);
            $contractRow = null;
            try {
                if ($wantsContract) {
                    if ($reference === '') {
                        $reference = 'SS-' . strtoupper(substr(str_replace('_', '', $org->id), -8));
                    }
                    $contract = $this->customers->createProviderContract($ctx, [
                        'organisationId' => $org->id,
                        'name' => $contractName,
                        'reference' => $reference,
                        'status' => 'draft',
                        'notes' => 'Draft agreement created when Sale Sail transferred the lead.',
                    ]);
                    $contractRow = $this->safeContract($contract, [$org->id => $org->name]);
                }
            } catch (\Throwable $e) {
                $this->customers->deleteProviderContact($ctx, $contact->id);
                throw $e;
            }
        } catch (\Throwable $e) {
            $this->customers->deleteProviderOrganisation($ctx, $org->id);
            throw $e;
        }

        return [
            'organisation' => $this->safeOrganisation($org, 1, $contractRow !== null ? 1 : 0) + ['code' => $org->code, 'status' => $org->status],
            'contact' => $this->safeContact($contact, [$org->id => $org->name]),
            'contract' => $contractRow,
        ];
    }

    /** @param string[] $requiredScopes */
    private function authorize(AuthContextDTO $ctx, string $callingApp, array $requiredScopes, string $action): void
    {
        $this->grants->authorize($ctx, $callingApp, AppGrantService::PROVIDER_TINY_TICKETS, $requiredScopes, $action);
    }

    /** @param string[] $anyPermissions */
    private function requirePermission(AuthContextDTO $ctx, array $anyPermissions, string $message): void
    {
        if (!$ctx->canAny($anyPermissions)) {
            throw HttpException::forbidden($message, 'sale_sail_customer_forbidden');
        }
    }

    /** @param array<string, mixed> $params */
    private function searchTerm(array $params): string
    {
        return mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
    }

    /** @return array<string, string> */
    private function organisationNames(string $tenantId): array
    {
        $out = [];
        foreach ($this->customers->organisations($tenantId) as $org) {
            $out[$org->id] = $org->name;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function safeOrganisation(CustomerOrganisationDTO $org, ?int $contactCount = null, ?int $contractCount = null): array
    {
        if ($contactCount === null) {
            $contactCount = 0;
            foreach ($this->customers->contacts($org->tenantId) as $contact) {
                if ($contact->organisationId === $org->id) {
                    $contactCount++;
                }
            }
        }
        if ($contractCount === null) {
            $contractCount = 0;
            foreach ($this->customers->contracts($org->tenantId) as $contract) {
                if ($contract->organisationId === $org->id) {
                    $contractCount++;
                }
            }
        }
        return [
            'id' => $org->id,
            'name' => $org->name,
            'code' => $org->code,
            'status' => $org->status,
            'description' => $org->description,
            'contactCount' => $contactCount,
            'contractCount' => $contractCount,
            'updatedAt' => $org->updatedAt,
        ];
    }

    /** @param array<string, string> $orgs @return array<string, mixed> */
    private function safeContact(CustomerContactDTO $contact, array $orgs): array
    {
        return [
            'id' => $contact->id,
            'organisationId' => $contact->organisationId,
            'organisationName' => $orgs[$contact->organisationId] ?? '',
            'name' => $contact->name,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'jobTitle' => $contact->jobTitle,
            'active' => $contact->active,
            'updatedAt' => $contact->updatedAt,
        ];
    }

    /** @param array<string, string> $orgs @return array<string, mixed> */
    private function safeContract(ContractDTO $contract, array $orgs): array
    {
        return [
            'id' => $contract->id,
            'organisationId' => $contract->organisationId,
            'organisationName' => $orgs[$contract->organisationId] ?? '',
            'name' => $contract->name,
            'reference' => $contract->reference,
            'status' => $contract->status,
            'startDate' => $contract->startDate,
            'endDate' => $contract->endDate,
            'notes' => $contract->notes,
            'updatedAt' => $contract->updatedAt,
        ];
    }
}
