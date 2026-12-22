<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\ContractDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\CustomerOrganisationDTO;
use TinyTickets\Dto\CustomerSiteDTO;

/** Core policy descriptors for customer organisations, contacts, sites and contracts. */
final class CustomerPolicies
{
    public const ACCESS_OPERATIONS = [
        'read',
        'create',
        'update',
        'provider_read',
        'provider_transfer',
    ];

    private const CUSTOMER_MANAGE_PERMISSIONS = [
        'app:tiny_tickets:data.manage',
        'app:tiny_tickets:data.approve',
        'app:tiny_tickets:customers.manage',
    ];

    private const CONTRACT_MANAGE_PERMISSIONS = [
        'app:tiny_tickets:data.manage',
        'app:tiny_tickets:data.approve',
        'app:tiny_tickets:contracts.manage',
    ];

    private const PROVIDER_TRANSFER_PERMISSIONS = [
        'app:tiny_tickets:data.manage',
        'app:tiny_tickets:data.approve',
        'app:tiny_tickets:customers.manage',
        'app:tiny_tickets:customers.sale_sail.transfer',
    ];

    private const CUSTOMER_REFERENCE_PERMISSIONS = [
        'app:tiny_tickets:customers.view',
        'app:tiny_tickets:contracts.view',
        'app:tiny_tickets:tickets.update',
        'app:tiny_tickets:service_requests.manage',
        'app:tiny_tickets:assets.manage',
    ];

    /** @return array<string, mixed> */
    public static function organisationObject(CustomerOrganisationDTO $org): array
    {
        return [
            'id' => $org->id,
            'tenantId' => $org->tenantId,
            'status' => $org->status,
            'source' => $org->source,
            'accountManagerId' => $org->accountManagerId,
        ];
    }

    /** @return array<string, mixed> */
    public static function contactObject(CustomerContactDTO $contact): array
    {
        return [
            'id' => $contact->id,
            'tenantId' => $contact->tenantId,
            'organisationId' => $contact->organisationId,
            'active' => $contact->active,
            'userId' => $contact->userId,
        ];
    }

    /** @return array<string, mixed> */
    public static function siteObject(CustomerSiteDTO $site): array
    {
        return [
            'id' => $site->id,
            'tenantId' => $site->tenantId,
            'organisationId' => $site->organisationId,
            'active' => $site->active,
        ];
    }

    /** @return array<string, mixed> */
    public static function contractObject(ContractDTO $contract): array
    {
        return [
            'id' => $contract->id,
            'tenantId' => $contract->tenantId,
            'organisationId' => $contract->organisationId,
            'status' => $contract->status,
            'ownerId' => $contract->ownerId,
        ];
    }

    /** @return array<string, mixed> */
    public static function customerPolicy(): array
    {
        $perm = static fn (array $permissions): array => [
            'permissions' => $permissions,
            'capabilityOnly' => true,
        ];

        $customerObject = [
            'read' => $perm(['app:tiny_tickets:customers.view']),
            'create' => $perm(self::CUSTOMER_MANAGE_PERMISSIONS),
            'update' => $perm(self::CUSTOMER_MANAGE_PERMISSIONS),
            'provider_read' => $perm(['app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read']),
            'provider_transfer' => $perm(self::PROVIDER_TRANSFER_PERMISSIONS),
            'reference' => $perm(self::CUSTOMER_REFERENCE_PERMISSIONS),
        ];
        $contractObject = [
            'read' => $perm(['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view']),
            'create' => $perm(self::CONTRACT_MANAGE_PERMISSIONS),
            'update' => $perm(self::CONTRACT_MANAGE_PERMISSIONS),
            'provider_read' => $perm(['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view', 'app:tiny_tickets:customers.sale_sail.read']),
            'provider_transfer' => $perm(self::PROVIDER_TRANSFER_PERMISSIONS),
            'reference' => $perm(['app:tiny_tickets:contracts.view', 'app:tiny_tickets:customers.view']),
        ];

        return [
            'appId' => 'tiny_tickets',
            'objectTypes' => [
                'customer_organisation' => [
                    'label' => 'Customer organisation',
                    'allowMasterOverride' => true,
                    'operations' => $customerObject,
                ],
                'customer_contact' => [
                    'label' => 'Customer contact',
                    'allowMasterOverride' => true,
                    'operations' => $customerObject,
                ],
                'customer_site' => [
                    'label' => 'Customer site',
                    'allowMasterOverride' => true,
                    'operations' => $customerObject,
                ],
                'contract' => [
                    'label' => 'Customer contract',
                    'allowMasterOverride' => true,
                    'operations' => $contractObject,
                ],
            ],
        ];
    }
}
