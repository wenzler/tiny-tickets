<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SaleSailCustomerApiClientInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Sale Sail application facade: isolated prospects (companies, contacts, leads),
 * opportunities, activities, the cold-call-to-sale checklist assistant, inbound
 * email capture and the hand-off of qualified leads into Tiny Tickets.
 *
 * Sale Sail owns its own repositories. It only reaches Tiny Tickets customer
 * data through SaleSailCustomerApiClientInterface, where tenant grants and the
 * acting user's Tiny Tickets permissions are enforced on the provider side.
 */
final class SaleSailService
{
    public function __construct(
        private readonly SaleSailRepositoryInterface $repo,
        private readonly ItsmConfig $config,
        private readonly SaleSailCustomerApiClientInterface $customers,
        private readonly ?UserRepositoryInterface $users = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $leads = $this->repo->leadsForTenant($tenantId);
        $opportunities = $this->repo->opportunitiesForTenant($tenantId);
        $activities = $this->repo->activitiesForTenant($tenantId);

        $leadCounts = array_fill_keys(SaleSailLeadDTO::STATUSES, 0);
        $checklistDone = 0;
        $checklistTotal = 0;
        $template = $this->checklistTemplate();
        foreach ($leads as $lead) {
            $leadCounts[$lead->status] = ($leadCounts[$lead->status] ?? 0) + 1;
            $summary = $this->checklistProgress($lead->checklist, $template);
            $checklistDone += $summary['done'];
            $checklistTotal += $summary['total'];
        }

        $stageCounts = array_fill_keys(SaleSailOpportunityDTO::STAGES, 0);
        $stageValues = [];
        foreach (SaleSailOpportunityDTO::STAGES as $stage) {
            $stageValues[$stage] = [];
        }
        $currencyTotals = [];
        $defaultCurrency = $this->defaultCurrency();
        foreach ($opportunities as $opportunity) {
            $currency = $opportunity->currency !== '' ? strtoupper($opportunity->currency) : $defaultCurrency;
            $stageCounts[$opportunity->stage] = ($stageCounts[$opportunity->stage] ?? 0) + 1;
            $stageValues[$opportunity->stage][$currency] = ($stageValues[$opportunity->stage][$currency] ?? 0.0) + $opportunity->amount;
            $currencyTotals[$currency] ??= ['currency' => $currency, 'openValue' => 0.0, 'weightedValue' => 0.0, 'wonValue' => 0.0];
            if ($opportunity->stage === 'won') {
                $currencyTotals[$currency]['wonValue'] += $opportunity->amount;
            } elseif ($opportunity->stage !== 'lost') {
                $currencyTotals[$currency]['openValue'] += $opportunity->amount;
                $currencyTotals[$currency]['weightedValue'] += $opportunity->amount * $opportunity->probability / 100;
            }
        }
        ksort($currencyTotals);
        foreach ($currencyTotals as &$currencyTotal) {
            $currencyTotal['openValue'] = round($currencyTotal['openValue'], 2);
            $currencyTotal['weightedValue'] = round($currencyTotal['weightedValue'], 2);
            $currencyTotal['wonValue'] = round($currencyTotal['wonValue'], 2);
        }
        unset($currencyTotal);

        usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        usort($leads, static fn (SaleSailLeadDTO $a, SaleSailLeadDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        $leadLabels = [];
        foreach ($leads as $lead) {
            $leadLabels[$lead->id] = $lead->companyName . ' · ' . $lead->contactName;
        }
        $opportunityLabels = [];
        foreach ($opportunities as $opportunity) {
            $opportunityLabels[$opportunity->id] = $opportunity->name;
        }

        return [
            'counts' => [
                'leads' => count($leads),
                'openLeads' => count($leads) - ($leadCounts['converted'] ?? 0) - ($leadCounts['disqualified'] ?? 0),
                'opportunities' => count($opportunities),
                'openOpportunities' => count($opportunities) - ($stageCounts['won'] ?? 0) - ($stageCounts['lost'] ?? 0),
                'companies' => count($this->repo->companiesForTenant($tenantId)),
                'contacts' => count($this->repo->contactsForTenant($tenantId)),
                'activities' => count($activities),
            ],
            'leadsByStatus' => $leadCounts,
            'pipeline' => [
                'stages' => array_map(
                    static fn (string $stage): array => [
                        'stage' => $stage,
                        'count' => $stageCounts[$stage],
                        'values' => array_map(
                            static fn (string $currency, float $value): array => ['currency' => $currency, 'value' => round($value, 2)],
                            array_keys($stageValues[$stage]),
                            array_values($stageValues[$stage])
                        ),
                    ],
                    SaleSailOpportunityDTO::STAGES
                ),
                'currencies' => array_values($currencyTotals),
            ],
            'checklist' => [
                'items' => count($template),
                'done' => $checklistDone,
                'total' => $checklistTotal,
                'percent' => $checklistTotal > 0 ? (int) round($checklistDone * 100 / $checklistTotal) : 0,
            ],
            'recentLeads' => array_map(fn (SaleSailLeadDTO $lead): array => $this->leadView($lead), array_slice($leads, 0, 5)),
            'recentActivities' => array_map(fn (SaleSailActivityDTO $activity): array => $this->activityView($activity, $leadLabels, $opportunityLabels), array_slice($activities, 0, 8)),
            'template' => $template,
            'permissions' => [
                'canManage' => $this->canManage($ctx),
                'canTransfer' => $ctx->can('app:sale_sail:transfer'),
                'canViewReports' => $ctx->can('app:sale_sail:reports.view'),
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function checklistTemplate(): array
    {
        $raw = $this->config->get('saleSail', []);
        $items = is_array($raw) && is_array($raw['checklist'] ?? null) ? $raw['checklist'] : [];
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item) || trim((string) ($item['id'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'id' => (string) $item['id'],
                'phase' => (string) ($item['phase'] ?? 'Process'),
                'label' => (string) ($item['label'] ?? $item['id']),
                'hint' => (string) ($item['hint'] ?? ''),
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,counts:array<string,int>} */
    public function leads(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->leadsForTenant($ctx->tenant->id);
        $counts = array_fill_keys(SaleSailLeadDTO::STATUSES, 0);
        foreach ($items as $lead) {
            $counts[$lead->status] = ($counts[$lead->status] ?? 0) + 1;
        }
        $status = strtolower(trim((string) ($params['status'] ?? '')));
        if ($status !== '' && $status !== 'all') {
            $items = array_values(array_filter($items, static fn (SaleSailLeadDTO $lead): bool => $lead->status === $status));
        }
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailLeadDTO $lead): bool => str_contains(mb_strtolower($lead->companyName . ' ' . $lead->contactName . ' ' . $lead->email . ' ' . $lead->source), $search)));
        }
        usort($items, static fn (SaleSailLeadDTO $a, SaleSailLeadDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        return ['items' => array_map(fn (SaleSailLeadDTO $lead): array => $this->leadView($lead), $items), 'total' => count($items), 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    public function leadShow(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $lead = $this->findLeadOrFail($ctx, $id);
        return $this->leadDetail($lead);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createLead(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateLead($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $tenantId = $ctx->tenant->id;
        $company = $this->findOrCreateCompany($tenantId, $clean['companyName'], $clean['source'], $now);
        $contact = $this->findOrCreateContact($tenantId, $company->id, $clean['contactName'], $clean['email'], $clean['phone'], $clean['jobTitle'], $clean['source'], $now);
        $lead = new SaleSailLeadDTO(
            id: Ids::new('ssl'),
            tenantId: $tenantId,
            companyId: $company->id,
            contactId: $contact->id,
            companyName: $clean['companyName'],
            contactName: $clean['contactName'],
            email: $clean['email'],
            phone: $clean['phone'],
            jobTitle: $clean['jobTitle'],
            source: $clean['source'],
            status: $clean['status'],
            rating: $clean['rating'],
            ownerId: $clean['ownerId'],
            estimatedValue: $clean['estimatedValue'],
            currency: $clean['currency'],
            notes: $clean['notes'],
            nextStep: $clean['nextStep'],
            checklist: $this->existingChecklist($input),
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveLead($lead);
        return $this->leadDetail($lead);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateLead(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findLeadOrFail($ctx, $id);
        if ($existing->status === 'converted') {
            throw HttpException::conflict('Converted leads are linked to Tiny Tickets customers and can no longer be edited here.', 'lead_already_converted');
        }
        $merged = array_merge($existing->toArray(), $input);
        if (strtolower(trim((string) ($merged['status'] ?? ''))) === 'converted') {
            throw HttpException::validation(['status' => 'Use Convert & transfer to move a lead into Tiny Tickets.']);
        }
        $errors = [];
        $clean = $this->validateLead($ctx, $merged, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($existing->contactId !== null) {
            foreach ($this->repo->contactsForTenant($ctx->tenant->id) as $otherContact) {
                if ($otherContact->id !== $existing->contactId && $otherContact->email === $clean['email']) {
                    throw HttpException::validation(['email' => 'Another Sale Sail contact already uses this email.']);
                }
            }
        }
        $now = Dates::now();
        $tenantId = $ctx->tenant->id;
        $companyId = $existing->companyId;
        if ($companyId === null) {
            $companyId = $this->findOrCreateCompany($tenantId, $clean['companyName'], $clean['source'], $now)->id;
        } else {
            $company = $this->repo->findCompany($tenantId, $companyId);
            if ($company !== null && ($company->name !== $clean['companyName'] || $company->status === 'prospect')) {
                $this->repo->saveCompany(new SaleSailCompanyDTO(
                    $company->id, $company->tenantId, $clean['companyName'], $company->website, $company->industry,
                    $company->phone, $company->city, $company->country,
                    $clean['status'] === 'qualified' ? 'active' : $company->status,
                    $company->source, $company->description, $company->convertedOrganisationId, $company->convertedAt,
                    $company->createdAt, $now
                ));
            }
        }
        $contactId = $existing->contactId;
        if ($contactId === null) {
            $contactId = $this->findOrCreateContact($tenantId, $companyId, $clean['contactName'], $clean['email'], $clean['phone'], $clean['jobTitle'], $clean['source'], $now)->id;
        } else {
            $contact = $this->repo->findContact($tenantId, $contactId);
            if ($contact !== null) {
                $this->repo->saveContact(new SaleSailContactDTO(
                    $contact->id, $contact->tenantId, $companyId, $clean['contactName'], $clean['email'],
                    $clean['phone'], $clean['jobTitle'], $contact->notes, $contact->source,
                    $contact->convertedContactId, $contact->convertedAt, $contact->createdAt, $now
                ));
            }
        }
        $lead = new SaleSailLeadDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            companyId: $companyId,
            contactId: $contactId,
            companyName: $clean['companyName'],
            contactName: $clean['contactName'],
            email: $clean['email'],
            phone: $clean['phone'],
            jobTitle: $clean['jobTitle'],
            source: $clean['source'],
            status: $clean['status'],
            rating: $clean['rating'],
            ownerId: $clean['ownerId'],
            estimatedValue: $clean['estimatedValue'],
            currency: $clean['currency'],
            notes: $clean['notes'],
            nextStep: $clean['nextStep'],
            checklist: $this->existingChecklist($input) ?: $existing->checklist,
            convertedOrganisationId: $existing->convertedOrganisationId,
            convertedContactId: $existing->convertedContactId,
            convertedContractId: $existing->convertedContractId,
            convertedOpportunityId: $existing->convertedOpportunityId,
            convertedAt: $existing->convertedAt,
            lastContactAt: $existing->lastContactAt,
            createdAt: $existing->createdAt,
            updatedAt: $now,
        );
        $this->repo->saveLead($lead);
        return $this->leadDetail($lead);
    }

    /** @return array<string, mixed> */
    public function deleteLead(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $lead = $this->findLeadOrFail($ctx, $id);
        if ($lead->status === 'converted') {
            throw HttpException::conflict('Converted leads are kept as an audit trail to their Tiny Tickets customer records.', 'lead_already_converted');
        }
        foreach ($this->repo->opportunitiesForTenant($ctx->tenant->id) as $opportunity) {
            if ($opportunity->leadId === $lead->id) {
                throw HttpException::conflict('Delete or unlink this lead’s opportunities before deleting the lead.', 'sale_sail_lead_in_use');
            }
        }
        foreach ($this->repo->activitiesForTenant($ctx->tenant->id) as $activity) {
            if ($activity->leadId === $lead->id) {
                $this->repo->deleteActivity($ctx->tenant->id, $activity->id);
            }
        }
        $this->repo->deleteLead($ctx->tenant->id, $lead->id);
        return ['deleted' => true, 'id' => $lead->id];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function leadChecklist(AuthContextDTO $ctx, string $id, string $itemId, array $input): array
    {
        $this->requireManage($ctx);
        $lead = $this->findLeadOrFail($ctx, $id);
        if ($lead->status === 'converted') {
            throw HttpException::conflict('Converted leads can no longer change their checklist.', 'lead_already_converted');
        }
        $template = $this->checklistTemplate();
        if (!in_array($itemId, array_column($template, 'id'), true)) {
            throw HttpException::validation(['itemId' => 'Select a valid checklist step.']);
        }
        $checklist = $lead->checklist;
        $checklist[$itemId] = Input::bool($input['done'] ?? true, true);
        $lead->checklist = $checklist;
        $lead->updatedAt = Dates::now();
        $this->repo->saveLead($lead);
        return $this->leadDetail($lead);
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,counts:array<string,int>} */
    public function opportunities(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->opportunitiesForTenant($ctx->tenant->id);
        $counts = array_fill_keys(SaleSailOpportunityDTO::STAGES, 0);
        foreach ($items as $opportunity) {
            $counts[$opportunity->stage] = ($counts[$opportunity->stage] ?? 0) + 1;
        }
        $stage = strtolower(trim((string) ($params['stage'] ?? '')));
        if ($stage !== '' && $stage !== 'all') {
            $items = array_values(array_filter($items, static fn (SaleSailOpportunityDTO $o): bool => $o->stage === $stage));
        }
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailOpportunityDTO $o): bool => str_contains(mb_strtolower($o->name . ' ' . $o->companyName . ' ' . $o->contactName . ' ' . $o->email), $search)));
        }
        usort($items, static fn (SaleSailOpportunityDTO $a, SaleSailOpportunityDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        return ['items' => array_map(fn (SaleSailOpportunityDTO $o): array => $this->opportunityView($o), $items), 'total' => count($items), 'counts' => $counts];
    }

    /** @return array<string, mixed> */
    public function opportunityShow(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $opportunity = $this->findOpportunityOrFail($ctx, $id);
        return $this->opportunityDetail($opportunity);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createOpportunity(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateOpportunity($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $opportunity = new SaleSailOpportunityDTO(
            id: Ids::new('sso'),
            tenantId: $ctx->tenant->id,
            leadId: $clean['leadId'],
            name: $clean['name'],
            companyName: $clean['companyName'],
            contactName: $clean['contactName'],
            email: $clean['email'],
            stage: $clean['stage'],
            amount: $clean['amount'],
            currency: $clean['currency'],
            probability: $clean['probability'],
            expectedCloseDate: $clean['expectedCloseDate'],
            ownerId: $clean['ownerId'],
            nextStep: $clean['nextStep'],
            notes: $clean['notes'],
            lostReason: $clean['lostReason'],
            checklist: $this->existingChecklist($input),
            closedAt: in_array($clean['stage'], SaleSailOpportunityDTO::CLOSED_STAGES, true) ? $now : null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveOpportunity($opportunity);
        return $this->opportunityDetail($opportunity);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateOpportunity(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findOpportunityOrFail($ctx, $id);
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateOpportunity($ctx, $merged, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $closed = in_array($clean['stage'], SaleSailOpportunityDTO::CLOSED_STAGES, true);
        $closedAt = $closed ? ($existing->closedAt ?? $now) : null;
        if ($existing->stage !== $clean['stage'] && in_array($existing->stage, SaleSailOpportunityDTO::CLOSED_STAGES, true)) {
            $closedAt = $closed ? $now : null;
        }
        $opportunity = new SaleSailOpportunityDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            leadId: $clean['leadId'],
            name: $clean['name'],
            companyName: $clean['companyName'],
            contactName: $clean['contactName'],
            email: $clean['email'],
            stage: $clean['stage'],
            amount: $clean['amount'],
            currency: $clean['currency'],
            probability: $clean['probability'],
            expectedCloseDate: $clean['expectedCloseDate'],
            ownerId: $clean['ownerId'],
            nextStep: $clean['nextStep'],
            notes: $clean['notes'],
            lostReason: $clean['lostReason'],
            checklist: $this->existingChecklist($input) ?: $existing->checklist,
            closedAt: $closedAt,
            createdAt: $existing->createdAt,
            updatedAt: $now,
        );
        $this->repo->saveOpportunity($opportunity);
        return $this->opportunityDetail($opportunity);
    }

    /** @return array<string, mixed> */
    public function deleteOpportunity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $opportunity = $this->findOpportunityOrFail($ctx, $id);
        foreach ($this->repo->leadsForTenant($ctx->tenant->id) as $lead) {
            if ($lead->convertedOpportunityId === $opportunity->id) {
                throw HttpException::conflict('This opportunity is linked to a converted lead and must be kept as an audit trail.', 'lead_already_converted');
            }
        }
        foreach ($this->repo->activitiesForTenant($ctx->tenant->id) as $activity) {
            if ($activity->opportunityId === $opportunity->id) {
                $this->repo->deleteActivity($ctx->tenant->id, $activity->id);
            }
        }
        $this->repo->deleteOpportunity($ctx->tenant->id, $opportunity->id);
        return ['deleted' => true, 'id' => $opportunity->id];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function opportunityChecklist(AuthContextDTO $ctx, string $id, string $itemId, array $input): array
    {
        $this->requireManage($ctx);
        $opportunity = $this->findOpportunityOrFail($ctx, $id);
        $template = $this->checklistTemplate();
        if (!in_array($itemId, array_column($template, 'id'), true)) {
            throw HttpException::validation(['itemId' => 'Select a valid checklist step.']);
        }
        $checklist = $opportunity->checklist;
        $checklist[$itemId] = Input::bool($input['done'] ?? true, true);
        $opportunity->checklist = $checklist;
        $opportunity->updatedAt = Dates::now();
        $this->repo->saveOpportunity($opportunity);
        return $this->opportunityDetail($opportunity);
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function companies(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->companiesForTenant($ctx->tenant->id);
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailCompanyDTO $c): bool => str_contains(mb_strtolower($c->name . ' ' . $c->industry . ' ' . $c->city . ' ' . $c->country), $search)));
        }
        usort($items, static fn (SaleSailCompanyDTO $a, SaleSailCompanyDTO $b): int => strnatcasecmp($a->name, $b->name));
        $contactCounts = [];
        foreach ($this->repo->contactsForTenant($ctx->tenant->id) as $contact) {
            if ($contact->companyId !== null) {
                $contactCounts[$contact->companyId] = ($contactCounts[$contact->companyId] ?? 0) + 1;
            }
        }
        return ['items' => array_map(fn (SaleSailCompanyDTO $c): array => $this->companyView($c, $contactCounts[$c->id] ?? 0), $items), 'total' => count($items)];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createCompany(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateCompany($input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $company = new SaleSailCompanyDTO(
            Ids::new('ssc'), $ctx->tenant->id, $clean['name'], $clean['website'], $clean['industry'],
            $clean['phone'], $clean['city'], $clean['country'], $clean['status'], 'manual', $clean['description'],
            null, null, $now, $now
        );
        $this->repo->saveCompany($company);
        return $this->companyView($company);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateCompany(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->repo->findCompany($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Company not found.', 'sale_sail_company_not_found');
        }
        if ($existing->convertedOrganisationId !== null) {
            throw HttpException::conflict('Converted companies stay linked to their Tiny Tickets customer record and can no longer be edited here.', 'sale_sail_company_converted');
        }
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateCompany($merged, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $company = new SaleSailCompanyDTO(
            $existing->id, $existing->tenantId, $clean['name'], $clean['website'], $clean['industry'],
            $clean['phone'], $clean['city'], $clean['country'], $clean['status'], $existing->source, $clean['description'],
            $existing->convertedOrganisationId, $existing->convertedAt, $existing->createdAt, Dates::now()
        );
        $this->repo->saveCompany($company);
        return $this->companyView($company);
    }

    /** @return array<string, mixed> */
    public function deleteCompany(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $company = $this->repo->findCompany($ctx->tenant->id, $id);
        if ($company === null) {
            throw HttpException::notFound('Company not found.', 'sale_sail_company_not_found');
        }
        foreach ($this->repo->contactsForTenant($ctx->tenant->id) as $contact) {
            if ($contact->companyId === $company->id) {
                throw HttpException::conflict('Remove or reassign the contacts linked to this company first.', 'sale_sail_company_in_use');
            }
        }
        foreach ($this->repo->leadsForTenant($ctx->tenant->id) as $lead) {
            if ($lead->companyId === $company->id) {
                throw HttpException::conflict('Delete or reassign the leads linked to this company first.', 'sale_sail_company_in_use');
            }
        }
        $this->repo->deleteCompany($ctx->tenant->id, $company->id);
        return ['deleted' => true, 'id' => $company->id];
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function contacts(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->contactsForTenant($ctx->tenant->id);
        $companies = $this->companyNames($ctx->tenant->id);
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailContactDTO $c): bool => str_contains(mb_strtolower($c->name . ' ' . $c->email . ' ' . $c->jobTitle), $search)));
        }
        usort($items, static fn (SaleSailContactDTO $a, SaleSailContactDTO $b): int => strnatcasecmp($a->name, $b->name));
        return ['items' => array_map(fn (SaleSailContactDTO $c): array => $this->contactView($c, $companies), $items), 'total' => count($items)];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createContact(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateContact($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $contact = new SaleSailContactDTO(
            Ids::new('ssp'), $ctx->tenant->id, $clean['companyId'], $clean['name'], $clean['email'],
            $clean['phone'], $clean['jobTitle'], $clean['notes'], 'manual', null, null, $now, $now
        );
        $this->repo->saveContact($contact);
        return $this->contactView($contact, $this->companyNames($ctx->tenant->id));
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateContact(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->repo->findContact($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Contact not found.', 'sale_sail_contact_not_found');
        }
        if ($existing->convertedContactId !== null) {
            throw HttpException::conflict('Converted contacts stay linked to their Tiny Tickets customer record and can no longer be edited here.', 'sale_sail_contact_converted');
        }
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateContact($ctx, $merged, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $contact = new SaleSailContactDTO(
            $existing->id, $existing->tenantId, $clean['companyId'], $clean['name'], $clean['email'],
            $clean['phone'], $clean['jobTitle'], $clean['notes'], $existing->source,
            $existing->convertedContactId, $existing->convertedAt, $existing->createdAt, Dates::now()
        );
        $this->repo->saveContact($contact);
        return $this->contactView($contact, $this->companyNames($ctx->tenant->id));
    }

    /** @return array<string, mixed> */
    public function deleteContact(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $contact = $this->repo->findContact($ctx->tenant->id, $id);
        if ($contact === null) {
            throw HttpException::notFound('Contact not found.', 'sale_sail_contact_not_found');
        }
        if ($contact->convertedContactId !== null) {
            throw HttpException::conflict('Converted contacts stay linked to their Tiny Tickets customer record.', 'sale_sail_contact_converted');
        }
        foreach ($this->repo->leadsForTenant($ctx->tenant->id) as $lead) {
            if ($lead->contactId === $contact->id) {
                throw HttpException::conflict('Delete or reassign the leads linked to this contact first.', 'sale_sail_contact_in_use');
            }
        }
        $this->repo->deleteContact($ctx->tenant->id, $contact->id);
        return ['deleted' => true, 'id' => $contact->id];
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function activities(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->activitiesForTenant($ctx->tenant->id);
        $leadId = trim((string) ($params['leadId'] ?? ''));
        $opportunityId = trim((string) ($params['opportunityId'] ?? ''));
        $type = trim((string) ($params['type'] ?? ''));
        if ($leadId !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailActivityDTO $a): bool => $a->leadId === $leadId));
        }
        if ($opportunityId !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailActivityDTO $a): bool => $a->opportunityId === $opportunityId));
        }
        if ($type !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailActivityDTO $a): bool => $a->type === $type));
        }
        usort($items, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        $leadLabels = [];
        foreach ($this->repo->leadsForTenant($ctx->tenant->id) as $lead) {
            $leadLabels[$lead->id] = $lead->companyName . ' · ' . $lead->contactName;
        }
        $opportunityLabels = [];
        foreach ($this->repo->opportunitiesForTenant($ctx->tenant->id) as $opportunity) {
            $opportunityLabels[$opportunity->id] = $opportunity->name;
        }
        return ['items' => array_map(fn (SaleSailActivityDTO $a): array => $this->activityView($a, $leadLabels, $opportunityLabels), $items), 'total' => count($items)];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createActivity(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateActivity($ctx, $input, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $activity = new SaleSailActivityDTO(
            Ids::new('ssa'), $ctx->tenant->id, $clean['leadId'], $clean['opportunityId'], $clean['type'],
            $clean['subject'], $clean['body'], $clean['direction'], $clean['dueAt'], $clean['completedAt'],
            $clean['ownerId'], 'manual', null, $now, $now
        );
        $this->repo->saveActivity($activity);
        if ($activity->leadId !== null) {
            $lead = $this->repo->findLead($ctx->tenant->id, $activity->leadId);
            if ($lead !== null) {
                if ($lead->status === 'new' && $activity->type !== 'note') {
                    $lead->status = 'working';
                }
                if ($activity->type === 'call' || $activity->type === 'email' || $activity->type === 'meeting') {
                    $lead->lastContactAt = $now;
                }
                $lead->updatedAt = $now;
                $this->repo->saveLead($lead);
            }
        }
        return $this->activityView($activity);
    }

    /** @return array<string, mixed> */
    public function completeActivity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $activity = $this->repo->findActivity($ctx->tenant->id, $id);
        if ($activity === null) {
            throw HttpException::notFound('Activity not found.', 'sale_sail_activity_not_found');
        }
        $activity->completedAt = $activity->completedAt ?? Dates::now();
        $activity->updatedAt = Dates::now();
        $this->repo->saveActivity($activity);
        return $this->activityView($activity);
    }

    /** @return array<string, mixed> */
    public function deleteActivity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $activity = $this->repo->findActivity($ctx->tenant->id, $id);
        if ($activity === null) {
            throw HttpException::notFound('Activity not found.', 'sale_sail_activity_not_found');
        }
        $this->repo->deleteActivity($ctx->tenant->id, $activity->id);
        return ['deleted' => true, 'id' => $activity->id];
    }

    /** @return array<string, mixed> */
    public function linkedCustomers(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $organisations = $this->customers->organisations($ctx);
        $contacts = $this->customers->contacts($ctx);
        $contracts = $this->customers->contracts($ctx);
        return [
            'organisations' => $organisations['items'],
            'contacts' => $contacts['items'],
            'contracts' => $contracts['items'],
            'counts' => [
                'organisations' => $organisations['total'],
                'contacts' => $contacts['total'],
                'contracts' => $contracts['total'],
            ],
            'source' => 'tiny_tickets',
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function transferLead(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        if (!$ctx->can('app:sale_sail:transfer')) {
            throw HttpException::forbidden('Your role cannot transfer leads into Tiny Tickets.', 'sale_sail_transfer_forbidden');
        }
        $lead = $this->findLeadOrFail($ctx, $id);
        if ($lead->status === 'converted' || $lead->convertedOrganisationId !== null) {
            throw HttpException::conflict('This lead has already been transferred into Tiny Tickets.', 'lead_already_converted');
        }
        if ($lead->status === 'disqualified') {
            throw HttpException::conflict('Disqualified leads cannot be transferred.', 'lead_disqualified');
        }
        $progress = $this->checklistProgress($lead->checklist, $this->checklistTemplate());
        if (!$progress['complete']) {
            throw new HttpException(409, 'checklist_incomplete', 'Finish the cold-call checklist before converting this lead to Tiny Tickets.', [
                'missing' => $progress['missing'],
            ]);
        }
        $errors = [];
        $transfer = $this->validateTransferInput($ctx, $lead, $input, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $createContract = $transfer['createContract'];
        $payload = [
            'companyName' => $lead->companyName,
            'contactName' => $lead->contactName,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'jobTitle' => $lead->jobTitle,
            'notes' => $lead->notes,
            'description' => 'Transferred from Sale Sail lead ' . $lead->id . '.',
            'createContract' => $createContract,
        ];
        if ($createContract) {
            $payload['contractName'] = $transfer['contractName'];
            $payload['contractReference'] = $transfer['contractReference'];
        }
        $transferred = $this->customers->transfer($ctx, $payload);

        $now = Dates::now();
        $tenantId = $ctx->tenant->id;
        $organisationId = (string) ($transferred['organisation']['id'] ?? '');
        $contactId = (string) ($transferred['contact']['id'] ?? '');
        $contractId = isset($transferred['contract']['id']) ? (string) $transferred['contract']['id'] : null;

        $company = $lead->companyId !== null ? $this->repo->findCompany($tenantId, $lead->companyId) : null;
        if ($company !== null) {
            $this->repo->saveCompany(new SaleSailCompanyDTO(
                $company->id, $company->tenantId, $company->name, $company->website, $company->industry,
                $company->phone, $company->city, $company->country, 'active', $company->source,
                $company->description, $organisationId, $now, $company->createdAt, $now
            ));
        }
        $contact = $lead->contactId !== null ? $this->repo->findContact($tenantId, $lead->contactId) : null;
        if ($contact !== null) {
            $this->repo->saveContact(new SaleSailContactDTO(
                $contact->id, $contact->tenantId, $contact->companyId, $contact->name, $contact->email,
                $contact->phone, $contact->jobTitle, $contact->notes, $contact->source,
                $contactId, $now, $contact->createdAt, $now
            ));
        }

        $stage = $transfer['stage'];
        $amount = $transfer['amount'];
        $probability = $transfer['probability'];
        $opportunity = new SaleSailOpportunityDTO(
            id: Ids::new('sso'),
            tenantId: $tenantId,
            leadId: $lead->id,
            name: $transfer['opportunityName'] !== '' ? $transfer['opportunityName'] : mb_substr($lead->companyName . ' — ' . $lead->contactName, 0, 160),
            companyName: $lead->companyName,
            contactName: $lead->contactName,
            email: $lead->email,
            stage: $stage,
            amount: $amount,
            currency: $lead->currency,
            probability: $probability,
            expectedCloseDate: $transfer['expectedCloseDate'],
            ownerId: $lead->ownerId,
            nextStep: $transfer['nextStep'] !== '' ? $transfer['nextStep'] : $lead->nextStep,
            notes: $lead->notes,
            lostReason: '',
            checklist: $lead->checklist,
            closedAt: in_array($stage, SaleSailOpportunityDTO::CLOSED_STAGES, true) ? $now : null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveOpportunity($opportunity);

        $lead->status = 'converted';
        $lead->convertedOrganisationId = $organisationId;
        $lead->convertedContactId = $contactId;
        $lead->convertedContractId = $contractId;
        $lead->convertedOpportunityId = $opportunity->id;
        $lead->convertedAt = $now;
        $lead->updatedAt = $now;
        $this->repo->saveLead($lead);

        return [
            'transferred' => true,
            'lead' => $this->leadDetail($lead),
            'opportunity' => $this->opportunityDetail($opportunity),
            'organisation' => $transferred['organisation'],
            'contact' => $transferred['contact'],
            'contract' => $transferred['contract'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public function reports(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        if (!$ctx->can('app:sale_sail:reports.view')) {
            throw HttpException::forbidden('Your role cannot view Sale Sail reports.', 'sale_sail_reports_forbidden');
        }
        $tenantId = $ctx->tenant->id;
        $leads = $this->repo->leadsForTenant($tenantId);
        $opportunities = $this->repo->opportunitiesForTenant($tenantId);
        $template = $this->checklistTemplate();

        $bySource = [];
        foreach ($leads as $lead) {
            $key = $lead->source !== '' ? $lead->source : 'unknown';
            $bySource[$key] ??= ['source' => $key, 'total' => 0, 'converted' => 0];
            $bySource[$key]['total']++;
            if ($lead->status === 'converted') {
                $bySource[$key]['converted']++;
            }
        }
        ksort($bySource);

        $pipeline = [];
        foreach (SaleSailOpportunityDTO::STAGES as $stage) {
            $pipeline[$stage] = ['stage' => $stage, 'count' => 0, 'byCurrency' => []];
        }
        $wonCount = 0;
        $lostCount = 0;
        $defaultCurrency = $this->defaultCurrency();
        foreach ($opportunities as $opportunity) {
            $currency = $opportunity->currency !== '' ? strtoupper($opportunity->currency) : $defaultCurrency;
            $pipeline[$opportunity->stage]['count']++;
            $pipeline[$opportunity->stage]['byCurrency'][$currency] ??= ['currency' => $currency, 'value' => 0.0, 'weighted' => 0.0];
            $pipeline[$opportunity->stage]['byCurrency'][$currency]['value'] += $opportunity->amount;
            if ($opportunity->stage === 'won') {
                $wonCount++;
            } elseif ($opportunity->stage === 'lost') {
                $lostCount++;
            } else {
                $pipeline[$opportunity->stage]['byCurrency'][$currency]['weighted'] += $opportunity->amount * $opportunity->probability / 100;
            }
        }
        foreach ($pipeline as &$row) {
            ksort($row['byCurrency']);
            $row['byCurrency'] = array_values(array_map(
                static fn (array $bucket): array => [
                    'currency' => $bucket['currency'],
                    'value' => round($bucket['value'], 2),
                    'weighted' => round($bucket['weighted'], 2),
                ],
                $row['byCurrency']
            ));
        }
        unset($row);

        $checklistDone = 0;
        $checklistTotal = 0;
        foreach ($leads as $lead) {
            $summary = $this->checklistProgress($lead->checklist, $template);
            $checklistDone += $summary['done'];
            $checklistTotal += $summary['total'];
        }
        $converted = count(array_filter($leads, static fn (SaleSailLeadDTO $lead): bool => $lead->status === 'converted'));

        return [
            'leads' => [
                'total' => count($leads),
                'converted' => $converted,
                'conversionRate' => count($leads) > 0 ? (int) round($converted * 100 / count($leads)) : 0,
                'bySource' => array_values($bySource),
            ],
            'pipeline' => array_values($pipeline),
            'opportunities' => [
                'total' => count($opportunities),
                'won' => $wonCount,
                'lost' => $lostCount,
                'winRate' => ($wonCount + $lostCount) > 0 ? (int) round($wonCount * 100 / ($wonCount + $lostCount)) : 0,
            ],
            'checklist' => [
                'done' => $checklistDone,
                'total' => $checklistTotal,
                'percent' => $checklistTotal > 0 ? (int) round($checklistDone * 100 / $checklistTotal) : 0,
            ],
        ];
    }

    /**
     * Accept a message from an inbound mail agent. Existing leads are matched by
     * sender email and get an inbound email activity; unknown senders become a
     * new isolated company/contact/lead. Message-ID de-duplicates retries.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function inbound(AuthContextDTO $ctx, array $input): array
    {
        if (!$ctx->can('app:sale_sail:inbound.receive') && !$ctx->can('core:mail.agent')) {
            throw HttpException::forbidden('This endpoint requires a Sale Sail inbound mail gateway token.', 'sale_sail_inbound_forbidden');
        }
        $rawFrom = trim((string) ($input['from'] ?? $input['fromEmail'] ?? ''));
        $fromName = trim((string) ($input['fromName'] ?? ''));
        $email = strtolower($rawFrom);
        if (preg_match('/^(.*)<([^<>]+)>$/', $rawFrom, $m) === 1) {
            $fromName = $fromName !== '' ? $fromName : trim($m[1], " \t\"'");
            $email = strtolower(trim($m[2]));
        }
        $subject = trim((string) ($input['subject'] ?? ''));
        $body = trim((string) ($input['body'] ?? $input['text'] ?? ''));
        $errors = [];
        if (!Input::isEmail($email)) {
            $errors['from'] = 'Enter a valid sender email address.';
        }
        if ($body === '') {
            $errors['body'] = 'The inbound message body is required.';
        }
        if (mb_strlen($body) > 20000) {
            $body = mb_substr($body, 0, 20000);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $externalId = trim((string) ($input['messageId'] ?? $input['externalId'] ?? ''));
        $externalId = $externalId !== '' ? mb_substr($externalId, 0, 500) : null;
        if ($externalId !== null) {
            $existingActivity = $this->repo->findActivityByExternalId($ctx->tenant->id, $externalId);
            if ($existingActivity !== null) {
                return [
                    'status' => 'duplicate',
                    'reason' => 'duplicate_message_id',
                    'leadId' => $existingActivity->leadId,
                    'activityId' => $existingActivity->id,
                ];
            }
        }

        $now = Dates::now();
        $tenantId = $ctx->tenant->id;
        $createdLead = false;
        $lead = $this->repo->findLeadByEmail($tenantId, $email);
        if ($lead === null) {
            $domain = substr(strrchr($email, '@') ?: '', 1);
            $companyName = trim((string) ($input['companyName'] ?? ''));
            if ($companyName === '') {
                $label = $fromName !== '' ? $fromName . ' / ' : '';
                $companyName = $label . ($domain !== '' ? $domain : 'Inbound prospect');
            }
            $companyName = mb_substr($companyName, 0, 160);
            $contactName = mb_substr($fromName !== '' ? $fromName : strstr($email, '@', true), 0, 120);
            $company = $this->findOrCreateCompany($tenantId, $companyName, 'inbound_email', $now);
            $contact = $this->findOrCreateContact($tenantId, $company->id, $contactName, $email, '', '', 'inbound_email', $now);
            $lead = new SaleSailLeadDTO(
                id: Ids::new('ssl'),
                tenantId: $tenantId,
                companyId: $company->id,
                contactId: $contact->id,
                companyName: $company->name,
                contactName: $contactName,
                email: $email,
                phone: '',
                jobTitle: '',
                source: 'inbound_email',
                status: 'new',
                rating: 'warm',
                ownerId: null,
                estimatedValue: 0.0,
                currency: $this->defaultCurrency(),
                notes: $subject !== '' ? 'Inbound enquiry: ' . $subject : 'Inbound email enquiry.',
                nextStep: 'Reply to inbound email and qualify the enquiry.',
                checklist: [],
                createdAt: $now,
                updatedAt: $now,
            );
            $createdLead = true;
        } elseif ($lead->status === 'new') {
            $lead->status = 'working';
        }
        $opportunityId = null;
        foreach ($this->repo->opportunitiesForTenant($tenantId) as $opportunity) {
            if ($opportunity->leadId === $lead->id && !in_array($opportunity->stage, SaleSailOpportunityDTO::CLOSED_STAGES, true)) {
                $opportunityId = $opportunity->id;
                break;
            }
        }
        $activity = new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $tenantId,
            leadId: $lead->id,
            opportunityId: $opportunityId,
            type: 'email',
            subject: mb_substr($subject !== '' ? $subject : '(no subject)', 0, 200),
            body: mb_substr($body, 0, 5000),
            direction: 'inbound',
            dueAt: null,
            completedAt: $now,
            ownerId: $lead->ownerId,
            source: 'inbound_email',
            externalId: $externalId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveActivity($activity);
        $lead->lastContactAt = $now;
        $lead->updatedAt = $now;
        $this->repo->saveLead($lead);

        return [
            'status' => 'accepted',
            'createdLead' => $createdLead,
            'leadId' => $lead->id,
            'activityId' => $activity->id,
            'lead' => $this->leadView($lead),
        ];
    }

    /** @param array<string, mixed> $input */
    private function validateLead(AuthContextDTO $ctx, array $input, ?SaleSailLeadDTO $existing, array &$errors): array
    {
        $companyName = trim((string) ($input['companyName'] ?? ''));
        if (mb_strlen($companyName) < 2 || mb_strlen($companyName) > 160) {
            $errors['companyName'] = 'Company name must be between 2 and 160 characters.';
        }
        $contactName = trim((string) ($input['contactName'] ?? ''));
        if (mb_strlen($contactName) < 2 || mb_strlen($contactName) > 120) {
            $errors['contactName'] = 'Contact name must be between 2 and 120 characters.';
        }
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if (!Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid contact email address.';
        }
        $phone = trim((string) ($input['phone'] ?? ''));
        if (mb_strlen($phone) > 60) {
            $errors['phone'] = 'Phone must be 60 characters or fewer.';
        }
        $jobTitle = trim((string) ($input['jobTitle'] ?? ''));
        if (mb_strlen($jobTitle) > 100) {
            $errors['jobTitle'] = 'Job title must be 100 characters or fewer.';
        }
        $source = strtolower(trim((string) ($input['source'] ?? 'manual')));
        if (!in_array($source, $this->sourceOptions(), true)) {
            $errors['source'] = 'Select a valid lead source.';
        }
        $status = strtolower(trim((string) ($input['status'] ?? $existing?->status ?? 'new')));
        if (!in_array($status, SaleSailLeadDTO::STATUSES, true) || $status === 'converted') {
            $errors['status'] = 'Select new, working, qualified or disqualified.';
        }
        $rating = strtolower(trim((string) ($input['rating'] ?? $existing?->rating ?? 'warm')));
        if (!in_array($rating, SaleSailLeadDTO::RATINGS, true)) {
            $errors['rating'] = 'Select hot, warm or cold.';
        }
        $rawOwnerId = $input['ownerId'] ?? ($existing?->ownerId ?? '');
        $ownerId = $this->validateOwner($ctx, $rawOwnerId, $errors, $existing?->ownerId === $rawOwnerId && $existing?->ownerId !== null);
        $estimatedValue = 0.0;
        $rawValue = $input['estimatedValue'] ?? 0;
        if ($rawValue !== '' && $rawValue !== null) {
            if (!is_numeric($rawValue) || (float) $rawValue < 0 || (float) $rawValue > 1_000_000_000_000) {
                $errors['estimatedValue'] = 'Estimated value must be a positive number.';
            } else {
                $estimatedValue = round((float) $rawValue, 2);
            }
        }
        $currency = $this->validateCurrency($input['currency'] ?? ($existing?->currency ?? null), $errors);
        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 5000) {
            $errors['notes'] = 'Notes must be 5000 characters or fewer.';
        }
        $nextStep = trim((string) ($input['nextStep'] ?? ''));
        if (mb_strlen($nextStep) > 300) {
            $errors['nextStep'] = 'Next step must be 300 characters or fewer.';
        }
        return [
            'companyName' => $companyName,
            'contactName' => $contactName,
            'email' => $email,
            'phone' => $phone,
            'jobTitle' => $jobTitle,
            'source' => $source,
            'status' => $status,
            'rating' => $rating,
            'ownerId' => $ownerId,
            'estimatedValue' => $estimatedValue,
            'currency' => $currency,
            'notes' => $notes,
            'nextStep' => $nextStep,
        ];
    }

    /** @param array<string, mixed> $input */
    private function validateOpportunity(AuthContextDTO $ctx, array $input, ?SaleSailOpportunityDTO $existing, array &$errors): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 160) {
            $errors['name'] = 'Opportunity name must be between 2 and 160 characters.';
        }
        $companyName = trim((string) ($input['companyName'] ?? ''));
        if (mb_strlen($companyName) < 2 || mb_strlen($companyName) > 160) {
            $errors['companyName'] = 'Company name must be between 2 and 160 characters.';
        }
        $contactName = trim((string) ($input['contactName'] ?? ''));
        if (mb_strlen($contactName) > 120) {
            $errors['contactName'] = 'Contact name must be 120 characters or fewer.';
        }
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($email !== '' && !Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid contact email address.';
        }
        $stage = strtolower(trim((string) ($input['stage'] ?? 'prospecting')));
        if (!in_array($stage, SaleSailOpportunityDTO::STAGES, true)) {
            $errors['stage'] = 'Select a valid opportunity stage.';
        }
        $amount = 0.0;
        $rawAmount = $input['amount'] ?? 0;
        if ($rawAmount !== '' && $rawAmount !== null) {
            if (!is_numeric($rawAmount) || (float) $rawAmount < 0 || (float) $rawAmount > 1_000_000_000_000) {
                $errors['amount'] = 'Amount must be a positive number.';
            } else {
                $amount = round((float) $rawAmount, 2);
            }
        }
        $currency = $this->validateCurrency($input['currency'] ?? ($existing?->currency ?? null), $errors);
        $probability = null;
        $rawProbability = $input['probability'] ?? null;
        if ($rawProbability === '' || $rawProbability === null) {
            $probability = $this->probabilityForStage($stage);
        } elseif (!is_numeric($rawProbability) || (float) $rawProbability < 0 || (float) $rawProbability > 100) {
            $errors['probability'] = 'Probability must be between 0 and 100.';
        } else {
            $probability = (int) round((float) $rawProbability);
        }
        $expectedCloseDate = $this->normaliseDate($input['expectedCloseDate'] ?? null);
        if (($input['expectedCloseDate'] ?? '') !== '' && $input['expectedCloseDate'] !== null && $expectedCloseDate === null) {
            $errors['expectedCloseDate'] = 'Enter a valid expected close date (YYYY-MM-DD).';
        }
        $leadId = trim((string) ($input['leadId'] ?? ''));
        if ($leadId !== '') {
            $linkedLead = $this->repo->findLead($ctx->tenant->id, $leadId);
            if ($linkedLead === null) {
                $errors['leadId'] = 'Select an existing Sale Sail lead.';
            } elseif ($linkedLead->status === 'converted' && $existing?->leadId !== $linkedLead->id) {
                $errors['leadId'] = 'Converted leads cannot be linked to new opportunities.';
            }
        }
        $rawOwnerId = $input['ownerId'] ?? ($existing?->ownerId ?? '');
        $ownerId = $this->validateOwner($ctx, $rawOwnerId, $errors, $existing?->ownerId === $rawOwnerId && $existing?->ownerId !== null);
        $nextStep = trim((string) ($input['nextStep'] ?? ''));
        if (mb_strlen($nextStep) > 300) {
            $errors['nextStep'] = 'Next step must be 300 characters or fewer.';
        }
        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 5000) {
            $errors['notes'] = 'Notes must be 5000 characters or fewer.';
        }
        $lostReason = trim((string) ($input['lostReason'] ?? ''));
        if (mb_strlen($lostReason) > 500) {
            $errors['lostReason'] = 'Lost reason must be 500 characters or fewer.';
        }
        return [
            'leadId' => $leadId !== '' ? $leadId : null,
            'name' => $name,
            'companyName' => $companyName,
            'contactName' => $contactName,
            'email' => $email,
            'stage' => $stage,
            'amount' => $amount,
            'currency' => $currency,
            'probability' => $probability ?? 10,
            'expectedCloseDate' => $expectedCloseDate,
            'ownerId' => $ownerId,
            'nextStep' => $nextStep,
            'notes' => $notes,
            'lostReason' => $lostReason,
        ];
    }

    /** @param array<string, mixed> $input */
    private function validateCompany(array $input, ?SaleSailCompanyDTO $existing, array &$errors): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 160) {
            $errors['name'] = 'Company name must be between 2 and 160 characters.';
        }
        $website = trim((string) ($input['website'] ?? ''));
        if ($website !== '') {
            $scheme = strtolower((string) (parse_url($website, PHP_URL_SCHEME) ?? ''));
            if (filter_var($website, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                $errors['website'] = 'Enter a valid http(s) website URL.';
            }
        }
        if (mb_strlen($website) > 200) {
            $errors['website'] = 'Website must be 200 characters or fewer.';
        }
        $texts = [];
        foreach (['industry' => 80, 'phone' => 60, 'city' => 80, 'country' => 80] as $key => $max) {
            $value = trim((string) ($input[$key] ?? ''));
            if (mb_strlen($value) > $max) {
                $errors[$key] = ucfirst($key) . " must be {$max} characters or fewer.";
            }
            $texts[$key] = $value;
        }
        $status = strtolower(trim((string) ($input['status'] ?? 'prospect')));
        if (!in_array($status, ['prospect', 'active', 'dormant'], true)) {
            $errors['status'] = 'Select prospect, active or dormant.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 2000) {
            $errors['description'] = 'Description must be 2000 characters or fewer.';
        }
        return [
            'name' => $name,
            'website' => $website,
            'industry' => $texts['industry'],
            'phone' => $texts['phone'],
            'city' => $texts['city'],
            'country' => $texts['country'],
            'status' => $status,
            'description' => $description,
        ];
    }

    /** @param array<string, mixed> $input */
    private function validateContact(AuthContextDTO $ctx, array $input, ?SaleSailContactDTO $existing, array &$errors): array
    {
        $companyId = trim((string) ($input['companyId'] ?? ''));
        if ($companyId !== '' && $this->repo->findCompany($ctx->tenant->id, $companyId) === null) {
            $errors['companyId'] = 'Select an existing Sale Sail company.';
        }
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Contact name must be between 2 and 120 characters.';
        }
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($email !== '' && !Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        if ($email !== '') {
            foreach ($this->repo->contactsForTenant($ctx->tenant->id) as $contact) {
                if ($contact->id !== $existing?->id && $contact->email === $email) {
                    $errors['email'] = 'Another Sale Sail contact already uses this email.';
                    break;
                }
            }
        }
        $phone = trim((string) ($input['phone'] ?? ''));
        if (mb_strlen($phone) > 60) {
            $errors['phone'] = 'Phone must be 60 characters or fewer.';
        }
        $jobTitle = trim((string) ($input['jobTitle'] ?? ''));
        if (mb_strlen($jobTitle) > 100) {
            $errors['jobTitle'] = 'Job title must be 100 characters or fewer.';
        }
        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 2000) {
            $errors['notes'] = 'Notes must be 2000 characters or fewer.';
        }
        return [
            'companyId' => $companyId !== '' ? $companyId : null,
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'jobTitle' => $jobTitle,
            'notes' => $notes,
        ];
    }

    /** @param array<string, mixed> $input */
    private function validateActivity(AuthContextDTO $ctx, array $input, array &$errors): array
    {
        $type = strtolower(trim((string) ($input['type'] ?? 'note')));
        if (!in_array($type, SaleSailActivityDTO::TYPES, true)) {
            $errors['type'] = 'Select call, email, meeting, note or task.';
        }
        $subject = trim((string) ($input['subject'] ?? ''));
        if ($subject === '') {
            $errors['subject'] = 'Enter a subject for the activity.';
        } elseif (mb_strlen($subject) > 200) {
            $errors['subject'] = 'Subject must be 200 characters or fewer.';
        }
        $body = trim((string) ($input['body'] ?? ''));
        if (mb_strlen($body) > 5000) {
            $errors['body'] = 'Body must be 5000 characters or fewer.';
        }
        $leadId = trim((string) ($input['leadId'] ?? ''));
        $opportunityId = trim((string) ($input['opportunityId'] ?? ''));
        if ($leadId !== '' && $this->repo->findLead($ctx->tenant->id, $leadId) === null) {
            $errors['leadId'] = 'Select an existing Sale Sail lead.';
        }
        if ($opportunityId !== '' && $this->repo->findOpportunity($ctx->tenant->id, $opportunityId) === null) {
            $errors['opportunityId'] = 'Select an existing Sale Sail opportunity.';
        }
        if ($leadId === '' && $opportunityId === '') {
            $errors['leadId'] = 'Link the activity to a lead or an opportunity.';
        }
        $direction = strtolower(trim((string) ($input['direction'] ?? '')));
        if (!in_array($direction, ['', 'inbound', 'outbound'], true)) {
            $errors['direction'] = 'Select inbound or outbound.';
        }
        $dueAt = $this->normaliseDate($input['dueAt'] ?? null);
        if (($input['dueAt'] ?? '') !== '' && $input['dueAt'] !== null && $dueAt === null) {
            $errors['dueAt'] = 'Enter a valid due date (YYYY-MM-DD).';
        }
        $completedAt = $this->normaliseDate($input['completedAt'] ?? null);
        if (($input['completedAt'] ?? '') !== '' && $input['completedAt'] !== null && $completedAt === null) {
            $errors['completedAt'] = 'Enter a valid completion date (YYYY-MM-DD).';
        }
        $ownerId = $this->validateOwner($ctx, $input['ownerId'] ?? '', $errors);
        return [
            'type' => $type,
            'subject' => $subject,
            'body' => $body,
            'leadId' => $leadId !== '' ? $leadId : null,
            'opportunityId' => $opportunityId !== '' ? $opportunityId : null,
            'direction' => $direction,
            'dueAt' => $dueAt,
            'completedAt' => $completedAt,
            'ownerId' => $ownerId,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, bool> */
    private function existingChecklist(array $input): array
    {
        $out = [];
        if (is_array($input['checklist'] ?? null)) {
            foreach ($input['checklist'] as $key => $value) {
                if (is_string($key) && $key !== '') {
                    $out[$key] = (bool) $value;
                }
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function leadDetail(SaleSailLeadDTO $lead): array
    {
        $tenantId = $lead->tenantId;
        $template = $this->checklistTemplate();
        $activities = array_values(array_filter(
            $this->repo->activitiesForTenant($tenantId),
            static fn (SaleSailActivityDTO $activity): bool => $activity->leadId === $lead->id
        ));
        usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        $opportunities = array_values(array_filter(
            $this->repo->opportunitiesForTenant($tenantId),
            static fn (SaleSailOpportunityDTO $o): bool => $o->leadId === $lead->id
        ));
        $progress = $this->checklistProgress($lead->checklist, $template);
        $leadLabels = [$lead->id => $lead->companyName . ' · ' . $lead->contactName];
        $opportunityLabels = [];
        foreach ($opportunities as $opportunity) {
            $opportunityLabels[$opportunity->id] = $opportunity->name;
        }
        return $this->leadView($lead) + [
            'checklistState' => $this->checklistItems($lead->checklist, $template) + [
                'complete' => $progress['complete'],
                'done' => $progress['done'],
                'total' => $progress['total'],
                'percent' => $progress['percent'],
                'missing' => $progress['missing'],
                'next' => $progress['next'],
            ],
            'activities' => array_map(fn (SaleSailActivityDTO $a): array => $this->activityView($a, $leadLabels, $opportunityLabels), $activities),
            'opportunities' => array_map(fn (SaleSailOpportunityDTO $o): array => $this->opportunityView($o), $opportunities),
            'transferReady' => $progress['complete'] && $lead->status !== 'converted' && $lead->status !== 'disqualified',
            'assistantPrompt' => $this->assistantPrompt($lead->status, $progress),
        ];
    }

    /** @return array<string, mixed> */
    private function leadView(SaleSailLeadDTO $lead): array
    {
        $template = $this->checklistTemplate();
        $progress = $this->checklistProgress($lead->checklist, $template);
        $row = $lead->toArray();
        $row['checklistDone'] = $progress['done'];
        $row['checklistTotal'] = $progress['total'];
        $row['checklistPercent'] = $progress['percent'];
        $row['checklistComplete'] = $progress['complete'];
        $row['checklistNext'] = $progress['next'];
        return $row;
    }

    /** @return array<string, mixed> */
    private function opportunityDetail(SaleSailOpportunityDTO $opportunity): array
    {
        $template = $this->checklistTemplate();
        $activities = array_values(array_filter(
            $this->repo->activitiesForTenant($opportunity->tenantId),
            static fn (SaleSailActivityDTO $activity): bool => $activity->opportunityId === $opportunity->id
        ));
        usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        $progress = $this->checklistProgress($opportunity->checklist, $template);
        $leadLabels = [];
        if ($opportunity->leadId !== null) {
            $lead = $this->repo->findLead($opportunity->tenantId, $opportunity->leadId);
            if ($lead !== null) {
                $leadLabels[$lead->id] = $lead->companyName . ' · ' . $lead->contactName;
            }
        }
        $opportunityLabels = [$opportunity->id => $opportunity->name];
        return $this->opportunityView($opportunity) + [
            'checklistState' => $this->checklistItems($opportunity->checklist, $template) + [
                'complete' => $progress['complete'],
                'done' => $progress['done'],
                'total' => $progress['total'],
                'percent' => $progress['percent'],
                'missing' => $progress['missing'],
                'next' => $progress['next'],
            ],
            'activities' => array_map(fn (SaleSailActivityDTO $a): array => $this->activityView($a, $leadLabels, $opportunityLabels), $activities),
            'weightedAmount' => round($opportunity->amount * $opportunity->probability / 100, 2),
        ];
    }

    /** @return array<string, mixed> */
    private function opportunityView(SaleSailOpportunityDTO $opportunity): array
    {
        $template = $this->checklistTemplate();
        $progress = $this->checklistProgress($opportunity->checklist, $template);
        $row = $opportunity->toArray();
        $row['checklistDone'] = $progress['done'];
        $row['checklistTotal'] = $progress['total'];
        $row['checklistPercent'] = $progress['percent'];
        $row['checklistComplete'] = $progress['complete'];
        $row['checklistNext'] = $progress['next'];
        $row['weightedAmount'] = round($opportunity->amount * $opportunity->probability / 100, 2);
        return $row;
    }

    /** @return array<string, mixed> */
    private function companyView(SaleSailCompanyDTO $company, ?int $contactCount = null): array
    {
        $row = $company->toArray();
        $row['contactCount'] = $contactCount ?? count(array_filter(
            $this->repo->contactsForTenant($company->tenantId),
            static fn (SaleSailContactDTO $c): bool => $c->companyId === $company->id
        ));
        $row['converted'] = $company->convertedOrganisationId !== null;
        return $row;
    }

    /** @param array<string, string> $companies @return array<string, mixed> */
    private function contactView(SaleSailContactDTO $contact, array $companies): array
    {
        $row = $contact->toArray();
        $row['companyName'] = $contact->companyId !== null ? ($companies[$contact->companyId] ?? '') : '';
        $row['converted'] = $contact->convertedContactId !== null;
        return $row;
    }

    /**
     * @param array<string, string>|null $leadLabels
     * @param array<string, string>|null $opportunityLabels
     * @return array<string, mixed>
     */
    private function activityView(SaleSailActivityDTO $activity, ?array $leadLabels = null, ?array $opportunityLabels = null): array
    {
        $row = $activity->toArray();
        $row['done'] = $activity->completedAt !== null;
        if ($activity->leadId !== null) {
            if ($leadLabels !== null) {
                $row['leadLabel'] = $leadLabels[$activity->leadId] ?? '';
            } else {
                $lead = $this->repo->findLead($activity->tenantId, $activity->leadId);
                $row['leadLabel'] = $lead !== null ? $lead->companyName . ' · ' . $lead->contactName : '';
            }
        } else {
            $row['leadLabel'] = '';
        }
        if ($activity->opportunityId !== null) {
            if ($opportunityLabels !== null) {
                $row['opportunityLabel'] = $opportunityLabels[$activity->opportunityId] ?? '';
            } else {
                $opportunity = $this->repo->findOpportunity($activity->tenantId, $activity->opportunityId);
                $row['opportunityLabel'] = $opportunity !== null ? $opportunity->name : '';
            }
        } else {
            $row['opportunityLabel'] = '';
        }
        return $row;
    }

    /**
     * @param array<string, bool> $checklist
     * @param array<int, array<string, mixed>> $template
     * @return array{items:array<int,array<string,mixed>>,done:int,total:int,percent:int,complete:bool,missing:string[],next:?string}
     */
    private function checklistProgress(array $checklist, array $template): array
    {
        $done = 0;
        $missing = [];
        $next = null;
        foreach ($template as $item) {
            $id = (string) $item['id'];
            if (!empty($checklist[$id])) {
                $done++;
            } else {
                $missing[] = $id;
                if ($next === null) {
                    $next = $id;
                }
            }
        }
        $total = count($template);
        return [
            'done' => $done,
            'total' => $total,
            'percent' => $total > 0 ? (int) round($done * 100 / $total) : 100,
            'complete' => $total > 0 && $done === $total,
            'missing' => $missing,
            'next' => $next,
        ];
    }

    /** @param array<string, bool> $checklist @param array<int, array<string, mixed>> $template @return array<string, mixed> */
    private function checklistItems(array $checklist, array $template): array
    {
        $items = [];
        foreach ($template as $item) {
            $items[] = $item + ['done' => !empty($checklist[(string) $item['id']])];
        }
        return ['items' => $items];
    }

    private function assistantPrompt(string $status, array $progress): string
    {
        if ($status === 'converted') {
            return 'Lead transferred to Tiny Tickets. Keep the opportunity moving through the pipeline.';
        }
        if ($status === 'disqualified') {
            return 'This lead is disqualified; record the reason in the notes and move on to the next call.';
        }
        if ($progress['complete']) {
            return 'Checklist complete — the lead is ready to convert and transfer into Tiny Tickets.';
        }
        foreach ($this->checklistTemplate() as $item) {
            if (($item['id'] ?? '') === $progress['next']) {
                return 'Next step: ' . $item['label'] . ' — ' . $item['hint'];
            }
        }
        return 'Work through the checklist before converting the lead.';
    }

    /** @return array<string, string> */
    private function companyNames(string $tenantId): array
    {
        $out = [];
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            $out[$company->id] = $company->name;
        }
        return $out;
    }

    private function findOrCreateCompany(string $tenantId, string $name, string $source, string $now): SaleSailCompanyDTO
    {
        $normalised = mb_strtolower(trim($name));
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            if (mb_strtolower(trim($company->name)) === $normalised) {
                return $company;
            }
        }
        $company = new SaleSailCompanyDTO(
            Ids::new('ssc'), $tenantId, trim($name), '', '', '', '', '', 'prospect', $source, '', null, null, $now, $now
        );
        $this->repo->saveCompany($company);
        return $company;
    }

    private function findOrCreateContact(string $tenantId, string $companyId, string $name, string $email, string $phone, string $jobTitle, string $source, string $now): SaleSailContactDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            if ($email !== '' && $contact->email === $email) {
                return $contact;
            }
        }
        $contact = new SaleSailContactDTO(
            Ids::new('ssp'), $tenantId, $companyId, trim($name), $email, trim($phone), trim($jobTitle), '', $source, null, null, $now, $now
        );
        $this->repo->saveContact($contact);
        return $contact;
    }

    private function probabilityForStage(string $stage): int
    {
        $raw = $this->config->get('saleSail', []);
        $map = is_array($raw) && is_array($raw['stageProbabilities'] ?? null) ? $raw['stageProbabilities'] : [];
        $value = $map[$stage] ?? null;
        if (is_numeric($value)) {
            return max(0, min(100, (int) $value));
        }
        return match ($stage) {
            'prospecting' => 10,
            'qualification' => 25,
            'proposal' => 50,
            'negotiation' => 75,
            'won' => 100,
            default => 0,
        };
    }

    private function normaliseDate(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            return null;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $text));
        return checkdate($month, $day, $year) ? $text : null;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     * @return array{opportunityName:string,stage:string,amount:float,probability:int,expectedCloseDate:?string,nextStep:string,createContract:bool,contractName:string,contractReference:string}
     */
    private function validateTransferInput(AuthContextDTO $ctx, SaleSailLeadDTO $lead, array $input, array &$errors): array
    {
        if (mb_strlen($lead->companyName) < 2 || mb_strlen($lead->companyName) > 120) {
            $errors['companyName'] = 'Company name must be between 2 and 120 characters to transfer this lead.';
        }
        $opportunityName = trim((string) ($input['opportunityName'] ?? ''));
        if ($opportunityName !== '' && (mb_strlen($opportunityName) < 2 || mb_strlen($opportunityName) > 160)) {
            $errors['opportunityName'] = 'Opportunity name must be between 2 and 160 characters.';
        }
        $stage = strtolower(trim((string) ($input['stage'] ?? 'qualification')));
        if ($stage === '') {
            $stage = 'qualification';
        }
        if (!in_array($stage, SaleSailOpportunityDTO::STAGES, true)) {
            $errors['stage'] = 'Select a valid opportunity stage.';
        }
        $rawAmount = $input['amount'] ?? null;
        if ($rawAmount === null || $rawAmount === '') {
            $amount = $lead->estimatedValue;
        } elseif (!is_numeric($rawAmount) || (float) $rawAmount < 0 || (float) $rawAmount > 1_000_000_000_000) {
            $errors['amount'] = 'Amount must be a positive number.';
            $amount = 0.0;
        } else {
            $amount = round((float) $rawAmount, 2);
        }
        $rawProbability = $input['probability'] ?? null;
        if ($rawProbability === null || $rawProbability === '') {
            $probability = $this->probabilityForStage($stage);
        } elseif (!is_numeric($rawProbability) || (float) $rawProbability < 0 || (float) $rawProbability > 100) {
            $errors['probability'] = 'Probability must be between 0 and 100.';
            $probability = 0;
        } else {
            $probability = (int) round((float) $rawProbability);
        }
        $expectedCloseDate = $this->normaliseDate($input['expectedCloseDate'] ?? null);
        if (($input['expectedCloseDate'] ?? '') !== '' && $input['expectedCloseDate'] !== null && $expectedCloseDate === null) {
            $errors['expectedCloseDate'] = 'Enter a valid expected close date (YYYY-MM-DD).';
        }
        $nextStep = trim((string) ($input['nextStep'] ?? ''));
        if (mb_strlen($nextStep) > 300) {
            $errors['nextStep'] = 'Next step must be 300 characters or fewer.';
        }
        $createContract = array_key_exists('createContract', $input) ? Input::bool($input['createContract'], false) : false;
        $contractName = '';
        $contractReference = '';
        if ($createContract) {
            $contractName = trim((string) ($input['contractName'] ?? ''));
            if ($contractName === '') {
                $contractName = $lead->companyName . ' agreement';
            }
            if (mb_strlen($contractName) < 2 || mb_strlen($contractName) > 120) {
                $errors['contractName'] = 'Contract name must be between 2 and 120 characters.';
            }
            $contractReference = trim((string) ($input['contractReference'] ?? ''));
            if ($contractReference !== '' && (mb_strlen($contractReference) < 2 || mb_strlen($contractReference) > 60)) {
                $errors['contractReference'] = 'Contract reference must be between 2 and 60 characters.';
            }
        }
        return [
            'opportunityName' => $opportunityName,
            'stage' => $stage,
            'amount' => $amount,
            'probability' => $probability,
            'expectedCloseDate' => $expectedCloseDate,
            'nextStep' => $nextStep,
            'createContract' => $createContract,
            'contractName' => $contractName,
            'contractReference' => $contractReference,
        ];
    }

    /** @param array<string, string> $errors */
    private function validateOwner(AuthContextDTO $ctx, mixed $rawOwnerId, array &$errors, bool $allowInactiveExisting = false): ?string
    {
        $ownerId = trim((string) ($rawOwnerId ?? ''));
        if ($ownerId === '') {
            return null;
        }
        if (mb_strlen($ownerId) > 80) {
            $errors['ownerId'] = 'Select a valid owner.';
            return null;
        }
        if ($this->users !== null) {
            $owner = $this->users->findById($ownerId);
            if ($owner === null || $owner->tenantId !== $ctx->tenant->id || (!$owner->active && !$allowInactiveExisting)) {
                $errors['ownerId'] = 'Select an active user from this tenant.';
                return null;
            }
        }
        return $ownerId;
    }

    /** @param array<string, string> $errors */
    private function validateCurrency(mixed $value, array &$errors): string
    {
        $currency = strtoupper(trim((string) ($value ?? '')));
        if ($currency === '') {
            $currency = $this->defaultCurrency();
        }
        $codes = $this->currencyCodes();
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1 || ($codes !== [] && !in_array($currency, $codes, true))) {
            $errors['currency'] = 'Select a valid currency.';
        }
        return $currency;
    }

    private function defaultCurrency(): string
    {
        $raw = $this->config->get('saleSail', []);
        $currency = is_array($raw) ? strtoupper(trim((string) ($raw['defaultCurrency'] ?? 'GBP'))) : 'GBP';
        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'GBP';
    }

    /** @return string[] */
    private function currencyCodes(): array
    {
        $rows = $this->config->get('currencies', []);
        $codes = [];
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['code']) && is_string($row['code'])) {
                    $codes[] = strtoupper(trim($row['code']));
                }
            }
        }
        if ($codes === []) {
            $codes = ['GBP', 'EUR', 'USD', 'CNY', 'JPY', 'CHF', 'AUD', 'CAD', 'INR', 'SGD'];
        }
        return array_values(array_unique(array_filter($codes)));
    }

    /** @return string[] */
    private function sourceOptions(): array
    {
        $raw = $this->config->get('saleSail', []);
        $sources = is_array($raw) && is_array($raw['sources'] ?? null) ? $raw['sources'] : [];
        $out = [];
        foreach ($sources as $source) {
            if (is_string($source) && trim($source) !== '') {
                $out[] = strtolower(trim($source));
            }
        }
        return $out !== [] ? array_values(array_unique($out)) : ['outbound_call', 'inbound_email', 'referral', 'web', 'event', 'manual'];
    }

    private function findLeadOrFail(AuthContextDTO $ctx, string $id): SaleSailLeadDTO
    {
        $lead = $this->repo->findLead($ctx->tenant->id, $id);
        if ($lead === null) {
            throw HttpException::notFound('Lead not found.', 'sale_sail_lead_not_found');
        }
        return $lead;
    }

    private function findOpportunityOrFail(AuthContextDTO $ctx, string $id): SaleSailOpportunityDTO
    {
        $opportunity = $this->repo->findOpportunity($ctx->tenant->id, $id);
        if ($opportunity === null) {
            throw HttpException::notFound('Opportunity not found.', 'sale_sail_opportunity_not_found');
        }
        return $opportunity;
    }

    private function canManage(AuthContextDTO $ctx): bool
    {
        return $ctx->can('app:sale_sail:manage');
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$ctx->can('app:sale_sail:view')) {
            throw HttpException::forbidden('You do not have permission to view Sale Sail records.', 'sale_sail_view_forbidden');
        }
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$this->canManage($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage Sale Sail records.', 'sale_sail_manage_forbidden');
        }
    }
}
