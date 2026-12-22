<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailMailThreadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;
use TinyTickets\Support\Dates;

/** Sale Sail CRM records and mail privacy provider. */
final class SaleSailPrivacyProvider implements PrivacySubjectProviderInterface
{
    public function __construct(private readonly SaleSailRepositoryInterface $repo)
    {
    }

    public function id(): string
    {
        return 'sale_sail';
    }

    public function label(): string
    {
        return 'Sale Sail CRM & mail';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $matches = $this->matched($subject);
        $items = [];
        foreach ($matches['contacts'] as $row) {
            $items[] = ['type' => 'sale_sail_contact', 'id' => $row->id, 'label' => $row->name, 'email' => $row->email];
        }
        foreach ($matches['leads'] as $row) {
            $items[] = ['type' => 'sale_sail_lead', 'id' => $row->id, 'label' => $row->companyName . ' - ' . $row->contactName];
        }
        foreach ($matches['opportunities'] as $row) {
            $items[] = ['type' => 'sale_sail_opportunity', 'id' => $row->id, 'label' => $row->name];
        }
        foreach ($matches['offers'] as $row) {
            $items[] = ['type' => 'sale_sail_offer', 'id' => $row->id, 'label' => $row->title];
        }
        foreach ($matches['activities'] as $row) {
            $items[] = ['type' => 'sale_sail_activity', 'id' => $row->id, 'label' => $row->subject];
        }
        foreach ($matches['mailThreads'] as $row) {
            $items[] = ['type' => 'sale_sail_mail_thread', 'id' => $row->id, 'label' => $row->subject];
        }
        foreach ($matches['mailMessages'] as $row) {
            $items[] = ['type' => 'sale_sail_mail_message', 'id' => $row->id, 'label' => $row->subject];
        }
        return [
            'counts' => $this->counts($matches),
            'items' => $items,
            'holds' => [],
            'links' => [],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $matches = $this->matched($subject);
        $counts = $this->counts($matches);
        $section = [
            'companies' => array_map(static fn (SaleSailCompanyDTO $row): array => $row->toArray(), $matches['companies']),
            'contacts' => array_map(static fn (SaleSailContactDTO $row): array => $row->toArray(), $matches['contacts']),
            'leads' => array_map(static fn (SaleSailLeadDTO $row): array => $row->toArray(), $matches['leads']),
            'opportunities' => array_map(static fn (SaleSailOpportunityDTO $row): array => $row->toArray(), $matches['opportunities']),
            'offers' => array_map(static fn (SaleSailOfferDTO $row): array => $row->toArray(), $matches['offers']),
            'activities' => array_map(static fn (SaleSailActivityDTO $row): array => $row->toArray(), $matches['activities']),
            'mailThreads' => array_map(static fn (SaleSailMailThreadDTO $row): array => $row->toArray(), $matches['mailThreads']),
            'mailMessages' => array_map(static fn (SaleSailMailMessageDTO $row): array => $row->toArray(), $matches['mailMessages']),
            'counts' => $counts,
        ];
        return [
            'counts' => $counts,
            'summary' => $counts,
            'sections' => ['saleSail' => $section],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $matches = $this->matched($subject);
        $now = Dates::now();
        foreach ($matches['companies'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = SaleSailCompanyDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveCompany($rebuilt);
        }
        foreach ($matches['contacts'] as $row) {
            $payload = $row->toArray();
            $hadEmail = strcasecmp($row->email, $subject->email) === 0;
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            if ($hadEmail) {
                $payload['email'] = PrivacyPayload::deletedEmail($row->id, 'deleted-contact');
            }
            $rebuilt = SaleSailContactDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveContact($rebuilt);
        }
        foreach ($matches['leads'] as $row) {
            $payload = $row->toArray();
            $hadEmail = strcasecmp($row->email, $subject->email) === 0;
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            if ($hadEmail) {
                $payload['email'] = PrivacyPayload::deletedEmail($row->id, 'deleted-lead');
            }
            $payload['doNotCall'] = true;
            $rebuilt = SaleSailLeadDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveLead($rebuilt);
        }
        foreach ($matches['opportunities'] as $row) {
            $payload = $row->toArray();
            $hadEmail = strcasecmp($row->email, $subject->email) === 0;
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            if ($hadEmail) {
                $payload['email'] = PrivacyPayload::deletedEmail($row->id, 'deleted-opportunity');
            }
            $rebuilt = SaleSailOpportunityDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveOpportunity($rebuilt);
        }
        foreach ($matches['offers'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = SaleSailOfferDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveOffer($rebuilt);
        }
        foreach ($matches['activities'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            if ($rebuilt = SaleSailActivityDTO::fromArray($payload)) {
                $rebuilt->updatedAt = $now;
                $this->repo->saveActivity($rebuilt);
            }
        }
        foreach ($matches['mailThreads'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            $rebuilt = SaleSailMailThreadDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveMailThread($rebuilt);
        }
        foreach ($matches['mailMessages'] as $row) {
            $payload = $row->toArray();
            $hadFrom = strcasecmp($row->fromEmail, $subject->email) === 0;
            PrivacyPayload::redact($payload, $subject->name, $subject->email);
            PrivacyPayload::blankIds($payload, $subject->userIds);
            if ($hadFrom) {
                $payload['fromEmail'] = 'deleted@redacted.invalid';
            }
            $rebuilt = SaleSailMailMessageDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveMailMessage($rebuilt);
        }
        return ['counts' => $this->counts($matches)];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $matches = $this->matched($subject);
        $now = Dates::now();
        $before = [];
        $after = [];
        foreach ($matches['companies'] as $row) {
            $before = $before ?: ['name' => $row->name, 'email' => '', 'phone' => $row->phone];
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            if (array_key_exists('phone', $changes)) { $payload['phone'] = $changes['phone']; }
            $rebuilt = SaleSailCompanyDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveCompany($rebuilt);
            $after = $after ?: ['name' => $rebuilt->name, 'email' => '', 'phone' => $rebuilt->phone];
        }
        foreach ($matches['contacts'] as $row) {
            $before = $before ?: ['name' => $row->name, 'email' => $row->email, 'phone' => $row->phone, 'jobTitle' => $row->jobTitle];
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            if (isset($changes['name'])) { $payload['name'] = $changes['name']; }
            if (isset($changes['email'])) { $payload['email'] = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $payload['phone'] = $changes['phone']; }
            if (array_key_exists('jobTitle', $changes)) { $payload['jobTitle'] = $changes['jobTitle']; }
            $rebuilt = SaleSailContactDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveContact($rebuilt);
            $after = $after ?: ['name' => $rebuilt->name, 'email' => $rebuilt->email, 'phone' => $rebuilt->phone, 'jobTitle' => $rebuilt->jobTitle];
        }
        foreach ($matches['leads'] as $row) {
            $before = $before ?: ['name' => $row->contactName, 'email' => $row->email, 'phone' => $row->phone, 'jobTitle' => $row->jobTitle];
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            if (isset($changes['name']) && strcasecmp($row->contactName, $subject->name) === 0) { $payload['contactName'] = $changes['name']; }
            if (isset($changes['email'])) { $payload['email'] = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $payload['phone'] = $changes['phone']; }
            if (array_key_exists('jobTitle', $changes)) { $payload['jobTitle'] = $changes['jobTitle']; }
            $rebuilt = SaleSailLeadDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveLead($rebuilt);
            $after = $after ?: ['name' => $rebuilt->contactName, 'email' => $rebuilt->email, 'phone' => $rebuilt->phone, 'jobTitle' => $rebuilt->jobTitle];
        }
        foreach ($matches['opportunities'] as $row) {
            $before = $before ?: ['name' => $row->contactName, 'email' => $row->email];
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            if (isset($changes['name']) && strcasecmp($row->contactName, $subject->name) === 0) { $payload['contactName'] = $changes['name']; }
            if (isset($changes['email'])) { $payload['email'] = strtolower($changes['email']); }
            $rebuilt = SaleSailOpportunityDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveOpportunity($rebuilt);
            $after = $after ?: ['name' => $rebuilt->contactName, 'email' => $rebuilt->email];
        }
        foreach ($matches['offers'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $rebuilt = SaleSailOfferDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveOffer($rebuilt);
        }
        foreach ($matches['activities'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            if ($rebuilt = SaleSailActivityDTO::fromArray($payload)) {
                $rebuilt->updatedAt = $now;
                $this->repo->saveActivity($rebuilt);
            }
        }
        foreach ($matches['mailThreads'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $rebuilt = SaleSailMailThreadDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveMailThread($rebuilt);
        }
        foreach ($matches['mailMessages'] as $row) {
            $payload = $row->toArray();
            PrivacyPayload::rectify($payload, $subject->name, $subject->email, $changes);
            $rebuilt = SaleSailMailMessageDTO::fromArray($payload);
            $rebuilt->updatedAt = $now;
            $this->repo->saveMailMessage($rebuilt);
        }
        return ['counts' => $this->counts($matches), 'before' => $before, 'after' => $after];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        return ['counts' => []];
    }

    /**
     * @return array{
     *   companies:SaleSailCompanyDTO[],contacts:SaleSailContactDTO[],leads:SaleSailLeadDTO[],
     *   opportunities:SaleSailOpportunityDTO[],offers:SaleSailOfferDTO[],activities:SaleSailActivityDTO[],
     *   mailThreads:SaleSailMailThreadDTO[],mailMessages:SaleSailMailMessageDTO[]
     * }
     */
    private function matched(PrivacySubject $subject): array
    {
        $tenantId = $subject->tenantId;
        $companies = [];
        foreach ($this->repo->companiesForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)) {
                $companies[] = $row;
            }
        }
        $contacts = [];
        foreach ($this->repo->contactsForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)) {
                $contacts[] = $row;
            }
        }
        $contactIds = array_fill_keys(array_map(static fn (SaleSailContactDTO $r): string => $r->id, $contacts), true);
        $leads = [];
        foreach ($this->repo->leadsForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)
                || ($row->contactId !== null && isset($contactIds[$row->contactId]))) {
                $leads[] = $row;
            }
        }
        $leadIds = array_fill_keys(array_map(static fn (SaleSailLeadDTO $r): string => $r->id, $leads), true);
        $opportunities = [];
        foreach ($this->repo->opportunitiesForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)
                || ($row->leadId !== null && isset($leadIds[$row->leadId]))) {
                $opportunities[] = $row;
            }
        }
        $opportunityIds = array_fill_keys(array_map(static fn (SaleSailOpportunityDTO $r): string => $r->id, $opportunities), true);
        $offers = [];
        foreach ($this->repo->offersForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)
                || ($row->leadId !== null && isset($leadIds[$row->leadId]))
                || ($row->opportunityId !== null && isset($opportunityIds[$row->opportunityId]))) {
                $offers[] = $row;
            }
        }
        $activities = [];
        foreach ($this->repo->activitiesForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)
                || ($row->leadId !== null && isset($leadIds[$row->leadId]))
                || ($row->opportunityId !== null && isset($opportunityIds[$row->opportunityId]))) {
                $activities[] = $row;
            }
        }
        $companyIds = array_fill_keys(array_map(static fn (SaleSailCompanyDTO $r): string => $r->id, $companies), true);
        $threads = [];
        foreach ($this->repo->mailThreadsForTenant($tenantId) as $row) {
            if (PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)
                || ($row->leadId !== null && isset($leadIds[$row->leadId]))
                || ($row->opportunityId !== null && isset($opportunityIds[$row->opportunityId]))
                || ($row->contactId !== null && isset($contactIds[$row->contactId]))
                || ($row->companyId !== null && isset($companyIds[$row->companyId]))) {
                $threads[] = $row;
            }
        }
        $threadIds = array_fill_keys(array_map(static fn (SaleSailMailThreadDTO $r): string => $r->id, $threads), true);
        $messages = [];
        foreach ($this->repo->mailMessagesForTenant($tenantId) as $row) {
            $recipientMatch = strcasecmp($row->fromEmail, $subject->email) === 0;
            foreach (array_merge($row->toEmails, $row->ccEmails) as $email) {
                if (strcasecmp($email, $subject->email) === 0) {
                    $recipientMatch = true;
                    break;
                }
            }
            if ($recipientMatch
                || isset($threadIds[$row->threadId])
                || PrivacyPayload::contains($row->toArray(), $subject->name, $subject->email)) {
                $messages[] = $row;
            }
        }
        return [
            'companies' => $companies, 'contacts' => $contacts, 'leads' => $leads,
            'opportunities' => $opportunities, 'offers' => $offers, 'activities' => $activities,
            'mailThreads' => $threads, 'mailMessages' => $messages,
        ];
    }

    /** @param array<string,mixed> $matches @return array<string,int> */
    private function counts(array $matches): array
    {
        return [
            'saleSailCompanies' => count($matches['companies'] ?? []),
            'saleSailContacts' => count($matches['contacts'] ?? []),
            'saleSailLeads' => count($matches['leads'] ?? []),
            'saleSailOpportunities' => count($matches['opportunities'] ?? []),
            'saleSailOffers' => count($matches['offers'] ?? []),
            'saleSailActivities' => count($matches['activities'] ?? []),
            'saleSailMailThreads' => count($matches['mailThreads'] ?? []),
            'saleSailMailMessages' => count($matches['mailMessages'] ?? []),
        ];
    }
}
