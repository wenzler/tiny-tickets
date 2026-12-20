<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCampaignDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailMailThreadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;

/** JSON document store implementation for Sale Sail's five record types. */
final class JsonSaleSailRepository implements SaleSailRepositoryInterface
{
    private const CAMPAIGNS = 'sale_sail_campaigns.json';
    private const COMPANIES = 'sale_sail_companies.json';
    private const CONTACTS = 'sale_sail_contacts.json';
    private const LEADS = 'sale_sail_leads.json';
    private const OPPORTUNITIES = 'sale_sail_opportunities.json';
    private const ACTIVITIES = 'sale_sail_activities.json';
    private const MAIL_THREADS = 'sale_sail_mail_threads.json';
    private const MAIL_MESSAGES = 'sale_sail_mail_messages.json';
    private const MAIL_SETTINGS = 'sale_sail_mail_settings.json';
    private const OFFERS = 'sale_sail_offers.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function campaignsForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::CAMPAIGNS, SaleSailCampaignDTO::fromArray(...));
    }

    public function findCampaign(string $tenantId, string $id): ?SaleSailCampaignDTO
    {
        return $this->findIn($this->campaignsForTenant($tenantId), $id);
    }

    public function saveCampaign(SaleSailCampaignDTO $campaign): void
    {
        $this->upsert($campaign->tenantId, self::CAMPAIGNS, $campaign->id, $campaign->toArray());
    }

    public function deleteCampaign(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::CAMPAIGNS, $id);
    }

    public function companiesForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::COMPANIES, SaleSailCompanyDTO::fromArray(...));
    }

    public function findCompany(string $tenantId, string $id): ?SaleSailCompanyDTO
    {
        return $this->findIn($this->companiesForTenant($tenantId), $id);
    }

    public function saveCompany(SaleSailCompanyDTO $company): void
    {
        $this->upsert($company->tenantId, self::COMPANIES, $company->id, $company->toArray());
    }

    public function deleteCompany(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::COMPANIES, $id);
    }

    public function contactsForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::CONTACTS, SaleSailContactDTO::fromArray(...));
    }

    public function findContact(string $tenantId, string $id): ?SaleSailContactDTO
    {
        return $this->findIn($this->contactsForTenant($tenantId), $id);
    }

    public function saveContact(SaleSailContactDTO $contact): void
    {
        $this->upsert($contact->tenantId, self::CONTACTS, $contact->id, $contact->toArray());
    }

    public function deleteContact(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::CONTACTS, $id);
    }

    public function leadsForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::LEADS, SaleSailLeadDTO::fromArray(...));
    }

    public function findLead(string $tenantId, string $id): ?SaleSailLeadDTO
    {
        return $this->findIn($this->leadsForTenant($tenantId), $id);
    }

    public function findLeadByEmail(string $tenantId, string $email): ?SaleSailLeadDTO
    {
        $email = strtolower(trim($email));
        if ($email === '') {
            return null;
        }
        $matches = array_values(array_filter(
            $this->leadsForTenant($tenantId),
            static fn (SaleSailLeadDTO $lead): bool => $lead->email === $email && $lead->status !== 'converted'
        ));
        usort($matches, static fn (SaleSailLeadDTO $a, SaleSailLeadDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        return $matches[0] ?? null;
    }

    public function saveLead(SaleSailLeadDTO $lead): void
    {
        $this->upsert($lead->tenantId, self::LEADS, $lead->id, $lead->toArray());
    }

    public function deleteLead(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::LEADS, $id);
    }

    public function opportunitiesForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::OPPORTUNITIES, SaleSailOpportunityDTO::fromArray(...));
    }

    public function findOpportunity(string $tenantId, string $id): ?SaleSailOpportunityDTO
    {
        return $this->findIn($this->opportunitiesForTenant($tenantId), $id);
    }

    public function saveOpportunity(SaleSailOpportunityDTO $opportunity): void
    {
        $this->upsert($opportunity->tenantId, self::OPPORTUNITIES, $opportunity->id, $opportunity->toArray());
    }

    public function deleteOpportunity(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::OPPORTUNITIES, $id);
    }

    public function activitiesForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::ACTIVITIES, SaleSailActivityDTO::fromArray(...));
    }

    public function findActivity(string $tenantId, string $id): ?SaleSailActivityDTO
    {
        return $this->findIn($this->activitiesForTenant($tenantId), $id);
    }

    public function findActivityByExternalId(string $tenantId, string $externalId): ?SaleSailActivityDTO
    {
        $externalId = trim($externalId);
        if ($externalId === '') {
            return null;
        }
        foreach ($this->activitiesForTenant($tenantId) as $activity) {
            if ($activity->externalId === $externalId) {
                return $activity;
            }
        }
        return null;
    }

    public function saveActivity(SaleSailActivityDTO $activity): void
    {
        $this->upsert($activity->tenantId, self::ACTIVITIES, $activity->id, $activity->toArray());
    }

    public function deleteActivity(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::ACTIVITIES, $id);
    }

    public function mailThreadsForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::MAIL_THREADS, SaleSailMailThreadDTO::fromArray(...));
    }

    public function findMailThread(string $tenantId, string $id): ?SaleSailMailThreadDTO
    {
        return $this->findIn($this->mailThreadsForTenant($tenantId), $id);
    }

    public function saveMailThread(SaleSailMailThreadDTO $thread): void
    {
        $this->upsert($thread->tenantId, self::MAIL_THREADS, $thread->id, $thread->toArray());
    }

    public function deleteMailThread(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::MAIL_THREADS, $id);
    }

    public function mailMessagesForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::MAIL_MESSAGES, SaleSailMailMessageDTO::fromArray(...));
    }

    public function findMailMessage(string $tenantId, string $id): ?SaleSailMailMessageDTO
    {
        return $this->findIn($this->mailMessagesForTenant($tenantId), $id);
    }

    public function findMailMessageByRfcId(string $tenantId, string $messageId): ?SaleSailMailMessageDTO
    {
        $normalized = strtolower(trim($messageId));
        if ($normalized === '') {
            return null;
        }
        foreach ($this->mailMessagesForTenant($tenantId) as $message) {
            if ($message->messageId !== '' && strtolower(trim($message->messageId)) === $normalized) {
                return $message;
            }
        }
        return null;
    }

    public function saveMailMessage(SaleSailMailMessageDTO $message): void
    {
        $this->upsert($message->tenantId, self::MAIL_MESSAGES, $message->id, $message->toArray());
    }

    public function deleteMailMessage(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::MAIL_MESSAGES, $id);
    }

    /** @return array<string, mixed> */
    public function mailSettings(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::MAIL_SETTINGS, ['version' => 1, 'tenantId' => $tenantId]);
        return is_array($doc) ? $doc : ['version' => 1, 'tenantId' => $tenantId];
    }

    /** @param array<string, mixed> $settings */
    public function saveMailSettings(string $tenantId, array $settings): void
    {
        $settings['version'] = 1;
        $settings['tenantId'] = $tenantId;
        $this->store->mutateTenant($tenantId, self::MAIL_SETTINGS, static function (array &$doc) use ($settings): void {
            $doc = $settings;
        }, ['version' => 1, 'tenantId' => $tenantId]);
    }

    public function offersForTenant(string $tenantId): array
    {
        return $this->all($tenantId, self::OFFERS, SaleSailOfferDTO::fromArray(...));
    }

    public function findOffer(string $tenantId, string $id): ?SaleSailOfferDTO
    {
        return $this->findIn($this->offersForTenant($tenantId), $id);
    }

    public function saveOffer(SaleSailOfferDTO $offer): void
    {
        $this->upsert($offer->tenantId, self::OFFERS, $offer->id, $offer->toArray());
    }

    public function deleteOffer(string $tenantId, string $id): void
    {
        $this->remove($tenantId, self::OFFERS, $id);
    }

    /**
     * @template T
     * @param callable(array<string, mixed>): T $hydrate
     * @return T[]
     */
    private function all(string $tenantId, string $file, callable $hydrate, bool $requireTenant = true): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, $file, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && (!$requireTenant || ($item['tenantId'] ?? null) === $tenantId)) {
                $out[] = $hydrate($item);
            }
        }
        return $out;
    }

    /** @template T @param T[] $items */
    private function findIn(array $items, string $id): mixed
    {
        foreach ($items as $item) {
            if (($item->id ?? null) === $id) {
                return $item;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $row */
    private function upsert(string $tenantId, string $file, string $id, array $row): void
    {
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($id, $row): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $id) {
                    $doc['items'][$index] = $row;
                    return;
                }
            }
            $doc['items'][] = $row;
        }, self::DEFAULT_DOC);
    }

    private function remove(string $tenantId, string $file, string $id): void
    {
        $this->store->mutateTenant($tenantId, $file, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }
}
