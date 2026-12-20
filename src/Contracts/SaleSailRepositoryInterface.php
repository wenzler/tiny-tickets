<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCampaignDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailMailThreadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;

/** Tenant-scoped persistence for the Sale Sail app's isolated records. */
interface SaleSailRepositoryInterface
{
    /** @return SaleSailCampaignDTO[] */
    public function campaignsForTenant(string $tenantId): array;

    public function findCampaign(string $tenantId, string $id): ?SaleSailCampaignDTO;

    public function saveCampaign(SaleSailCampaignDTO $campaign): void;

    public function deleteCampaign(string $tenantId, string $id): void;

    /** @return SaleSailCompanyDTO[] */
    public function companiesForTenant(string $tenantId): array;

    public function findCompany(string $tenantId, string $id): ?SaleSailCompanyDTO;

    public function saveCompany(SaleSailCompanyDTO $company): void;

    public function deleteCompany(string $tenantId, string $id): void;

    /** @return SaleSailContactDTO[] */
    public function contactsForTenant(string $tenantId): array;

    public function findContact(string $tenantId, string $id): ?SaleSailContactDTO;

    public function saveContact(SaleSailContactDTO $contact): void;

    public function deleteContact(string $tenantId, string $id): void;

    /** @return SaleSailLeadDTO[] */
    public function leadsForTenant(string $tenantId): array;

    public function findLead(string $tenantId, string $id): ?SaleSailLeadDTO;

    public function findLeadByEmail(string $tenantId, string $email): ?SaleSailLeadDTO;

    public function saveLead(SaleSailLeadDTO $lead): void;

    public function deleteLead(string $tenantId, string $id): void;

    /** @return SaleSailOpportunityDTO[] */
    public function opportunitiesForTenant(string $tenantId): array;

    public function findOpportunity(string $tenantId, string $id): ?SaleSailOpportunityDTO;

    public function saveOpportunity(SaleSailOpportunityDTO $opportunity): void;

    public function deleteOpportunity(string $tenantId, string $id): void;

    /** @return SaleSailActivityDTO[] */
    public function activitiesForTenant(string $tenantId): array;

    public function findActivity(string $tenantId, string $id): ?SaleSailActivityDTO;

    public function findActivityByExternalId(string $tenantId, string $externalId): ?SaleSailActivityDTO;

    public function saveActivity(SaleSailActivityDTO $activity): void;

    public function deleteActivity(string $tenantId, string $id): void;

    /** @return SaleSailMailThreadDTO[] */
    public function mailThreadsForTenant(string $tenantId): array;

    public function findMailThread(string $tenantId, string $id): ?SaleSailMailThreadDTO;

    public function saveMailThread(SaleSailMailThreadDTO $thread): void;

    public function deleteMailThread(string $tenantId, string $id): void;

    /** @return SaleSailMailMessageDTO[] */
    public function mailMessagesForTenant(string $tenantId): array;

    public function findMailMessage(string $tenantId, string $id): ?SaleSailMailMessageDTO;

    public function findMailMessageByRfcId(string $tenantId, string $messageId): ?SaleSailMailMessageDTO;

    public function saveMailMessage(SaleSailMailMessageDTO $message): void;

    public function deleteMailMessage(string $tenantId, string $id): void;

    /** @return array<string, mixed> */
    public function mailSettings(string $tenantId): array;

    /** @param array<string, mixed> $settings */
    public function saveMailSettings(string $tenantId, array $settings): void;

    /** @return SaleSailOfferDTO[] */
    public function offersForTenant(string $tenantId): array;

    public function findOffer(string $tenantId, string $id): ?SaleSailOfferDTO;

    public function saveOffer(SaleSailOfferDTO $offer): void;

    public function deleteOffer(string $tenantId, string $id): void;
}
