<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SaleSailCustomerApiClientInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCampaignDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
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
        private readonly ?SaleSailMailService $mail = null,
        private readonly ?WorkspacePluginService $plugins = null,
        private readonly ?AttachmentService $attachments = null,
        private readonly ?ApprovalPolicyService $approvalPolicy = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?DomainEventPipeline $domainEvents = null,
        private readonly ?GroupRepositoryInterface $groups = null,
    ) {
    }

    private ?RolePackRegistry $rolePacks = null;

    public function setRolePackRegistry(?RolePackRegistry $rolePacks): void
    {
        $this->rolePacks = $rolePacks;
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission);
    }

    private function authCan(AuthContextDTO $ctx, string $type, string $operation, mixed $object = null): bool
    {
        return $this->authorization !== null && $this->authorization->can($ctx, $type, $operation, $object);
    }

    private function authAccessMap(AuthContextDTO $ctx, string $type, array $object, array $operations): array
    {
        return SaleSailPolicies::accessMap($ctx, $type, $object, $operations);
    }

    public function canView(AuthContextDTO $ctx): bool
    {
        return $this->allows($ctx, 'app:sale_sail:view');
    }

    /** @return array<int, array{id:string,label:string}> */
    public function teamOptions(AuthContextDTO $ctx): array
    {
        if ($this->groups === null) {
            return [];
        }
        $canSeeAll = $this->canViewAll($ctx) || $ctx->tenantCan('app:sale_sail:assign');
        $out = [];
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            if (!$group->active) {
                continue;
            }
            if (!$canSeeAll && !$ctx->isTeamMember($group->id) && !SaleSailPolicies::teamAllowsManage($ctx, $group->id)) {
                continue;
            }
            $out[] = ['id' => $group->id, 'label' => $group->name];
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        return $out;
    }

    /** @return string[] */
    private function ownerTeamIdsForUser(?string $userId, string $tenantId): array
    {
        if ($userId === null || $userId === '' || $this->users === null || $this->groups === null) {
            return [];
        }
        $user = $this->users->findById($userId);
        if ($user === null || $user->tenantId !== $tenantId) {
            return [];
        }
        $active = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            if ($group->active) {
                $active[$group->id] = true;
            }
        }
        return array_values(array_filter($user->groupIds, static fn (string $id): bool => isset($active[$id])));
    }

    private function defaultTeamForOwner(AuthContextDTO $ctx, ?string $ownerId): ?string
    {
        $ownerId = $ownerId !== null && $ownerId !== '' ? $ownerId : ($ctx->user?->id ?? '');
        $teams = $this->ownerTeamIdsForUser($ownerId, $ctx->tenant->id);
        return count($teams) === 1 ? $teams[0] : null;
    }

    /** @param array<string, string> $errors */
    private function ownerTeamIdFromInput(AuthContextDTO $ctx, array $input, ?string $existing, array &$errors, ?string $ownerId = null): ?string
    {
        if (!array_key_exists('ownerTeamId', $input)) {
            if ($existing === null) {
                return $this->defaultTeamForOwner($ctx, $ownerId);
            }
            return $existing;
        }
        $raw = $input['ownerTeamId'];
        $ownerTeamId = null;
        if ($raw !== null && !(is_string($raw) && trim($raw) === '')) {
            if (!is_string($raw) && !is_int($raw)) {
                $errors['ownerTeamId'] = 'Select a valid team.';
                return $existing;
            }
            $ownerTeamId = trim((string) $raw);
            if ($this->groups === null) {
                $errors['ownerTeamId'] = 'Teams are not available.';
                return $existing;
            }
            $group = $this->groups->find($ctx->tenant->id, $ownerTeamId);
            if ($group === null || (!$group->active && $existing !== $ownerTeamId)) {
                $errors['ownerTeamId'] = 'Select an active team from this tenant.';
                return $existing;
            }
            $canAnyTeam = $this->canViewAll($ctx) || $ctx->tenantCan('app:sale_sail:assign');
            if ($existing !== $ownerTeamId && !$canAnyTeam && !$ctx->isTeamMember($ownerTeamId) && !SaleSailPolicies::teamAllowsManage($ctx, $ownerTeamId)) {
                $errors['ownerTeamId'] = 'You can only assign records to a team you belong to.';
                return $existing;
            }
        }
        $canAnyTeam = $this->canViewAll($ctx) || $ctx->tenantCan('app:sale_sail:assign');
        if ($existing !== null && $ownerTeamId === null && !$canAnyTeam) {
            $errors['ownerTeamId'] = 'Only a sales manager can remove team ownership.';
            return $existing;
        }
        return $ownerTeamId;
    }

    private function teamName(?string $ownerTeamId, string $tenantId): string
    {
        if ($ownerTeamId === null || $ownerTeamId === '' || $this->groups === null) {
            return '';
        }
        return $this->groups->find($tenantId, $ownerTeamId)?->name ?? '';
    }

    private function teamVisible(AuthContextDTO $ctx, ?string $ownerTeamId): bool
    {
        return SaleSailPolicies::teamAllowsRead($ctx, $ownerTeamId);
    }

    /** @return array<int, array{id:string,label:string}> */
    public function ownerOptions(AuthContextDTO $ctx): array
    {
        if ($this->users === null) {
            return [];
        }
        $tenantId = $ctx->tenant->id;
        $canSeeAll = $this->canViewAll($ctx) || $ctx->tenantCan('app:sale_sail:assign');
        $teamMemberIds = [];
        if (!$canSeeAll && $this->groups !== null) {
            foreach ($this->groups->forTenant($tenantId) as $group) {
                if (!$group->active) {
                    continue;
                }
                if ($ctx->isTeamMember($group->id) || SaleSailPolicies::teamAllowsManage($ctx, $group->id)) {
                    $teamMemberIds[$group->id] = true;
                }
            }
        }
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active || !$this->isSalesUser($user)) {
                continue;
            }
            if (!$canSeeAll && $user->id !== $ctx->user?->id) {
                $shared = false;
                foreach ($user->groupIds as $groupId) {
                    if (isset($teamMemberIds[$groupId])) {
                        $shared = true;
                        break;
                    }
                }
                if (!$shared) {
                    continue;
                }
            }
            $out[] = ['id' => $user->id, 'label' => $user->name];
        }
        return $out;
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $allLeads = $this->repo->leadsForTenant($tenantId);
        $allOpportunities = $this->repo->opportunitiesForTenant($tenantId);
        $allActivities = $this->repo->activitiesForTenant($tenantId);
        $visibleLeads = array_values(array_filter($allLeads, fn (SaleSailLeadDTO $lead): bool => $this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)));
        $visibleOpportunities = array_values(array_filter($allOpportunities, fn (SaleSailOpportunityDTO $opp): bool => $this->canViewRecord($ctx, $opp->ownerId, $opp->ownerTeamId)));
        $visibleActivities = $this->filterVisibleActivities($ctx, $allActivities, $visibleLeads, $visibleOpportunities);
        $ownerFilter = $this->ownerFilterValue($params);
        $teamFilter = $this->teamFilterValue($params);
        $leads = $ownerFilter === '' ? $visibleLeads : array_values(array_filter($visibleLeads, fn (SaleSailLeadDTO $lead): bool => $this->ownerMatchesFilter($lead->ownerId, $ctx, $ownerFilter)));
        $opportunities = $ownerFilter === '' ? $visibleOpportunities : array_values(array_filter($visibleOpportunities, fn (SaleSailOpportunityDTO $opp): bool => $this->ownerMatchesFilter($opp->ownerId, $ctx, $ownerFilter)));
        $activities = $ownerFilter === '' ? $visibleActivities : array_values(array_filter($visibleActivities, fn (SaleSailActivityDTO $activity): bool => $this->ownerMatchesFilter($activity->ownerId, $ctx, $ownerFilter)));
        if ($teamFilter !== '') {
            $matchedLeadIds = [];
            $leads = array_values(array_filter($leads, static function (SaleSailLeadDTO $lead) use ($teamFilter, &$matchedLeadIds): bool {
                $ok = ($lead->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($lead->ownerTeamId ?? '') === '');
                if ($ok) { $matchedLeadIds[$lead->id] = true; }
                return $ok;
            }));
            $matchedOppIds = [];
            $opportunities = array_values(array_filter($opportunities, static function (SaleSailOpportunityDTO $opp) use ($teamFilter, &$matchedOppIds): bool {
                $ok = ($opp->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($opp->ownerTeamId ?? '') === '');
                if ($ok) { $matchedOppIds[$opp->id] = true; }
                return $ok;
            }));
            $activities = array_values(array_filter($activities, static function (SaleSailActivityDTO $activity) use ($matchedLeadIds, $matchedOppIds): bool {
                return ($activity->leadId !== null && isset($matchedLeadIds[$activity->leadId]))
                    || ($activity->opportunityId !== null && isset($matchedOppIds[$activity->opportunityId]));
            }));
        }
        $allOffers = $this->repo->offersForTenant($tenantId);
        $pendingOfferApprovals = count(array_filter($allOffers, fn (SaleSailOfferDTO $offer): bool => $offer->status === 'pending_approval' && $this->offerVisibleTo($ctx, $offer)));
        $unassignedLeads = count(array_filter($visibleLeads, static fn (SaleSailLeadDTO $lead): bool => $lead->ownerId === null && !in_array($lead->status, ['converted', 'disqualified'], true)));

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
        $now = Dates::now();
        $reminders = ['overdue' => 0, 'stale' => 0, 'doNotCall' => 0];
        $attention = [];
        foreach ($leads as $lead) {
            if (in_array($lead->status, ['converted', 'disqualified'], true)) {
                continue;
            }
            $urgency = $this->leadUrgency($lead, $now);
            if ($urgency['nextActionOverdue']) {
                $reminders['overdue']++;
            }
            if ($urgency['stale']) {
                $reminders['stale']++;
            }
            if ($lead->doNotCall) {
                $reminders['doNotCall']++;
            }
            if ($urgency['nextActionOverdue'] || $urgency['stale']) {
                $attention[] = ['lead' => $lead, 'urgency' => $urgency];
            }
        }
        usort($attention, static fn (array $a, array $b): int =>
            ((int) $b['urgency']['nextActionOverdue'] <=> (int) $a['urgency']['nextActionOverdue'])
            ?: ($b['urgency']['staleDays'] <=> $a['urgency']['staleDays'])
            ?: strcmp($a['lead']->companyName, $b['lead']->companyName));
        $attentionLeads = array_map(
            fn (array $row): array => $this->leadView($row['lead']) + ['urgency' => $row['urgency']],
            array_slice($attention, 0, 6)
        );

        return [
            'reminders' => $reminders,
            'attentionLeads' => $attentionLeads,
            'counts' => [
                'leads' => count($leads),
                'openLeads' => count($leads) - ($leadCounts['converted'] ?? 0) - ($leadCounts['disqualified'] ?? 0),
                'opportunities' => count($opportunities),
                'openOpportunities' => count($opportunities) - ($stageCounts['won'] ?? 0) - ($stageCounts['lost'] ?? 0),
                'companies' => count($this->repo->companiesForTenant($tenantId)),
                'contacts' => count($this->repo->contactsForTenant($tenantId)),
                'activities' => count($activities),
                'unassignedLeads' => $unassignedLeads,
                'pendingOfferApprovals' => $pendingOfferApprovals,
            ],
            'ownerFilter' => $ownerFilter,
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
            'recentLeads' => array_map(fn (SaleSailLeadDTO $lead): array => $this->leadView($lead, $ctx), array_slice($leads, 0, 5)),
            'recentActivities' => array_map(fn (SaleSailActivityDTO $activity): array => $this->activityView($activity, $ctx), array_slice($activities, 0, 8)),
            'template' => $template,
            'permissions' => [
                'canManage' => $this->canManage($ctx),
                'canTransfer' => $this->allows($ctx, 'app:sale_sail:transfer'),
                'canViewReports' => $this->allows($ctx, 'app:sale_sail:reports.view'),
                'canViewAll' => $this->canViewAll($ctx),
                'canAssign' => $this->canAssignRecords($ctx),
                'canApproveOffers' => $this->canApproveOffers($ctx),
            ],
            'access' => [
                'read' => true,
                'create' => $this->canManage($ctx),
                'manage' => $this->canManage($ctx),
                'transfer' => $this->allows($ctx, 'app:sale_sail:transfer'),
                'reports_read' => $this->allows($ctx, 'app:sale_sail:reports.view'),
                'view_all' => $this->canViewAll($ctx),
                'assign' => $this->canAssignRecords($ctx),
                'approve' => $this->canApproveOffers($ctx),
            ],
        ];
    }

    /**
     * Visibility-filtered lookup options for Sale Sail metadata. Hidden leads,
     * opportunities, activities, companies and contacts never enter tenant
     * metadata outside the caller's ownership/view-all scope.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function metadataOptions(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $leads = array_values(array_filter($this->repo->leadsForTenant($tenantId), fn (SaleSailLeadDTO $l): bool => $this->canViewRecord($ctx, $l->ownerId, $l->ownerTeamId)));
        $opportunities = array_values(array_filter($this->repo->opportunitiesForTenant($tenantId), fn (SaleSailOpportunityDTO $o): bool => $this->canViewRecord($ctx, $o->ownerId, $o->ownerTeamId)));
        $visibleCompanyIds = $this->visibleCompanyIds($ctx);
        $visibleContactIds = $this->visibleContactIds($ctx);
        $companies = array_values(array_filter($this->repo->companiesForTenant($tenantId), static fn (SaleSailCompanyDTO $c): bool => $visibleCompanyIds === null || in_array($c->id, $visibleCompanyIds, true)));
        $contacts = array_values(array_filter($this->repo->contactsForTenant($tenantId), static fn (SaleSailContactDTO $c): bool => $visibleContactIds === null || in_array($c->id, $visibleContactIds, true)));
        $activities = $this->filterVisibleActivities($ctx, $this->repo->activitiesForTenant($tenantId), $leads, $opportunities);
        return [
            'companies' => $companies,
            'contacts' => $contacts,
            'campaigns' => $this->repo->campaignsForTenant($tenantId),
            'leads' => $leads,
            'opportunities' => $opportunities,
            'activities' => $activities,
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
            $fields = [];
            foreach (($item['fields'] ?? []) as $field) {
                if (!is_array($field) || trim((string) ($field['key'] ?? '')) === '') {
                    continue;
                }
                $options = [];
                foreach (($field['options'] ?? []) as $option) {
                    if (is_array($option)) {
                        $value = trim((string) ($option['value'] ?? ''));
                        $label = trim((string) ($option['label'] ?? $value));
                    } else {
                        $value = trim((string) $option);
                        $label = $value;
                    }
                    if ($value !== '') {
                        $options[] = ['value' => $value, 'label' => $label];
                    }
                }
                $fields[] = [
                    'key' => (string) $field['key'],
                    'label' => (string) ($field['label'] ?? $field['key']),
                    'type' => (string) ($field['type'] ?? 'text'),
                    'required' => (bool) ($field['required'] ?? false),
                    'maxLength' => (int) ($field['maxLength'] ?? 0),
                    'placeholder' => (string) ($field['placeholder'] ?? ''),
                    'options' => $options,
                ];
            }
            $out[] = [
                'id' => (string) $item['id'],
                'phase' => (string) ($item['phase'] ?? 'Process'),
                'label' => (string) ($item['label'] ?? $item['id']),
                'hint' => (string) ($item['hint'] ?? ''),
                'fields' => $fields,
            ];
        }
        return $out;
    }

    /** @return array<int, array{id:string,label:string}> */
    public function currencyOptions(): array
    {
        $labels = [];
        $rows = $this->config->get('currencies', []);
        if (is_array($rows)) {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = strtoupper(trim((string) ($row['code'] ?? $row['value'] ?? $row['id'] ?? '')));
                if ($code !== '' && isset($row['label'])) {
                    $labels[$code] = (string) $row['label'];
                }
            }
        }
        $out = [];
        foreach ($this->currencyCodes() as $code) {
            $out[] = ['id' => $code, 'label' => $labels[$code] ?? $code];
        }
        return $out;
    }

    /** @return array<int, array{id:string,label:string,labelKey:?string,requiresPdf:bool}> */
    public function offerTypeOptions(): array
    {
        $out = [];
        foreach ($this->offerTypeDefinitions() as $value => $definition) {
            $out[] = [
                'id' => $value,
                'label' => $definition['label'],
                'labelKey' => $definition['labelKey'] ?? null,
                'requiresPdf' => $definition['requiresPdf'],
            ];
        }
        return $out;
    }

    public function defaultOfferType(): string
    {
        $definitions = $this->offerTypeDefinitions();
        $raw = $this->config->get('saleSail', []);
        $configured = is_array($raw) ? strtolower(trim((string) ($raw['defaultOfferType'] ?? ''))) : '';
        if ($configured !== '' && isset($definitions[$configured])) {
            return $configured;
        }
        return array_key_first($definitions) ?? 'formal';
    }

    /** @return array<string, array{label:string,labelKey:?string,requiresPdf:bool}> */
    private function offerTypeDefinitions(): array
    {
        $raw = $this->config->get('saleSail', []);
        $rows = is_array($raw) && is_array($raw['offerTypes'] ?? null) ? $raw['offerTypes'] : [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $value = strtolower(trim((string) ($row['value'] ?? $row['id'] ?? '')));
            if ($value === '' || isset($out[$value])) {
                continue;
            }
            $labelKey = trim((string) ($row['labelKey'] ?? ''));
            $out[$value] = [
                'label' => trim((string) ($row['label'] ?? $row['value'] ?? $row['id'] ?? $value)) ?: ucfirst($value),
                'labelKey' => $labelKey !== '' ? $labelKey : null,
                'requiresPdf' => (bool) ($row['requiresPdf'] ?? false),
            ];
        }
        if ($out === []) {
            $out = [
                'preliminary' => ['label' => 'Preliminary offer', 'labelKey' => 'domain.saleSail.offerType.preliminary', 'requiresPdf' => false],
                'formal' => ['label' => 'Formal offer', 'labelKey' => 'domain.saleSail.offerType.formal', 'requiresPdf' => true],
            ];
        }
        return $out;
    }

    /** @return array<int, array{id:string,label:string,dueDays:int}> */
    public function onboardingTemplate(): array
    {
        $raw = $this->config->get('saleSail', []);
        $items = is_array($raw) && is_array($raw['onboardingChecklist'] ?? null) ? $raw['onboardingChecklist'] : [];
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item) || trim((string) ($item['id'] ?? '')) === '') {
                continue;
            }
            $out[] = [
                'id' => (string) $item['id'],
                'label' => (string) ($item['label'] ?? $item['id']),
                'dueDays' => max(0, (int) ($item['dueDays'] ?? 0)),
            ];
        }
        if ($out === []) {
            $out = [
                ['id' => 'welcome_email', 'label' => 'Send welcome email and introduce the team', 'dueDays' => 0],
                ['id' => 'kickoff_call', 'label' => 'Book the onboarding kickoff call', 'dueDays' => 2],
                ['id' => 'scope_handover', 'label' => 'Hand over agreed scope, contacts and service commitments', 'dueDays' => 5],
                ['id' => 'contract_billing', 'label' => 'Confirm signed contract, PO and billing details', 'dueDays' => 7],
                ['id' => 'service_activation', 'label' => 'Activate service desk, access and monitoring', 'dueDays' => 10],
            ];
        }
        return $out;
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function campaigns(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->campaignsForTenant($ctx->tenant->id);
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailCampaignDTO $c): bool => str_contains(mb_strtolower($c->name . ' ' . $c->product . ' ' . $c->context), $search)));
        }
        usort($items, static fn (SaleSailCampaignDTO $a, SaleSailCampaignDTO $b): int => strnatcasecmp($a->name, $b->name));
        return ['items' => array_map(fn (SaleSailCampaignDTO $c): array => $this->campaignView($c, $ctx), $items), 'total' => count($items), 'access' => ['read' => true, 'create' => $this->canManage($ctx), 'update' => $this->canManage($ctx), 'delete' => $this->canManage($ctx), 'manage' => $this->canManage($ctx)]];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createCampaign(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateCampaign($input, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $campaign = new SaleSailCampaignDTO(
            Ids::new('ssm'), $ctx->tenant->id, $clean['name'], $clean['product'], $clean['context'],
            $clean['keyMessages'], $clean['objectionHandling'], $clean['callScript'], $clean['materials'],
            $clean['infoPackageSubject'], $clean['infoPackageBody'], $now, $now
        );
        $this->repo->saveCampaign($campaign);
        return $this->campaignView($campaign, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateCampaign(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findCampaignOrFail($ctx, $id);
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateCampaign($merged, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $campaign = new SaleSailCampaignDTO(
            $existing->id, $existing->tenantId, $clean['name'], $clean['product'], $clean['context'],
            $clean['keyMessages'], $clean['objectionHandling'], $clean['callScript'], $clean['materials'],
            $clean['infoPackageSubject'], $clean['infoPackageBody'], $existing->createdAt, Dates::now()
        );
        $this->repo->saveCampaign($campaign);
        return $this->campaignView($campaign, $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteCampaign(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $campaign = $this->findCampaignOrFail($ctx, $id);
        foreach ($this->repo->leadsForTenant($ctx->tenant->id) as $lead) {
            if ($lead->campaignId === $campaign->id) {
                throw HttpException::conflict('Reassign or remove the leads linked to this campaign first.', 'sale_sail_campaign_in_use');
            }
        }
        $this->repo->deleteCampaign($ctx->tenant->id, $campaign->id);
        return ['deleted' => true, 'id' => $campaign->id];
    }

    /** @param array<string, mixed> $input @param array<string,string> $errors @return array<string, mixed> */
    private function validateCampaign(array $input, array &$errors): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Campaign name must be between 2 and 120 characters.';
        }
        $product = trim((string) ($input['product'] ?? ''));
        if (mb_strlen($product) > 200) {
            $errors['product'] = 'Product / portfolio must be 200 characters or fewer.';
        }
        $context = trim((string) ($input['context'] ?? ''));
        if (mb_strlen($context) > 5000) {
            $errors['context'] = 'Campaign context must be 5000 characters or fewer.';
        }
        $keyMessages = trim((string) ($input['keyMessages'] ?? ''));
        if (mb_strlen($keyMessages) > 5000) {
            $errors['keyMessages'] = 'Key messages must be 5000 characters or fewer.';
        }
        $objectionHandling = trim((string) ($input['objectionHandling'] ?? ''));
        if (mb_strlen($objectionHandling) > 5000) {
            $errors['objectionHandling'] = 'Objection handling must be 5000 characters or fewer.';
        }
        $callScript = trim((string) ($input['callScript'] ?? ''));
        if (mb_strlen($callScript) > 5000) {
            $errors['callScript'] = 'Call script must be 5000 characters or fewer.';
        }
        $infoPackageSubject = trim((string) ($input['infoPackageSubject'] ?? ''));
        if (mb_strlen($infoPackageSubject) > 200) {
            $errors['infoPackageSubject'] = 'Info package subject must be 200 characters or fewer.';
        }
        $infoPackageBody = trim((string) ($input['infoPackageBody'] ?? ''));
        if (mb_strlen($infoPackageBody) > 5000) {
            $errors['infoPackageBody'] = 'Info package body must be 5000 characters or fewer.';
        }
        $rawMaterials = $input['materials'] ?? [];
        $materials = [];
        if (is_string($rawMaterials)) {
            foreach (preg_split('/\r\n|\n|\r/', $rawMaterials) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') { continue; }
                $parts = array_map('trim', explode('|', $line, 2));
                $materials[] = ['label' => $parts[0], 'url' => $parts[1] ?? ''];
            }
        } elseif (is_array($rawMaterials)) {
            foreach ($rawMaterials as $row) {
                if (is_string($row)) {
                    $parts = array_map('trim', explode('|', $row, 2));
                    if ($parts[0] !== '') { $materials[] = ['label' => $parts[0], 'url' => $parts[1] ?? '']; }
                } elseif (is_array($row)) {
                    $label = trim((string) ($row['label'] ?? ''));
                    if ($label !== '') { $materials[] = ['label' => $label, 'url' => trim((string) ($row['url'] ?? ''))]; }
                }
            }
        }
        return [
            'name' => $name, 'product' => $product, 'context' => $context, 'keyMessages' => $keyMessages,
            'objectionHandling' => $objectionHandling, 'callScript' => $callScript, 'materials' => array_slice($materials, 0, 30),
            'infoPackageSubject' => $infoPackageSubject, 'infoPackageBody' => $infoPackageBody,
        ];
    }

    /** @return array<string, mixed> */
    private function campaignView(SaleSailCampaignDTO $campaign, ?AuthContextDTO $ctx = null): array
    {
        $total = 0;
        $open = 0;
        foreach ($this->repo->leadsForTenant($campaign->tenantId) as $lead) {
            if ($lead->campaignId === $campaign->id) {
                $total++;
                if (!in_array($lead->status, ['converted', 'disqualified'], true)) {
                    $open++;
                }
            }
        }
        $row = $campaign->toArray() + ['leadCount' => $total, 'openLeadCount' => $open];
        if ($ctx !== null) {
            $row['access'] = $this->campaignAccessMap($ctx, $campaign);
        }
        return $row;
    }

    private function mergeScriptPlaceholders(string $text, ?SaleSailCampaignDTO $campaign, SaleSailLeadDTO $lead, ?SaleSailCompanyDTO $company, ?SaleSailContactDTO $contact): string
    {
        $contactName = trim($lead->contactName) !== '' ? trim($lead->contactName) : ($contact?->name ?? '');
        $firstName = $contactName !== '' ? (explode(' ', $contactName)[0] ?? 'there') : 'there';
        $map = [
            'company' => $lead->companyName !== '' ? $lead->companyName : 'your company',
            'contact' => $contactName !== '' ? $contactName : 'there',
            'firstName' => $firstName !== '' ? $firstName : 'there',
            'email' => $lead->email, 'product' => $campaign?->product ?? '', 'context' => $campaign?->context ?? '',
            'interest' => $lead->interest !== '' ? $lead->interest : ($lead->notes !== '' ? $lead->notes : 'their current challenges'),
            'currentSolution' => $lead->currentSolution !== '' ? $lead->currentSolution : 'their current provider',
            'keyPeople' => $lead->keyPeople !== '' ? $lead->keyPeople : ($lead->stakeholders !== '' ? $lead->stakeholders : 'the key decision makers'),
            'stakeholders' => $lead->stakeholders !== '' ? $lead->stakeholders : 'key stakeholders',
            'budget' => $lead->budget !== '' ? $lead->budget : 'to confirm',
            'timeline' => $lead->timeline !== '' ? $lead->timeline : 'to confirm',
            'nextStep' => $lead->nextStep !== '' ? $lead->nextStep : 'agree the next step',
            'employees' => $lead->employees, 'annualTurnover' => $lead->annualTurnover,
            'profitTrend' => $lead->profitTrend, 'callReason' => $lead->callReason, 'industry' => $company?->industry ?? '',
            'city' => $company?->city ?? '', 'country' => $company?->country ?? '',
        ];
        $text = str_replace(['\\n', '\\r'], ["\n", ''], $text);
        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', static fn (array $m): string => (string) ($map[$m[1]] ?? ''), $text);
    }

    /** @return array<int, array{label:string,text:string}> */
    private function callScriptForLead(?SaleSailCampaignDTO $campaign, SaleSailLeadDTO $lead, ?SaleSailCompanyDTO $company, ?SaleSailContactDTO $contact): array
    {
        $sections = [];
        $contactName = trim($lead->contactName) !== '' ? trim($lead->contactName) : ($contact?->name ?? '');
        $firstName = $contactName !== '' ? (explode(' ', $contactName)[0] ?? 'there') : 'there';
        $customScript = trim($lead->callScriptOverride);
        $campaignScript = trim($campaign?->callScript ?? '');
        $scriptText = $customScript !== '' ? $customScript : $campaignScript;
        if ($scriptText !== '') {
            $sections[] = [
                'label' => $customScript !== '' ? 'Custom call script' : 'Campaign call script',
                'text' => $this->mergeScriptPlaceholders($scriptText, $campaign, $lead, $company, $contact),
            ];
        }
        if ($scriptText === '') {
            $product = $campaign?->product ?? '';
            $opener = 'Hi ' . ($firstName !== '' ? $firstName : 'there') . ', ';
            if ($product !== '') {
                $opener .= 'I am reaching out about ' . $product . ' for ' . $lead->companyName . '.';
            } elseif ($lead->callReason !== '') {
                $opener .= $lead->callReason;
            } else {
                $opener .= 'I would like to ask a quick question about ' . $lead->companyName . '.';
            }
            $sections[] = ['label' => 'Opener', 'text' => $opener];
            $why = trim(($campaign?->context ?? '') . (($campaign?->context ?? '') !== '' && $lead->callReason !== '' ? "\n" : '') . $lead->callReason);
            if ($why !== '') {
                $sections[] = ['label' => 'Why we are calling', 'text' => $why];
            }
        }
        $companyBits = [];
        if (($company?->industry ?? '') !== '') { $companyBits[] = 'Industry: ' . $company->industry; }
        if ($lead->employees !== '') { $companyBits[] = 'Employees / size: ' . $lead->employees; }
        if ($lead->annualTurnover !== '') { $companyBits[] = 'Annual turnover: ' . $lead->annualTurnover; }
        if ($lead->profitTrend !== '') { $companyBits[] = 'Profit trend: ' . $lead->profitTrend; }
        if (($company?->city ?? '') !== '' || ($company?->country ?? '') !== '') {
            $companyBits[] = 'Location: ' . trim(($company?->city ?? '') . ', ' . ($company?->country ?? ''), ', ');
        }
        if (($company?->description ?? '') !== '') { $companyBits[] = $company->description; }
        if ($lead->companyNotes !== '') { $companyBits[] = 'Company notes: ' . $lead->companyNotes; }
        if ($lead->currentSolution !== '') { $companyBits[] = 'Current solution / competitor: ' . $lead->currentSolution; }
        if ($lead->keyPeople !== '') { $companyBits[] = 'Key people: ' . $lead->keyPeople; }
        if ($lead->stakeholders !== '') { $companyBits[] = 'Other stakeholders: ' . $lead->stakeholders; }
        if ($companyBits !== []) {
            $sections[] = ['label' => 'Company profile', 'text' => implode("\n", $companyBits)];
        }
        $personBits = [];
        if (($lead->jobTitle ?: ($contact?->jobTitle ?? '')) !== '') { $personBits[] = 'Role: ' . ($lead->jobTitle ?: $contact?->jobTitle); }
        if (($lead->contactNotes ?: ($contact?->notes ?? '')) !== '') { $personBits[] = 'Contact notes: ' . ($lead->contactNotes ?: $contact?->notes); }
        if ($lead->interest !== '') { $personBits[] = 'Pain / interest: ' . $lead->interest; }
        if ($lead->timeline !== '') { $personBits[] = 'Urgency / impact: ' . $lead->timeline; }
        if ($lead->budget !== '') { $personBits[] = 'Budget: ' . $lead->budget; }
        if ($lead->bestCallTime !== '') { $personBits[] = 'Best time to call: ' . $lead->bestCallTime; }
        if ($lead->referrerName !== '') { $personBits[] = 'Referred by: ' . $lead->referrerName . ($lead->referrerEmail !== '' ? ' (' . $lead->referrerEmail . ')' : ''); }
        if ($personBits !== []) {
            $sections[] = ['label' => 'Person context', 'text' => implode("\n", $personBits)];
        }
        if (($campaign?->keyMessages ?? '') !== '') {
            $sections[] = ['label' => 'Key messages', 'text' => $campaign->keyMessages];
        }
        if (($campaign?->objectionHandling ?? '') !== '') {
            $sections[] = ['label' => 'Objection handling', 'text' => $campaign->objectionHandling];
        }
        $next = trim($lead->nextStep);
        if ($next !== '') {
            $sections[] = ['label' => 'Suggested next step', 'text' => $next];
        }
        return $sections;
    }

    private function ownerName(?string $ownerId, string $tenantId): string
    {
        if ($ownerId === null || $ownerId === '' || $this->users === null) {
            return '';
        }
        $user = $this->users->findById($ownerId);
        if ($user === null || $user->tenantId !== $tenantId) {
            return '';
        }
        return $user->name;
    }

    /** @return string[] */
    private function actionTypeOptions(): array
    {
        $raw = $this->config->get('saleSail', []);
        $types = is_array($raw) && is_array($raw['actionTypes'] ?? null) ? $raw['actionTypes'] : [];
        $out = [];
        foreach ($types as $type) {
            if (is_string($type) && trim($type) !== '') {
                $out[] = strtolower(trim($type));
            }
        }
        return array_values(array_unique($out !== [] ? $out : ['call', 'email', 'info_email', 'offering', 'follow_up', 'meeting']));
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,counts:array<string,int>} */
    public function leads(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = array_values(array_filter(
            $this->repo->leadsForTenant($ctx->tenant->id),
            fn (SaleSailLeadDTO $lead): bool => $this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)
        ));
        $ownerFilter = $this->ownerFilterValue($params);
        if ($ownerFilter !== '') {
            $items = array_values(array_filter($items, fn (SaleSailLeadDTO $lead): bool => $this->ownerMatchesFilter($lead->ownerId, $ctx, $ownerFilter)));
        }
        $teamFilter = $this->teamFilterValue($params);
        if ($teamFilter !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailLeadDTO $lead): bool => ($lead->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($lead->ownerTeamId ?? '') === '')));
        }
        $counts = array_fill_keys(SaleSailLeadDTO::STATUSES, 0);
        $now = Dates::now();
        $reminderCounts = ['overdue' => 0, 'stale' => 0];
        foreach ($items as $lead) {
            $counts[$lead->status] = ($counts[$lead->status] ?? 0) + 1;
            if (!in_array($lead->status, ['converted', 'disqualified'], true)) {
                $urgency = $this->leadUrgency($lead, $now);
                if ($urgency['nextActionOverdue']) {
                    $reminderCounts['overdue']++;
                }
                if ($urgency['stale']) {
                    $reminderCounts['stale']++;
                }
            }
        }
        $status = strtolower(trim((string) ($params['status'] ?? '')));
        if ($status !== '' && $status !== 'all') {
            $items = array_values(array_filter($items, static fn (SaleSailLeadDTO $lead): bool => $lead->status === $status));
        }
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailLeadDTO $lead): bool => str_contains(mb_strtolower($lead->companyName . ' ' . $lead->contactName . ' ' . $lead->email . ' ' . $lead->source . ' ' . $lead->currentSolution . ' ' . $lead->stakeholders), $search)));
        }
        $reminder = strtolower(trim((string) ($params['reminder'] ?? '')));
        if (in_array($reminder, ['overdue', 'stale'], true)) {
            $items = array_values(array_filter($items, function (SaleSailLeadDTO $lead) use ($reminder, $now): bool {
                $urgency = $this->leadUrgency($lead, $now);
                return $reminder === 'overdue' ? $urgency['nextActionOverdue'] : $urgency['stale'];
            }));
        }
        usort($items, static fn (SaleSailLeadDTO $a, SaleSailLeadDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        return ['items' => array_map(fn (SaleSailLeadDTO $lead): array => $this->leadView($lead, $ctx), $items), 'total' => count($items), 'counts' => $counts, 'reminderCounts' => $reminderCounts, 'ownerFilter' => $ownerFilter, 'teamFilter' => $teamFilter];
    }

    /** @return array<string, mixed> */
    public function leadShow(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $lead = $this->findVisibleLeadOrFail($ctx, $id);
        return $this->leadDetail($lead, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createLead(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        if (!array_key_exists('ownerId', $input) || trim((string) ($input['ownerId'] ?? '')) === '') {
            $input['ownerId'] = $ctx->user->id;
        }
        $errors = [];
        $clean = $this->validateLead($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $tenantId = $ctx->tenant->id;
        $company = $this->findOrCreateCompany($tenantId, $clean['companyName'], $clean['source'], $now, $clean['ownerTeamId'] ?? null);
        $company = $this->saveLeadCompanyProfile($company, $clean, $now);
        $contact = $this->findOrCreateContact($tenantId, $company->id, $clean['contactName'], $clean['email'], $clean['phone'], $clean['jobTitle'], $clean['source'], $now, $clean['ownerTeamId'] ?? null);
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
            interest: $clean['interest'],
            callbackAt: $clean['callbackAt'],
            callReason: $clean['callReason'],
            timeline: $clean['timeline'],
            budget: $clean['budget'],
            nextActionAt: $clean['nextActionAt'],
            nextActionType: $clean['nextActionType'],
            callAttempts: $clean['callAttempts'],
            bestCallTime: $clean['bestCallTime'],
            doNotCall: $clean['doNotCall'],
            currentSolution: $clean['currentSolution'],
            stakeholders: $clean['stakeholders'],
            campaignId: $clean['campaignId'],
            companyNotes: $clean['companyNotes'],
            contactNotes: $clean['contactNotes'],
            callScriptOverride: $clean['callScriptOverride'],
            employees: $clean['employees'],
            annualTurnover: $clean['annualTurnover'],
            profitTrend: $clean['profitTrend'],
            keyPeople: $clean['keyPeople'],
            referrerName: $clean['referrerName'],
            referrerEmail: $clean['referrerEmail'],
            referrerPhone: $clean['referrerPhone'],
            referredFromLeadId: $clean['referredFromLeadId'],
            ownerTeamId: $clean['ownerTeamId'] ?? null,
        );
        $this->repo->saveLead($lead);
        $this->publishDomainEvent($ctx, 'sale_sail', 'lead.created', [
            'leadId' => $lead->id,
            'status' => $lead->status,
            'ownerId' => $lead->ownerId,
            'source' => $lead->source,
        ], 'lead.created:' . $lead->id);
        return $this->leadDetail($lead, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateLead(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findVisibleLeadOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $existing->ownerId, 'lead', $existing->ownerTeamId);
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
            $companyId = $this->findOrCreateCompany($tenantId, $clean['companyName'], $clean['source'], $now, $clean['ownerTeamId'] ?? null)->id;
        } else {
            $company = $this->repo->findCompany($tenantId, $companyId);
            if ($company !== null) {
                $this->repo->saveCompany(new SaleSailCompanyDTO(
                    $company->id, $company->tenantId, $clean['companyName'],
                    $clean['companyWebsite'] !== '' ? $clean['companyWebsite'] : $company->website,
                    $clean['companyIndustry'] !== '' ? $clean['companyIndustry'] : $company->industry,
                    $company->phone,
                    $clean['companyCity'] !== '' ? $clean['companyCity'] : $company->city,
                    $clean['companyCountry'] !== '' ? $clean['companyCountry'] : $company->country,
                    $clean['status'] === 'qualified' ? 'active' : $company->status,
                    $company->source,
                    $clean['companyDescription'] !== '' ? $clean['companyDescription'] : $company->description,
                    $company->convertedOrganisationId, $company->convertedAt,
                    $company->createdAt, $now, $company->ownerTeamId
                ));
            }
        }
        $contactId = $existing->contactId;
        if ($contactId === null) {
            $contactId = $this->findOrCreateContact($tenantId, $companyId, $clean['contactName'], $clean['email'], $clean['phone'], $clean['jobTitle'], $clean['source'], $now, $clean['ownerTeamId'] ?? null)->id;
        } else {
            $contact = $this->repo->findContact($tenantId, $contactId);
            if ($contact !== null) {
                $this->repo->saveContact(new SaleSailContactDTO(
                    $contact->id, $contact->tenantId, $companyId, $clean['contactName'], $clean['email'],
                    $clean['phone'], $clean['jobTitle'], $contact->notes, $contact->source,
                    $contact->convertedContactId, $contact->convertedAt, $contact->createdAt, $now, $contact->ownerTeamId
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
            interest: $clean['interest'],
            callbackAt: $clean['callbackAt'],
            callReason: $clean['callReason'],
            timeline: $clean['timeline'],
            budget: $clean['budget'],
            nextActionAt: $clean['nextActionAt'],
            nextActionType: $clean['nextActionType'],
            callAttempts: $clean['callAttempts'],
            bestCallTime: $clean['bestCallTime'],
            doNotCall: $clean['doNotCall'],
            currentSolution: $clean['currentSolution'],
            stakeholders: $clean['stakeholders'],
            campaignId: $clean['campaignId'],
            companyNotes: $clean['companyNotes'],
            contactNotes: $clean['contactNotes'],
            callScriptOverride: $clean['callScriptOverride'],
            employees: $clean['employees'],
            annualTurnover: $clean['annualTurnover'],
            profitTrend: $clean['profitTrend'],
            keyPeople: $clean['keyPeople'],
            referrerName: $clean['referrerName'],
            referrerEmail: $clean['referrerEmail'],
            referrerPhone: $clean['referrerPhone'],
            referredFromLeadId: $clean['referredFromLeadId'],
            ownerTeamId: $clean['ownerTeamId'] ?? $existing->ownerTeamId,
        );
        if ($clean['status'] !== $existing->status && $clean['status'] === 'qualified') {
            $company = $companyId !== null ? $this->repo->findCompany($tenantId, (string) $companyId) : null;
            $contact = $contactId !== null ? $this->repo->findContact($tenantId, (string) $contactId) : null;
            $prep = $this->leadChecklistState($lead, $company, $contact);
            if (!$prep['progress']['complete']) {
                throw HttpException::validation([
                    'status' => 'Complete every required checklist step and field before moving this lead to ' . $clean['status'] . '.',
                ]);
            }
        }
        $this->repo->saveLead($lead);
        if ($lead->ownerTeamId !== $existing->ownerTeamId || $lead->ownerId !== $existing->ownerId) {
            $this->reassignLinkedMail($tenantId, $lead->id, null, $existing->ownerId, $lead->ownerId, $now, $lead->ownerTeamId);
        }
        return $this->leadDetail($lead, $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteLead(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $lead = $this->findVisibleLeadOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $lead->ownerId, 'lead', $lead->ownerTeamId);
        if ($lead->status === 'converted') {
            throw HttpException::conflict('Converted leads are kept as an audit trail to their Tiny Tickets customer records.', 'lead_already_converted');
        }
        foreach ($this->repo->opportunitiesForTenant($ctx->tenant->id) as $opportunity) {
            if ($opportunity->leadId === $lead->id) {
                throw HttpException::conflict('Delete or unlink this lead\'s opportunities before deleting the lead.', 'sale_sail_lead_in_use');
            }
        }
        foreach ($this->repo->activitiesForTenant($ctx->tenant->id) as $activity) {
            if ($activity->leadId === $lead->id) {
                $this->repo->deleteActivity($ctx->tenant->id, $activity->id);
            }
        }
        foreach ($this->repo->offersForTenant($ctx->tenant->id) as $offer) {
            if ($offer->leadId !== $lead->id) {
                continue;
            }
            if ($offer->opportunityId !== null) {
                $offer->leadId = null;
                $offer->updatedAt = Dates::now();
                $this->repo->saveOffer($offer);
            } else {
                $this->repo->deleteOffer($ctx->tenant->id, $offer->id);
                $this->purgeOfferAttachments($ctx->tenant->id, $offer->id);
            }
        }
        $this->repo->deleteLead($ctx->tenant->id, $lead->id);
        return ['deleted' => true, 'id' => $lead->id];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function leadChecklist(AuthContextDTO $ctx, string $id, string $itemId, array $input): array
    {
        $this->requireManage($ctx);
        $lead = $this->findVisibleLeadOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $lead->ownerId, 'lead', $lead->ownerTeamId);
        if ($lead->status === 'converted') {
            throw HttpException::conflict('Converted leads can no longer change their checklist.', 'lead_already_converted');
        }
        $template = $this->checklistTemplate();
        $item = null;
        foreach ($template as $candidate) {
            if ($candidate['id'] === $itemId) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            throw HttpException::validation(['itemId' => 'Select a valid checklist step.']);
        }
        $tenantId = $ctx->tenant->id;
        $company = $lead->companyId !== null ? $this->repo->findCompany($tenantId, $lead->companyId) : null;
        $contact = $lead->contactId !== null ? $this->repo->findContact($tenantId, $lead->contactId) : null;
        $hasFields = array_key_exists('fields', $input) && is_array($input['fields']);
        if ($hasFields) {
            $errors = [];
            $sanitized = $this->sanitizeChecklistFields($item, $input['fields'], $errors);
            if ($errors !== []) {
                throw HttpException::validation($errors);
            }
            $this->applyChecklistFields($lead, $company, $contact, $sanitized);
        }
        $missing = $this->missingRequiredFieldsForItem($item, $lead, $company, $contact);
        $checklist = $lead->checklist;
        if (array_key_exists('done', $input)) {
            $done = Input::bool($input['done'], true);
            if ($done && $missing !== []) {
                $errors = [];
                foreach ($item['fields'] as $field) {
                    if (in_array($field['key'], $missing, true)) {
                        $errors[$field['key']] = $field['label'] . ' is required before this checklist step can be completed.';
                    }
                }
                throw HttpException::validation($errors);
            }
            $checklist[$itemId] = $done;
        } elseif ($hasFields) {
            $checklist[$itemId] = $missing === [];
        } else {
            $checklist[$itemId] = !empty($lead->checklist[$itemId]);
        }
        $lead->checklist = $checklist;
        $lead->updatedAt = Dates::now();
        $this->repo->saveLead($lead);
        return $this->leadDetail($lead, $ctx);
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,counts:array<string,int>} */
    public function opportunities(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = array_values(array_filter(
            $this->repo->opportunitiesForTenant($ctx->tenant->id),
            fn (SaleSailOpportunityDTO $opp): bool => $this->canViewRecord($ctx, $opp->ownerId, $opp->ownerTeamId)
        ));
        $ownerFilter = $this->ownerFilterValue($params);
        if ($ownerFilter !== '') {
            $items = array_values(array_filter($items, fn (SaleSailOpportunityDTO $opp): bool => $this->ownerMatchesFilter($opp->ownerId, $ctx, $ownerFilter)));
        }
        $teamFilter = $this->teamFilterValue($params);
        if ($teamFilter !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailOpportunityDTO $opp): bool => ($opp->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($opp->ownerTeamId ?? '') === '')));
        }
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
        return ['items' => array_map(fn (SaleSailOpportunityDTO $o): array => $this->opportunityView($o, $ctx), $items), 'total' => count($items), 'counts' => $counts, 'ownerFilter' => $ownerFilter, 'teamFilter' => $teamFilter];
    }

    /** @return array<string, mixed> */
    public function opportunityShow(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $opportunity = $this->findVisibleOpportunityOrFail($ctx, $id);
        return $this->opportunityDetail($opportunity, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createOpportunity(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        if (!array_key_exists('ownerId', $input) || trim((string) ($input['ownerId'] ?? '')) === '') {
            $leadId = trim((string) ($input['leadId'] ?? ''));
            $linkedLead = $leadId !== '' ? $this->repo->findLead($ctx->tenant->id, $leadId) : null;
            $input['ownerId'] = $linkedLead?->ownerId ?? $ctx->user->id;
        }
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
            winReason: $clean['winReason'],
            ownerTeamId: $clean['ownerTeamId'] ?? null,
        );
        $this->repo->saveOpportunity($opportunity);
        if ($opportunity->stage === 'won') {
            $this->publishDomainEvent($ctx, 'sale_sail', 'opportunity.won', [
                'opportunityId' => $opportunity->id,
                'stage' => $opportunity->stage,
                'amount' => $opportunity->amount,
                'currency' => $opportunity->currency,
                'ownerId' => $opportunity->ownerId,
            ], 'opportunity.won:' . $opportunity->id . ':' . ($opportunity->closedAt ?? $opportunity->updatedAt));
        }
        return $this->opportunityDetail($opportunity, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateOpportunity(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findVisibleOpportunityOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $existing->ownerId, 'opportunity', $existing->ownerTeamId);
        if ($existing->convertedOrganisationId !== null) {
            throw HttpException::conflict('Converted opportunities are linked to Tiny Tickets customers and can no longer be edited here.', 'opportunity_already_converted');
        }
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
            convertedOrganisationId: $existing->convertedOrganisationId,
            convertedContactId: $existing->convertedContactId,
            convertedContractId: $existing->convertedContractId,
            convertedAt: $existing->convertedAt,
            winReason: $clean['winReason'],
            ownerTeamId: $clean['ownerTeamId'] ?? $existing->ownerTeamId,
        );
        $this->repo->saveOpportunity($opportunity);
        if ($opportunity->ownerTeamId !== $existing->ownerTeamId || $opportunity->ownerId !== $existing->ownerId) {
            $this->reassignLinkedMail($ctx->tenant->id, null, $opportunity->id, $existing->ownerId, $opportunity->ownerId, $now, $opportunity->ownerTeamId);
        }
        if ($existing->stage !== 'won' && $opportunity->stage === 'won') {
            $this->publishDomainEvent($ctx, 'sale_sail', 'opportunity.won', [
                'opportunityId' => $opportunity->id,
                'stage' => $opportunity->stage,
                'amount' => $opportunity->amount,
                'currency' => $opportunity->currency,
                'ownerId' => $opportunity->ownerId,
            ], 'opportunity.won:' . $opportunity->id . ':' . ($opportunity->closedAt ?? $opportunity->updatedAt));
        }
        return $this->opportunityDetail($opportunity, $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteOpportunity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $opportunity = $this->findVisibleOpportunityOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $opportunity->ownerId, 'opportunity', $opportunity->ownerTeamId);
        if ($opportunity->convertedOrganisationId !== null) {
            throw HttpException::conflict('Converted opportunities are linked to Tiny Tickets customers and must be kept as an audit trail.', 'opportunity_already_converted');
        }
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
        foreach ($this->repo->offersForTenant($ctx->tenant->id) as $offer) {
            if ($offer->opportunityId !== $opportunity->id) {
                continue;
            }
            $this->repo->deleteOffer($ctx->tenant->id, $offer->id);
            $this->purgeOfferAttachments($ctx->tenant->id, $offer->id);
        }
        $this->repo->deleteOpportunity($ctx->tenant->id, $opportunity->id);
        return ['deleted' => true, 'id' => $opportunity->id];
    }

    /** @param array<string, string> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function offers(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = array_values(array_filter(
            $this->repo->offersForTenant($ctx->tenant->id),
            fn (SaleSailOfferDTO $offer): bool => $this->offerVisibleTo($ctx, $offer)
        ));
        if (!empty($params['leadId'])) {
            $items = array_values(array_filter($items, static fn (SaleSailOfferDTO $offer): bool => $offer->leadId === $params['leadId']));
        }
        if (!empty($params['opportunityId'])) {
            $items = array_values(array_filter($items, static fn (SaleSailOfferDTO $offer): bool => $offer->opportunityId === $params['opportunityId']));
        }
        $status = strtolower(trim((string) ($params['status'] ?? '')));
        if ($status !== '' && $status !== 'all') {
            $items = array_values(array_filter($items, static fn (SaleSailOfferDTO $offer): bool => $offer->status === $status));
        }
        usort($items, static fn (SaleSailOfferDTO $a, SaleSailOfferDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        return ['items' => array_map(fn (SaleSailOfferDTO $offer): array => $this->offerView($offer, $ctx), $items), 'total' => count($items)];
    }

    private function offerTeamId(string $tenantId, ?string $leadId, ?string $opportunityId): ?string
    {
        if ($leadId !== null) {
            $lead = $this->repo->findLead($tenantId, $leadId);
            if ($lead?->ownerTeamId !== null && $lead->ownerTeamId !== '') {
                return $lead->ownerTeamId;
            }
        }
        if ($opportunityId !== null) {
            $opportunity = $this->repo->findOpportunity($tenantId, $opportunityId);
            if ($opportunity?->ownerTeamId !== null && $opportunity->ownerTeamId !== '') {
                return $opportunity->ownerTeamId;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createOffer(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $requestedStatus = strtolower(trim((string) ($input['status'] ?? 'draft')));
        if ($requestedStatus === '') {
            $requestedStatus = 'draft';
        }
        $input['status'] = $requestedStatus;
        $errors = [];
        $clean = $this->validateOffer($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!$this->canApproveOffers($ctx) && $clean['status'] !== 'draft') {
            throw HttpException::validation(['status' => 'Save the offer as a draft and submit it to your sales manager for approval.']);
        }
        $this->assertOfferTargetsManageable($ctx, $clean['leadId'], $clean['opportunityId']);
        $now = Dates::now();
        $offer = new SaleSailOfferDTO(
            id: Ids::new('ssf'),
            tenantId: $ctx->tenant->id,
            leadId: $clean['leadId'],
            opportunityId: $clean['opportunityId'],
            title: $clean['title'],
            amount: $clean['amount'],
            currency: $clean['currency'],
            status: $clean['status'],
            notes: $clean['notes'],
            bodyText: $clean['bodyText'],
            offerType: $clean['offerType'],
            createdAt: $now,
            updatedAt: $now,
            ownerTeamId: $this->offerTeamId($ctx->tenant->id, $clean['leadId'], $clean['opportunityId']),
        );
        $this->repo->saveOffer($offer);
        $this->recordOfferActivity($ctx, $offer, $now);
        return $this->offerView($offer, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateOffer(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findOfferOrFail($ctx, $id);
        $this->assertOfferManageable($ctx, $existing);
        if ($existing->status === 'pending_approval') {
            throw new HttpException(409, 'offer_pending_approval', 'This offer is waiting for manager approval and cannot be edited.');
        }
        $isApprover = $this->canApproveOffers($ctx);
        $inputKeys = array_keys($input);
        $statusOnly = $inputKeys !== [] && array_diff($inputKeys, ['status']) === [];
        $targetStatus = strtolower(trim((string) ($input['status'] ?? $existing->status)));
        if ($targetStatus === '') {
            $targetStatus = $existing->status;
        }
        $editableState = in_array($existing->status, ['draft', 'changes_requested'], true);
        $terminalTransitions = [
            'prepared' => ['declined', 'superseded'],
            'sent' => ['accepted', 'declined', 'superseded'],
            'accepted' => ['superseded'],
            'declined' => ['superseded'],
        ];
        if ($targetStatus === 'sent' && $existing->status !== 'sent') {
            throw new HttpException(409, 'offer_send_required', 'Send the approved offer email instead of marking the offer sent.');
        }
        if (!$isApprover && !$editableState) {
            $allowedTerminal = $statusOnly && in_array($targetStatus, $terminalTransitions[$existing->status] ?? [], true);
            if (!$allowedTerminal) {
                throw new HttpException(409, 'offer_locked', 'Approved offers are locked; create a new offer version or send the approved offer email instead.');
            }
        }
        if (!$isApprover && array_key_exists('status', $input) && $editableState) {
            if ($targetStatus !== $existing->status) {
                throw HttpException::validation(['status' => 'Submit the offer for manager approval before changing its status.']);
            }
            $input['status'] = $existing->status;
        }
        if ($isApprover && !$editableState && $statusOnly && $targetStatus !== $existing->status && !in_array($targetStatus, $terminalTransitions[$existing->status] ?? [], true)) {
            throw new HttpException(409, 'offer_locked', 'Only approved offers can move to accepted, declined or superseded.');
        }
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateOffer($ctx, $merged, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->assertOfferTargetsManageable($ctx, $clean['leadId'], $clean['opportunityId'], $existing);
        $offer = new SaleSailOfferDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            leadId: $clean['leadId'],
            opportunityId: $clean['opportunityId'],
            title: $clean['title'],
            amount: $clean['amount'],
            currency: $clean['currency'],
            status: $clean['status'],
            notes: $clean['notes'],
            bodyText: $clean['bodyText'],
            offerType: $clean['offerType'],
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
            submittedById: $existing->submittedById,
            submittedAt: $existing->submittedAt,
            decidedById: $existing->decidedById,
            decidedAt: $existing->decidedAt,
            decisionNote: $existing->decisionNote,
            sentAt: $existing->sentAt,
            sentById: $existing->sentById,
            sentMailMessageId: $existing->sentMailMessageId,
            sentMailThreadId: $existing->sentMailThreadId,
            ownerTeamId: $this->offerTeamId($existing->tenantId, $clean['leadId'], $clean['opportunityId']) ?? $existing->ownerTeamId,
        );
        $this->repo->saveOffer($offer);
        return $this->offerView($offer, $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteOffer(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $offer = $this->findOfferOrFail($ctx, $id);
        $this->assertOfferManageable($ctx, $offer);
        if ($offer->status === 'pending_approval') {
            throw new HttpException(409, 'offer_pending_approval', 'This offer is waiting for manager approval and cannot be deleted.');
        }
        if (!$this->canApproveOffers($ctx) && !in_array($offer->status, ['draft', 'changes_requested'], true)) {
            throw new HttpException(409, 'offer_locked', 'Approved offers are kept as history; ask a sales manager to remove them.');
        }
        $this->repo->deleteOffer($ctx->tenant->id, $offer->id);
        $this->purgeOfferAttachments($ctx->tenant->id, $offer->id);
        return ['deleted' => true, 'id' => $offer->id];
    }

    /** @return array<string, mixed> */
    public function submitOffer(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $offer = $this->findOfferOrFail($ctx, $id);
        $this->assertOfferManageable($ctx, $offer);
        if (!in_array($offer->status, ['draft', 'changes_requested'], true)) {
            throw new HttpException(409, 'offer_not_submittable', 'Only draft or change-requested offers can be submitted for approval.');
        }
        $submitErrors = [];
        if (trim($offer->bodyText) === '') {
            $submitErrors['bodyText'] = 'Enter the offer wording before submitting it for approval.';
        }
        $typeDefinition = $this->offerTypeDefinitions()[$offer->offerType] ?? ['label' => ucfirst($offer->offerType), 'requiresPdf' => true];
        if ($typeDefinition['requiresPdf'] && $this->offerPdfAttachments($offer->tenantId, $offer->id) === []) {
            $submitErrors['attachments'] = $typeDefinition['label'] . ' requires a PDF attachment before submitting for approval.';
        }
        if ($submitErrors !== []) {
            throw HttpException::validation($submitErrors);
        }
        $now = Dates::now();
        $offer->status = 'pending_approval';
        $offer->submittedById = $ctx->user->id;
        $offer->submittedAt = $now;
        $offer->decidedById = null;
        $offer->decidedAt = null;
        $offer->updatedAt = $now;
        $this->repo->saveOffer($offer);
        $this->recordOfferApprovalActivity($ctx, $offer, 'submitted', $now, '');
        $this->publishOfferEvent($ctx, 'offer.submitted', $offer, 'offer.submitted:' . $offer->id . ':' . $offer->updatedAt);
        $this->notifyOfferApprovers($ctx, $offer, 'sale_sail_offer_requested', 'submitted:' . $offer->updatedAt);
        return $this->offerView($offer, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function approveOffer(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $this->requireOfferApproval($ctx);
        $offer = $this->findOfferOrFail($ctx, $id);
        if ($offer->status !== 'pending_approval') {
            throw new HttpException(409, 'offer_not_pending_approval', 'Only offers waiting for approval can be approved.');
        }
        $verdict = $this->offerSelfApprovalVerdict($ctx, $offer);
        if ($verdict['self'] && $verdict['blocked']) {
            throw new HttpException(409, 'offer_self_approval_forbidden', 'You cannot approve an offer you submitted yourself. Another sales manager or approver must review it.');
        }
        $note = trim((string) ($input['decisionNote'] ?? $input['note'] ?? ''));
        if (mb_strlen($note) > 1000) {
            throw HttpException::validation(['decisionNote' => 'Approval note must be 1000 characters or fewer.']);
        }
        $now = Dates::now();
        $offer->status = 'prepared';
        $offer->decidedById = $ctx->user->id;
        $offer->decidedAt = $now;
        $offer->decisionNote = $note;
        $offer->updatedAt = $now;
        $this->repo->saveOffer($offer);
        $this->recordOfferApprovalActivity($ctx, $offer, 'approved', $now, $note, $verdict['self'] && $verdict['soleApprover']);
        $this->publishOfferEvent($ctx, 'offer.approved', $offer, 'offer.approved:' . $offer->id . ':' . $offer->updatedAt);
        $this->notifyOfferSubmitter($ctx, $offer, 'sale_sail_offer_approved', 'approved:' . $offer->updatedAt);
        return $this->offerView($offer, $ctx);
    }

    /** @return array<string, mixed> */
    public function sendOffer(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $offer = $this->findOfferOrFail($ctx, $id);
        $this->assertOfferManageable($ctx, $offer);
        if ($offer->status !== 'prepared') {
            throw new HttpException(409, 'offer_not_ready_to_send', 'Only an approved offer waiting to be sent can be emailed.');
        }
        $sent = $this->queueOfferEmail($ctx, $offer);
        $now = Dates::now();
        $offer->status = 'sent';
        $offer->sentAt = $now;
        $offer->sentById = $ctx->user->id;
        $offer->sentMailMessageId = (string) ($sent['id'] ?? '');
        $offer->sentMailThreadId = (string) ($sent['threadId'] ?? '');
        $offer->updatedAt = $now;
        $this->repo->saveOffer($offer);
        return $this->offerView($offer, $ctx);
    }

    /** @return array<string, mixed> */
    private function queueOfferEmail(AuthContextDTO $ctx, SaleSailOfferDTO $offer): array
    {
        if ($this->mail === null) {
            throw new HttpException(500, 'sale_sail_mail_unavailable', 'Sale Sail mail is not available.');
        }
        if (mb_strlen(trim($offer->bodyText)) < 2) {
            throw HttpException::validation(['bodyText' => 'Enter the offer wording before sending it.']);
        }
        $opportunity = $offer->opportunityId !== null ? $this->repo->findOpportunity($offer->tenantId, $offer->opportunityId) : null;
        $lead = $offer->leadId !== null ? $this->repo->findLead($offer->tenantId, $offer->leadId) : null;
        $recipient = trim((string) ($opportunity?->email ?? ''));
        if ($recipient === '') {
            $recipient = trim((string) ($lead?->email ?? ''));
        }
        if ($recipient === '') {
            throw HttpException::validation(['toEmails' => 'Add a contact email on the opportunity or lead before sending this offer.']);
        }
        $draft = $this->mail->createDraft($ctx, [
            'leadId' => $offer->leadId ?? '',
            'opportunityId' => $offer->opportunityId ?? '',
            'toEmails' => [$recipient],
            'subject' => trim($offer->title) !== '' ? $offer->title : 'Offer',
            'bodyText' => $offer->bodyText,
            'source' => 'offer',
        ]);
        try {
            foreach ($this->attachments?->payloadsForEntity($offer->tenantId, 'sale_sail_offer', $offer->id) ?? [] as $payload) {
                $bytes = base64_decode((string) ($payload['contentBase64'] ?? ''), true);
                if ($bytes === false) {
                    throw new HttpException(500, 'attachment_integrity_failed', 'An offer attachment failed its integrity check and was not attached.');
                }
                $this->attachments?->storeBytes(
                    $ctx,
                    'sale_sail_mail_message',
                    (string) $draft['id'],
                    (string) ($payload['filename'] ?? 'offer.pdf'),
                    $bytes,
                    'Offer attachment'
                );
            }
            return $this->mail->sendMessage($ctx, (string) $draft['id']);
        } catch (\Throwable $e) {
            $this->cleanupOfferMailDraft($ctx->tenant->id, (string) ($draft['id'] ?? ''), (string) ($draft['threadId'] ?? ''));
            throw $e;
        }
    }

    private function cleanupOfferMailDraft(string $tenantId, string $messageId, string $threadId): void
    {
        if ($messageId === '') {
            return;
        }
        $this->attachments?->purgeForEntity($tenantId, 'sale_sail_mail_message', $messageId);
        $this->repo->deleteMailMessage($tenantId, $messageId);
        if ($threadId === '') {
            return;
        }
        $thread = $this->repo->findMailThread($tenantId, $threadId);
        if ($thread === null) {
            return;
        }
        $remaining = array_values(array_filter(
            $this->repo->mailMessagesForTenant($tenantId),
            static fn (\TinyTickets\Dto\SaleSailMailMessageDTO $message): bool => $message->threadId === $threadId
        ));
        if ($remaining === []) {
            $this->repo->deleteMailThread($tenantId, $threadId);
            return;
        }
        usort($remaining, static fn (\TinyTickets\Dto\SaleSailMailMessageDTO $a, \TinyTickets\Dto\SaleSailMailMessageDTO $b): int => strcmp($a->createdAt, $b->createdAt));
        $thread->messageCount = count($remaining);
        $thread->lastMessageAt = (string) end($remaining)->createdAt;
        $thread->updatedAt = Dates::now();
        $this->repo->saveMailThread($thread);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestChangesOffer(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $this->requireOfferApproval($ctx);
        $offer = $this->findOfferOrFail($ctx, $id);
        if ($offer->status !== 'pending_approval') {
            throw new HttpException(409, 'offer_not_pending_approval', 'Only offers waiting for approval can be returned for changes.');
        }
        $note = trim((string) ($input['decisionNote'] ?? $input['note'] ?? ''));
        if ($note === '') {
            throw HttpException::validation(['decisionNote' => 'Explain what needs to change before the offer can be approved.']);
        }
        if (mb_strlen($note) > 1000) {
            throw HttpException::validation(['decisionNote' => 'Review note must be 1000 characters or fewer.']);
        }
        $now = Dates::now();
        $offer->status = 'changes_requested';
        $offer->decidedById = $ctx->user->id;
        $offer->decidedAt = $now;
        $offer->decisionNote = $note;
        $offer->updatedAt = $now;
        $this->repo->saveOffer($offer);
        $this->recordOfferApprovalActivity($ctx, $offer, 'changes_requested', $now, $note);
        $this->publishOfferEvent($ctx, 'offer.changes_requested', $offer, 'offer.changes_requested:' . $offer->id . ':' . $offer->updatedAt);
        $this->notifyOfferSubmitter($ctx, $offer, 'sale_sail_offer_rejected', 'changes_requested:' . $offer->updatedAt);
        return $this->offerView($offer, $ctx);
    }

    /** @return array<string, mixed> */
    public function claimLead(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $lead = $this->findVisibleLeadOrFail($ctx, $id);
        if ($lead->ownerId !== null) {
            throw new HttpException(409, 'lead_already_owned', 'This lead is already assigned to another owner.');
        }
        $now = Dates::now();
        $lead->ownerId = $ctx->user->id;
        if ($lead->ownerTeamId === null) {
            $lead->ownerTeamId = $this->defaultTeamForOwner($ctx, $ctx->user->id);
        }
        $lead->updatedAt = $now;
        $this->repo->saveLead($lead);
        $this->reassignLinkedMail($ctx->tenant->id, $lead->id, null, null, $ctx->user->id, $now, $lead->ownerTeamId);
        $this->recordAssignmentActivity($ctx, $lead->id, null, 'Lead', null, $ctx->user->id, $now, 'claimed');
        return $this->leadDetail($lead, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function assignLead(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $lead = $this->findVisibleLeadOrFail($ctx, $id);
        if (!$this->canAssignRecords($ctx) && $lead->ownerId !== $ctx->user->id) {
            throw HttpException::forbidden('You can only transfer leads you own; ask a sales manager to reassign others.', 'sale_sail_assign_forbidden');
        }
        $ownerId = $this->assignableOwner($ctx, $input['ownerId'] ?? null);
        $errors = [];
        $ownerTeamId = array_key_exists('ownerTeamId', $input)
            ? $this->ownerTeamIdFromInput($ctx, $input, $lead->ownerTeamId, $errors)
            : ($lead->ownerTeamId ?? $this->defaultTeamForOwner($ctx, $ownerId));
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $oldOwner = $lead->ownerId;
        if ($oldOwner === $ownerId && $lead->ownerTeamId === $ownerTeamId) {
            return $this->leadDetail($lead, $ctx);
        }
        $now = Dates::now();
        $lead->ownerId = $ownerId;
        $lead->ownerTeamId = $ownerTeamId;
        $lead->updatedAt = $now;
        $this->repo->saveLead($lead);
        $this->reassignLinkedMail($ctx->tenant->id, $lead->id, null, $oldOwner, $ownerId, $now, $ownerTeamId);
        $this->recordAssignmentActivity($ctx, $lead->id, null, 'Lead', $oldOwner, $ownerId, $now, 'assigned');
        return $this->leadDetail($lead, $ctx);
    }

    /** @return array<string, mixed> */
    public function claimOpportunity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $opportunity = $this->findVisibleOpportunityOrFail($ctx, $id);
        if ($opportunity->ownerId !== null) {
            throw new HttpException(409, 'opportunity_already_owned', 'This opportunity is already assigned to another owner.');
        }
        $now = Dates::now();
        $opportunity->ownerId = $ctx->user->id;
        if ($opportunity->ownerTeamId === null) {
            $opportunity->ownerTeamId = $this->defaultTeamForOwner($ctx, $ctx->user->id);
        }
        $opportunity->updatedAt = $now;
        $this->repo->saveOpportunity($opportunity);
        $this->reassignLinkedMail($ctx->tenant->id, null, $opportunity->id, null, $ctx->user->id, $now, $opportunity->ownerTeamId);
        $this->recordAssignmentActivity($ctx, $opportunity->leadId, $opportunity->id, 'Opportunity', null, $ctx->user->id, $now, 'claimed');
        return $this->opportunityDetail($opportunity, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function assignOpportunity(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $opportunity = $this->findVisibleOpportunityOrFail($ctx, $id);
        if (!$this->canAssignRecords($ctx) && $opportunity->ownerId !== $ctx->user->id) {
            throw HttpException::forbidden('You can only transfer opportunities you own; ask a sales manager to reassign others.', 'sale_sail_assign_forbidden');
        }
        $ownerId = $this->assignableOwner($ctx, $input['ownerId'] ?? null);
        $errors = [];
        $ownerTeamId = array_key_exists('ownerTeamId', $input)
            ? $this->ownerTeamIdFromInput($ctx, $input, $opportunity->ownerTeamId, $errors)
            : ($opportunity->ownerTeamId ?? $this->defaultTeamForOwner($ctx, $ownerId));
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $oldOwner = $opportunity->ownerId;
        if ($oldOwner === $ownerId && $opportunity->ownerTeamId === $ownerTeamId) {
            return $this->opportunityDetail($opportunity, $ctx);
        }
        $now = Dates::now();
        $opportunity->ownerId = $ownerId;
        $opportunity->ownerTeamId = $ownerTeamId;
        $opportunity->updatedAt = $now;
        $this->repo->saveOpportunity($opportunity);
        $this->reassignLinkedMail($ctx->tenant->id, null, $opportunity->id, $oldOwner, $ownerId, $now, $ownerTeamId);
        $this->recordAssignmentActivity($ctx, $opportunity->leadId, $opportunity->id, 'Opportunity', $oldOwner, $ownerId, $now, 'assigned');
        return $this->opportunityDetail($opportunity, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function opportunityChecklist(AuthContextDTO $ctx, string $id, string $itemId, array $input): array
    {
        $this->requireManage($ctx);
        $opportunity = $this->findVisibleOpportunityOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $opportunity->ownerId, 'opportunity', $opportunity->ownerTeamId);
        if ($opportunity->convertedOrganisationId !== null) {
            throw HttpException::conflict('Converted opportunities can no longer change their checklist.', 'opportunity_already_converted');
        }
        $template = $this->checklistTemplate();
        $item = null;
        foreach ($template as $candidate) {
            if ($candidate['id'] === $itemId) {
                $item = $candidate;
                break;
            }
        }
        if ($item === null) {
            throw HttpException::validation(['itemId' => 'Select a valid checklist step.']);
        }
        $checklist = $opportunity->checklist;
        $lead = $opportunity->leadId !== null ? $this->repo->findLead($ctx->tenant->id, $opportunity->leadId) : null;
        $hasFields = array_key_exists('fields', $input) && is_array($input['fields']);
        if ($lead !== null) {
            $company = $lead->companyId !== null ? $this->repo->findCompany($ctx->tenant->id, $lead->companyId) : null;
            $contact = $lead->contactId !== null ? $this->repo->findContact($ctx->tenant->id, $lead->contactId) : null;
            if ($hasFields) {
                $errors = [];
                $sanitized = $this->sanitizeChecklistFields($item, $input['fields'], $errors);
                if ($errors !== []) {
                    throw HttpException::validation($errors);
                }
                $this->applyChecklistFields($lead, $company, $contact, $sanitized);
                $lead->updatedAt = Dates::now();
                $this->repo->saveLead($lead);
            }
            $missing = $this->missingRequiredFieldsForItem($item, $lead, $company, $contact);
            if (array_key_exists('done', $input)) {
                $done = Input::bool($input['done'], true);
                if ($done && $missing !== []) {
                    $errors = [];
                    foreach ($item['fields'] as $field) {
                        if (in_array($field['key'], $missing, true)) {
                            $errors[$field['key']] = $field['label'] . ' is required before this checklist step can be completed.';
                        }
                    }
                    throw HttpException::validation($errors);
                }
                $checklist[$itemId] = $done;
            } elseif ($hasFields) {
                $checklist[$itemId] = $missing === [];
            } else {
                $checklist[$itemId] = !empty($opportunity->checklist[$itemId]);
            }
        } else {
            $checklist[$itemId] = Input::bool($input['done'] ?? true, true);
        }
        $opportunity->checklist = $checklist;
        $opportunity->updatedAt = Dates::now();
        $this->repo->saveOpportunity($opportunity);
        return $this->opportunityDetail($opportunity, $ctx);
    }

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function companies(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $items = $this->repo->companiesForTenant($ctx->tenant->id);
        $visibleCompanyIds = $this->visibleCompanyIds($ctx);
        if ($visibleCompanyIds !== null) {
            $items = array_values(array_filter($items, static fn (SaleSailCompanyDTO $c): bool => in_array($c->id, $visibleCompanyIds, true)));
        }
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailCompanyDTO $c): bool => str_contains(mb_strtolower($c->name . ' ' . $c->industry . ' ' . $c->city . ' ' . $c->country), $search)));
        }
        $teamFilter = $this->teamFilterValue($params);
        if ($teamFilter !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailCompanyDTO $c): bool => ($c->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($c->ownerTeamId ?? '') === '')));
        }
        usort($items, static fn (SaleSailCompanyDTO $a, SaleSailCompanyDTO $b): int => strnatcasecmp($a->name, $b->name));
        $contactCounts = [];
        foreach ($this->repo->contactsForTenant($ctx->tenant->id) as $contact) {
            if ($contact->companyId !== null) {
                $contactCounts[$contact->companyId] = ($contactCounts[$contact->companyId] ?? 0) + 1;
            }
        }
        return ['items' => array_map(fn (SaleSailCompanyDTO $c): array => $this->companyView($c, $contactCounts[$c->id] ?? 0, $ctx), $items), 'total' => count($items), 'teamFilter' => $teamFilter];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createCompany(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validateCompany($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $company = new SaleSailCompanyDTO(
            Ids::new('ssc'), $ctx->tenant->id, $clean['name'], $clean['website'], $clean['industry'],
            $clean['phone'], $clean['city'], $clean['country'], $clean['status'], 'manual', $clean['description'],
            null, null, $now, $now, $clean['ownerTeamId'] ?? null
        );
        $this->repo->saveCompany($company);
        return $this->companyView($company, null, $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateCompany(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findVisibleCompanyOrFail($ctx, $id);
        if ($existing->convertedOrganisationId !== null) {
            throw HttpException::conflict('Converted companies stay linked to their Tiny Tickets customer record and can no longer be edited here.', 'sale_sail_company_converted');
        }
        $merged = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validateCompany($ctx, $merged, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $company = new SaleSailCompanyDTO(
            $existing->id, $existing->tenantId, $clean['name'], $clean['website'], $clean['industry'],
            $clean['phone'], $clean['city'], $clean['country'], $clean['status'], $existing->source, $clean['description'],
            $existing->convertedOrganisationId, $existing->convertedAt, $existing->createdAt, Dates::now(), $clean['ownerTeamId'] ?? $existing->ownerTeamId
        );
        $this->repo->saveCompany($company);
        return $this->companyView($company, null, $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteCompany(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $company = $this->findVisibleCompanyOrFail($ctx, $id);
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
        $visibleContactIds = $this->visibleContactIds($ctx);
        if ($visibleContactIds !== null) {
            $items = array_values(array_filter($items, static fn (SaleSailContactDTO $c): bool => in_array($c->id, $visibleContactIds, true)));
        }
        $companies = $this->companyNames($ctx->tenant->id);
        $search = mb_strtolower(trim((string) ($params['search'] ?? $params['q'] ?? '')));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailContactDTO $c): bool => str_contains(mb_strtolower($c->name . ' ' . $c->email . ' ' . $c->jobTitle), $search)));
        }
        $teamFilter = $this->teamFilterValue($params);
        if ($teamFilter !== '') {
            $items = array_values(array_filter($items, static fn (SaleSailContactDTO $c): bool => ($c->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($c->ownerTeamId ?? '') === '')));
        }
        usort($items, static fn (SaleSailContactDTO $a, SaleSailContactDTO $b): int => strnatcasecmp($a->name, $b->name));
        return ['items' => array_map(fn (SaleSailContactDTO $c): array => $this->contactView($c, $companies, $ctx), $items), 'total' => count($items), 'teamFilter' => $teamFilter];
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
            $clean['phone'], $clean['jobTitle'], $clean['notes'], 'manual', null, null, $now, $now, $clean['ownerTeamId'] ?? null
        );
        $this->repo->saveContact($contact);
        return $this->contactView($contact, $this->companyNames($ctx->tenant->id), $ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateContact(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $existing = $this->findVisibleContactOrFail($ctx, $id);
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
            $existing->convertedContactId, $existing->convertedAt, $existing->createdAt, Dates::now(), $clean['ownerTeamId'] ?? $existing->ownerTeamId
        );
        $this->repo->saveContact($contact);
        return $this->contactView($contact, $this->companyNames($ctx->tenant->id), $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteContact(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $contact = $this->findVisibleContactOrFail($ctx, $id);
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
        $visibleLeads = array_values(array_filter(
            $this->repo->leadsForTenant($ctx->tenant->id),
            fn (SaleSailLeadDTO $lead): bool => $this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)
        ));
        $visibleOpportunities = array_values(array_filter(
            $this->repo->opportunitiesForTenant($ctx->tenant->id),
            fn (SaleSailOpportunityDTO $opp): bool => $this->canViewRecord($ctx, $opp->ownerId, $opp->ownerTeamId)
        ));
        $items = $this->filterVisibleActivities($ctx, $this->repo->activitiesForTenant($ctx->tenant->id), $visibleLeads, $visibleOpportunities);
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
        return ['items' => array_map(fn (SaleSailActivityDTO $a): array => $this->activityView($a, $ctx), $items), 'total' => count($items)];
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
        if ($clean['leadId'] !== null) {
            $lead = $this->findVisibleLeadOrFail($ctx, $clean['leadId']);
            $this->assertRecordManageable($ctx, $lead->ownerId, 'lead', $lead->ownerTeamId);
        }
        if ($clean['opportunityId'] !== null) {
            $opportunity = $this->findVisibleOpportunityOrFail($ctx, $clean['opportunityId']);
            $this->assertRecordManageable($ctx, $opportunity->ownerId, 'opportunity', $opportunity->ownerTeamId);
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
                if (in_array($activity->type, ['call', 'email', 'info_email', 'offering', 'follow_up', 'meeting'], true)) {
                    $lead->lastContactAt = $now;
                }
                if ($activity->type === 'call') {
                    $lead->callAttempts = $lead->callAttempts + 1;
                }
                if (in_array($activity->type, ['call', 'email', 'info_email', 'offering', 'follow_up'], true) && $lead->nextActionType === '') {
                    $lead->nextActionType = $activity->type;
                }
                $lead->updatedAt = $now;
                $this->repo->saveLead($lead);
            }
        }
        return $this->activityView($activity, $ctx);
    }

    /** @return array<string, mixed> */
    public function completeActivity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $activity = $this->findManageableActivityOrFail($ctx, $id);
        $activity->completedAt = $activity->completedAt ?? Dates::now();
        $activity->updatedAt = Dates::now();
        $this->repo->saveActivity($activity);
        return $this->activityView($activity, $ctx);
    }

    /** @return array<string, mixed> */
    public function deleteActivity(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $activity = $this->findManageableActivityOrFail($ctx, $id);
        $this->repo->deleteActivity($ctx->tenant->id, $activity->id);
        return ['deleted' => true, 'id' => $activity->id];
    }

    /** @return array<string, mixed> */
    public function linkedCustomers(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        if ($this->plugins !== null && !$this->plugins->isEnabled($ctx->tenant->id, 'tiny_tickets')) {
            return [
                'available' => false,
                'reason' => 'tiny_tickets_disabled',
                'organisations' => [],
                'contacts' => [],
                'contracts' => [],
                'counts' => ['organisations' => 0, 'contacts' => 0, 'contracts' => 0],
                'source' => 'tiny_tickets',
            ];
        }
        $organisations = $this->customers->organisations($ctx);
        $contacts = $this->customers->contacts($ctx);
        $contracts = $this->customers->contracts($ctx);
        return [
            'available' => true,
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

    private function requireTinyTicketsProvider(AuthContextDTO $ctx): void
    {
        if ($this->plugins !== null && !$this->plugins->isEnabled($ctx->tenant->id, 'tiny_tickets')) {
            throw HttpException::forbidden('Tiny Tickets is disabled for this tenant. Enable it in Apps & plugins to convert Sale Sail records into Tiny Tickets customers.', 'tiny_tickets_disabled');
        }
    }

    /**
     * The caller's focused cold-calling queue: due callbacks and never-called
     * open leads owned by the current user. Future callbacks are excluded until
     * due; when nothing is due, waitUntil is the earliest scheduled callback.
     *
     * @return array<string, mixed>
     */
    public function coldCallingQueue(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $leads = $this->repo->leadsForTenant($tenantId);
        $companies = [];
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            $companies[$company->id] = $company;
        }
        $contactsById = [];
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            $contactsById[$contact->id] = $contact;
        }
        $activitiesByLead = [];
        foreach ($this->repo->activitiesForTenant($tenantId) as $activity) {
            if ($activity->leadId !== null) {
                $activitiesByLead[$activity->leadId][] = $activity;
            }
        }
        foreach ($activitiesByLead as &$activities) {
            usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
            $activities = array_slice($activities, 0, 5);
        }
        unset($activities);
        $campaignsById = [];
        foreach ($this->repo->campaignsForTenant($tenantId) as $campaign) {
            $campaignsById[$campaign->id] = $campaign;
        }

        $due = [];
        $waitUntil = null;
        $scheduled = 0;
        $completed = 0;
        $searchContacts = [];
        foreach ($leads as $lead) {
            if ($lead->ownerId !== $ctx->user->id) {
                continue;
            }
            if (in_array($lead->status, ['converted', 'disqualified'], true)) {
                continue;
            }
            $urgency = $this->leadUrgency($lead, $now);
            $searchContacts[] = [
                'id' => $lead->id,
                'contactName' => $lead->contactName,
                'companyName' => $lead->companyName,
                'email' => $lead->email,
                'phone' => $lead->phone,
                'jobTitle' => $lead->jobTitle,
                'status' => $lead->status,
                'rating' => $lead->rating,
                'callbackAt' => $lead->callbackAt,
                'lastContactAt' => $lead->lastContactAt,
                'nextActionAt' => $lead->nextActionAt,
                'nextActionType' => $lead->nextActionType,
                'callAttempts' => $lead->callAttempts,
                'bestCallTime' => $lead->bestCallTime,
                'doNotCall' => $lead->doNotCall,
                'currentSolution' => $lead->currentSolution,
                'stakeholders' => $lead->stakeholders,
                'campaignId' => $lead->campaignId,
                'campaignName' => $lead->campaignId !== null ? ($campaignsById[$lead->campaignId]->name ?? '') : '',
                'callbackDue' => $lead->callbackAt !== null && Dates::diffMs($now, $lead->callbackAt) <= 0,
                'nextActionOverdue' => $urgency['nextActionOverdue'],
                'stale' => $urgency['stale'],
                'staleDays' => $urgency['staleDays'],
            ];
            if ($lead->doNotCall) {
                continue;
            }
            if ($lead->callbackAt !== null) {
                if (Dates::diffMs($now, $lead->callbackAt) <= 0) {
                    $due[] = $lead;
                } else {
                    $scheduled++;
                    if ($waitUntil === null || strcmp($lead->callbackAt, $waitUntil) < 0) {
                        $waitUntil = $lead->callbackAt;
                    }
                }
            } elseif ($lead->lastContactAt === null) {
                $due[] = $lead;
            } else {
                $completed++;
            }
        }
        usort($due, static function (SaleSailLeadDTO $a, SaleSailLeadDTO $b) use ($now): int {
            $aDue = $a->callbackAt !== null && Dates::diffMs($now, $a->callbackAt) <= 0;
            $bDue = $b->callbackAt !== null && Dates::diffMs($now, $b->callbackAt) <= 0;
            if ($aDue !== $bDue) {
                return $aDue ? -1 : 1;
            }
            if ($aDue && $bDue) {
                return strcmp((string) $a->callbackAt, (string) $b->callbackAt) ?: strcmp($a->id, $b->id);
            }
            return strcmp($a->createdAt, $b->createdAt) ?: strcmp($a->id, $b->id);
        });

        usort($searchContacts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['companyName'], (string) $b['companyName']) ?: strnatcasecmp((string) $a['contactName'], (string) $b['contactName']));
        $items = array_map(
            fn (SaleSailLeadDTO $lead): array => $this->coldCallingLeadView(
                $lead,
                $companies[$lead->companyId ?? ''] ?? null,
                $contactsById[$lead->contactId ?? ''] ?? null,
                $activitiesByLead[$lead->id] ?? []
            ),
            $due
        );

        return [
            'items' => $items,
            'total' => count($items),
            'scheduledCount' => $scheduled,
            'completedCount' => $completed,
            'waitUntil' => $waitUntil,
            'serverNow' => $now,
            'ownerId' => $ctx->user->id,
            'contacts' => $searchContacts,
            'permissions' => ['canManage' => $this->canManage($ctx)],
            'access' => $this->authAccessMap($ctx, 'sale_sail_cold_calling_queue', SaleSailPolicies::queueObject($ctx->tenant->id, $ctx->user->id), SaleSailPolicies::QUEUE_OPERATIONS),
        ];
    }

    /** @return array<string, mixed> */
    public function coldCallingLead(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $lead = $this->findOwnedLeadOrFail($ctx, $id);
        $tenantId = $ctx->tenant->id;
        $company = $lead->companyId !== null ? $this->repo->findCompany($tenantId, $lead->companyId) : null;
        $contact = $lead->contactId !== null ? $this->repo->findContact($tenantId, $lead->contactId) : null;
        $activities = array_values(array_filter(
            $this->repo->activitiesForTenant($tenantId),
            static fn (SaleSailActivityDTO $activity): bool => $activity->leadId === $lead->id
        ));
        usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        return $this->coldCallingLeadView($lead, $company, $contact, array_slice($activities, 0, 5));
    }

    /**
     * Owner-scoped 7-day next-action / callback / expected-close calendar.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function followUpCalendar(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $days = (int) ($params['days'] ?? 7);
        $days = max(1, min(14, $days));
        $start = new \DateTimeImmutable(Dates::day($now) . ' 00:00:00', new \DateTimeZone('UTC'));
        $buckets = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $start->modify('+' . $i . ' days')->format('Y-m-d');
            $buckets[$date] = [
                'date' => $date,
                'items' => [],
            ];
        }
        $endDate = $start->modify('+' . ($days - 1) . ' days')->format('Y-m-d');
        $overdue = [];
        $addLeadItem = function (array $item) use (&$buckets, &$overdue, $now, $start, $endDate): void {
            $date = Dates::day($item['at']);
            if (Dates::diffMs($now, $item['at']) < 0) {
                $overdue[] = $item + ['overdue' => true, 'date' => $date];
                return;
            }
            if ($date >= $start->format('Y-m-d') && $date <= $endDate && isset($buckets[$date])) {
                $buckets[$date]['items'][] = $item + ['overdue' => false, 'date' => $date];
            }
        };
        foreach ($this->repo->leadsForTenant($tenantId) as $lead) {
            if ($lead->ownerId !== $ctx->user->id || in_array($lead->status, ['converted', 'disqualified'], true) || $lead->doNotCall) {
                continue;
            }
            $base = [
                'leadId' => $lead->id,
                'companyName' => $lead->companyName,
                'contactName' => $lead->contactName,
                'status' => $lead->status,
                'rating' => $lead->rating,
            ];
            if ($lead->nextActionAt !== null) {
                $addLeadItem($base + [
                    'kind' => 'next_action',
                    'at' => $lead->nextActionAt,
                    'actionType' => $lead->nextActionType !== '' ? $lead->nextActionType : 'follow_up',
                ]);
            }
            if ($lead->callbackAt !== null && $lead->callbackAt !== $lead->nextActionAt) {
                $addLeadItem($base + [
                    'kind' => 'callback',
                    'at' => $lead->callbackAt,
                    'actionType' => 'call',
                ]);
            }
        }
        foreach ($this->repo->opportunitiesForTenant($tenantId) as $opportunity) {
            if ($opportunity->ownerId !== $ctx->user->id || in_array($opportunity->stage, ['won', 'lost'], true) || $opportunity->convertedOrganisationId !== null) {
                continue;
            }
            if ($opportunity->expectedCloseDate === null) {
                continue;
            }
            $date = $opportunity->expectedCloseDate;
            if ($date >= $start->format('Y-m-d') && $date <= $endDate && isset($buckets[$date])) {
                $buckets[$date]['items'][] = [
                    'kind' => 'opportunity_close',
                    'opportunityId' => $opportunity->id,
                    'companyName' => $opportunity->companyName,
                    'contactName' => $opportunity->contactName,
                    'name' => $opportunity->name,
                    'stage' => $opportunity->stage,
                    'at' => $date,
                    'date' => $date,
                    'actionType' => 'close',
                    'overdue' => false,
                ];
            }
        }
        $sortItems = static function (array &$items): void {
            usort($items, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']) ?: strcmp((string) ($a['companyName'] ?? ''), (string) ($b['companyName'] ?? '')));
        };
        $sortItems($overdue);
        foreach ($buckets as &$bucket) {
            $sortItems($bucket['items']);
        }
        unset($bucket);
        return [
            'startDate' => $start->format('Y-m-d'),
            'endDate' => $endDate,
            'days' => array_values($buckets),
            'overdue' => $overdue,
            'serverNow' => $now,
        ];
    }

    /**
     * Capture a referral from a cold call: creates a new lead for the referred
     * person under the same company/campaign and stores the old contact as referrer.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function referColdCall(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $old = $this->findOwnedLeadOrFail($ctx, $id);
        if (in_array($old->status, ['converted', 'disqualified'], true)) {
            throw HttpException::conflict('Only active cold-call leads can be referred.', 'sale_sail_lead_not_found');
        }
        $errors = [];
        $contactName = trim((string) ($input['contactName'] ?? ''));
        if (mb_strlen($contactName) < 2 || mb_strlen($contactName) > 120) {
            $errors['contactName'] = 'Referred contact name must be between 2 and 120 characters.';
        }
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if (!Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid email address for the referred person.';
        }
        $phone = trim((string) ($input['phone'] ?? ''));
        if (mb_strlen($phone) > 60) { $errors['phone'] = 'Phone must be 60 characters or fewer.'; }
        $jobTitle = trim((string) ($input['jobTitle'] ?? ''));
        if (mb_strlen($jobTitle) > 100) { $errors['jobTitle'] = 'Role must be 100 characters or fewer.'; }
        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 5000) { $errors['notes'] = 'Referral notes must be 5000 characters or fewer.'; }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $created = $this->createLead($ctx, [
            'companyName' => $old->companyName, 'contactName' => $contactName, 'email' => $email,
            'phone' => $phone, 'jobTitle' => $jobTitle, 'source' => 'referral', 'status' => 'new',
            'rating' => $old->rating, 'ownerId' => $old->ownerId ?: $ctx->user->id,
            'estimatedValue' => $old->estimatedValue, 'currency' => $old->currency,
            'campaignId' => $old->campaignId ?? '', 'interest' => $old->interest,
            'notes' => $notes !== '' ? $notes : ('Referred by ' . $old->contactName . '.'),
            'bestCallTime' => $old->bestCallTime, 'currentSolution' => $old->currentSolution,
            'stakeholders' => $old->stakeholders, 'keyPeople' => $old->keyPeople,
            'employees' => $old->employees, 'annualTurnover' => $old->annualTurnover, 'profitTrend' => $old->profitTrend,
            'callScriptOverride' => $old->callScriptOverride,
            'referrerName' => $old->contactName, 'referrerEmail' => $old->email, 'referrerPhone' => $old->phone,
            'referredFromLeadId' => $old->id,
        ]);
        $newLead = $this->repo->findLead($ctx->tenant->id, (string) $created['id']);
        if ($newLead !== null) {
            $newLead->referrerName = $old->contactName;
            $newLead->referrerEmail = $old->email;
            $newLead->referrerPhone = $old->phone;
            $newLead->referredFromLeadId = $old->id;
            $newLead->updatedAt = Dates::now();
            $this->repo->saveLead($newLead);
        }
        $now = Dates::now();
        $old->lastContactAt = $now;
        $old->callbackAt = null;
        $old->nextActionAt = null;
        $old->nextActionType = '';
        $old->callAttempts = $old->callAttempts + 1;
        $old->status = $old->status === 'new' ? 'working' : $old->status;
        $old->updatedAt = $now;
        $this->repo->saveLead($old);
        $this->repo->saveActivity(new SaleSailActivityDTO(
            Ids::new('ssa'), $ctx->tenant->id, $old->id, null, 'call', 'Referred to ' . $contactName,
            trim('Referred to ' . $contactName . ($jobTitle !== '' ? ' (' . $jobTitle . ')' : '') . ($phone !== '' ? ' - ' . $phone : '') . ($notes !== '' ? "\n" . $notes : '')),
            'outbound', null, $now, $ctx->user->id, 'manual', null, $now, $now
        ));
        return [
            'lead' => $newLead !== null ? $this->leadDetail($newLead) : $created,
            'referredFrom' => $this->leadDetail($old),
            'queue' => $this->coldCallingQueue($ctx),
        ];
    }

    /**
     * Record a cold-call outcome (called, no_answer, callback, not_interested)
     * for one lead in the caller's queue. Callback requires a future callbackAt
     * and removes the lead from the due queue until that time.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function coldCallingOutcome(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $lead = $this->findOwnedLeadOrFail($ctx, $id);
        if ($lead->status === 'converted') {
            throw HttpException::conflict('Converted leads are no longer in the cold-calling queue.', 'lead_already_converted');
        }
        if ($lead->status === 'disqualified') {
            throw HttpException::conflict('Disqualified leads are no longer in the cold-calling queue.', 'lead_disqualified');
        }
        if ($lead->doNotCall) {
            throw HttpException::conflict('This lead is marked do not call. Remove the flag before logging a call.', 'lead_do_not_call');
        }
        $outcome = strtolower(trim((string) ($input['outcome'] ?? 'called')));
        if (!in_array($outcome, ['called', 'no_answer', 'callback', 'not_interested'], true)) {
            throw HttpException::validation(['outcome' => 'Select a valid call outcome.']);
        }
        $now = Dates::now();
        $errors = [];
        $callbackAt = null;
        if ($outcome === 'callback') {
            $callbackAt = $this->normaliseDateTime($input['callbackAt'] ?? null);
            if ($callbackAt === null) {
                $errors['callbackAt'] = 'Choose a valid callback date and time.';
            } elseif (Dates::diffMs($now, $callbackAt) <= 0) {
                $errors['callbackAt'] = 'Callback time must be in the future.';
            }
        }
        $merged = $lead->toArray();
        foreach (['interest', 'notes', 'nextStep', 'rating', 'nextActionAt', 'nextActionType'] as $field) {
            if (array_key_exists($field, $input)) {
                $merged[$field] = $input[$field];
            }
        }
        if ($outcome === 'not_interested') {
            $merged['status'] = 'disqualified';
        }
        $clean = $this->validateLead($ctx, $merged, $lead, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $status = $outcome === 'not_interested' ? 'disqualified' : ($lead->status === 'new' ? 'working' : $lead->status);
        $lead->status = $status;
        $lead->rating = $clean['rating'];
        $lead->interest = $clean['interest'];
        $lead->notes = $clean['notes'];
        $lead->nextStep = $clean['nextStep'];
        $nextActionAt = $clean['nextActionAt'];
        $nextActionType = $clean['nextActionType'];
        $explicitNextActionAt = array_key_exists('nextActionAt', $input) && trim((string) ($input['nextActionAt'] ?? '')) !== '';
        if ($outcome === 'not_interested') {
            $nextActionAt = null;
            $nextActionType = '';
        } elseif (!$explicitNextActionAt) {
            if ($outcome === 'callback' && $callbackAt !== null) {
                $nextActionAt = $callbackAt;
                $nextActionType = 'call';
            } elseif ($outcome === 'no_answer') {
                $nextActionAt = Dates::addMinutes($now, 240);
                $nextActionType = 'call';
            } elseif ($outcome === 'called') {
                $nextActionAt = (new \DateTimeImmutable($now))->modify('+1 day')->setTime(9, 0, 0)->format('Y-m-d\TH:i:s.v\Z');
                $nextActionType = $nextActionType !== '' ? $nextActionType : 'follow_up';
            }
        }
        $lead->nextActionAt = $nextActionAt;
        $lead->nextActionType = $nextActionType;
        $lead->callAttempts = $lead->callAttempts + 1;
        $lead->lastContactAt = $now;
        $lead->callbackAt = $outcome === 'callback' ? $callbackAt : null;
        $lead->updatedAt = $now;
        $this->repo->saveLead($lead);

        $subjects = [
            'called' => 'Cold call - connected',
            'no_answer' => 'Cold call - no answer',
            'callback' => 'Cold call - callback scheduled',
            'not_interested' => 'Cold call - not interested',
        ];
        $bodyParts = [];
        if ($lead->interest !== '') {
            $bodyParts[] = 'Interest: ' . $lead->interest;
        }
        if ($lead->notes !== '') {
            $bodyParts[] = $lead->notes;
        }
        if ($lead->nextStep !== '') {
            $bodyParts[] = 'Next step: ' . $lead->nextStep;
        }
        if ($lead->nextActionAt !== null) {
            $bodyParts[] = 'Next action: ' . ($lead->nextActionType !== '' ? $lead->nextActionType . ' at ' : '') . $lead->nextActionAt;
        }
        if ($callbackAt !== null) {
            $bodyParts[] = 'Callback: ' . $callbackAt;
        }
        $this->repo->saveActivity(new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $ctx->tenant->id,
            leadId: $lead->id,
            opportunityId: null,
            type: 'call',
            subject: $subjects[$outcome],
            body: mb_substr(implode("\n", $bodyParts), 0, 5000),
            direction: 'outbound',
            dueAt: null,
            completedAt: $now,
            ownerId: $ctx->user->id,
            source: 'manual',
            externalId: null,
            createdAt: $now,
            updatedAt: $now,
        ));

        return [
            'lead' => $this->leadDetail($lead),
            'queue' => $this->coldCallingQueue($ctx),
        ];
    }

    /**
     * Import CSV, JSON or vCard contacts as Sale Sail leads assigned to the
     * importing user. Supports row-level validation errors and updates existing
     * non-converted leads by email instead of duplicating them.
     *
     * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file
     * @return array<string, mixed>
     */
    public function importContacts(AuthContextDTO $ctx, array $file): array
    {
        $this->requireManage($ctx);
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            throw HttpException::validation(['file' => 'Choose a CSV, JSON or vCard file to import.']);
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw HttpException::validation(['file' => 'The uploaded file could not be read.']);
        }
        $maxBytes = 5 * 1024 * 1024;
        $declaredSize = (int) ($file['size'] ?? 0);
        if ($declaredSize > $maxBytes || (int) filesize($tmp) > $maxBytes) {
            throw HttpException::validation(['file' => 'The import file is too large (maximum 5 MB).']);
        }
        $contents = file_get_contents($tmp);
        if ($contents === false) {
            throw HttpException::validation(['file' => 'The uploaded file could not be read.']);
        }
        if (strlen($contents) > $maxBytes) {
            throw HttpException::validation(['file' => 'The import file is too large (maximum 5 MB).']);
        }
        $name = strtolower(trim((string) ($file['name'] ?? '')));
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $format = match ($extension) {
            'csv', 'tsv' => 'csv',
            'json' => 'json',
            'vcf', 'vcard' => 'vcard',
            default => $this->detectImportFormat($contents),
        };
        if ($format === null) {
            throw HttpException::validation(['file' => 'Unsupported file type. Upload a CSV, JSON or vCard (.vcf) file.']);
        }
        $records = match ($format) {
            'csv' => $this->parseCsvContacts($contents),
            'json' => $this->parseJsonContacts($contents),
            'vcard' => $this->parseVcardContacts($contents),
            default => [],
        };
        if ($records === []) {
            throw HttpException::validation(['file' => 'No contacts were found in the file.']);
        }
        if (count($records) > 5000) {
            throw HttpException::validation(['file' => 'Too many records in one import (maximum 5000).']);
        }

        $tenantId = $ctx->tenant->id;
        $existingLeads = $this->repo->leadsForTenant($tenantId);
        $leadsByEmail = [];
        foreach ($existingLeads as $existingLead) {
            if ($existingLead->email !== '') {
                $leadsByEmail[$existingLead->email] ??= $existingLead;
            }
        }
        $imported = 0;
        $updated = 0;
        $skipped = 0;
        $createdCompanies = 0;
        $createdContacts = 0;
        $errors = [];
        foreach ($records as $index => $rawRecord) {
            $rowNumber = $index + 1;
            if (!is_array($rawRecord)) {
                continue;
            }
            $record = $this->normaliseImportRecord($rawRecord);
            if ($record['companyName'] === '' && $record['contactName'] === '' && $record['email'] === '') {
                continue;
            }
            $rowErrors = [];
            if ($record['ownerEmail'] !== '' || $record['ownerId'] !== '') {
                $ownerId = $this->resolveImportOwner($ctx, $record, $rowErrors);
            } else {
                $ownerId = $ctx->user->id;
            }
            $existingLead = $record['email'] !== '' ? ($leadsByEmail[$record['email']] ?? null) : null;
            if ($existingLead !== null && $existingLead->status === 'converted') {
                $rowErrors['email'] = 'This contact already belongs to a converted lead.';
            }
            $provided = $record['_provided'];
            $leadInput = $record;
            $leadInput['ownerId'] = $ownerId;
            if ($existingLead !== null) {
                if (!in_array('source', $provided, true)) {
                    $leadInput['source'] = $existingLead->source;
                }
                if (!in_array('status', $provided, true)) {
                    $leadInput['status'] = $existingLead->status;
                }
                if (!in_array('rating', $provided, true)) {
                    $leadInput['rating'] = $existingLead->rating;
                }
                if (!in_array('currency', $provided, true)) {
                    $leadInput['currency'] = $existingLead->currency;
                }
                if (!in_array('estimatedValue', $provided, true)) {
                    $leadInput['estimatedValue'] = $existingLead->estimatedValue;
                }
                if (!in_array('notes', $provided, true)) {
                    $leadInput['notes'] = $existingLead->notes;
                }
                if (!in_array('nextStep', $provided, true)) {
                    $leadInput['nextStep'] = $existingLead->nextStep;
                }
                if (!in_array('interest', $provided, true)) {
                    $leadInput['interest'] = $existingLead->interest;
                }
                if (!in_array('callbackAt', $provided, true)) {
                    $leadInput['callbackAt'] = $existingLead->callbackAt;
                }
                if (!in_array('owner', $provided, true)) {
                    $leadInput['ownerId'] = $existingLead->ownerId;
                }
                if (!in_array('phone', $provided, true)) {
                    $leadInput['phone'] = $existingLead->phone;
                }
                if (!in_array('jobTitle', $provided, true)) {
                    $leadInput['jobTitle'] = $existingLead->jobTitle;
                }
            }
            $campaignValue = trim((string) ($record['campaign'] ?? ''));
            if ($campaignValue !== '') {
                $campaignId = null;
                foreach ($this->repo->campaignsForTenant($tenantId) as $campaign) {
                    if ($campaign->id === $campaignValue || strcasecmp($campaign->name, $campaignValue) === 0) {
                        $campaignId = $campaign->id;
                        break;
                    }
                }
                if ($campaignId === null) {
                    $rowErrors['campaign'] = 'Select an existing campaign.';
                } else {
                    $leadInput['campaignId'] = $campaignId;
                }
            }
            $leadInput['email'] = strtolower(trim((string) ($leadInput['email'] ?? '')));
            $clean = $this->validateLead($ctx, $leadInput, $existingLead, $rowErrors);
            $companyInput = [
                'name' => $clean['companyName'],
                'status' => 'prospect',
                'website' => $record['website'],
                'industry' => $record['industry'],
                'phone' => $record['companyPhone'],
                'city' => $record['city'],
                'country' => $record['country'],
                'description' => $record['description'],
            ];
            $companyErrors = [];
            $companyClean = $this->validateCompany($ctx, $companyInput, null, $companyErrors);
            foreach ($companyErrors as $field => $message) {
                if (!isset($rowErrors[$field])) {
                    $rowErrors[$field] = $message;
                }
            }
            if (mb_strlen($record['contactNotes']) > 2000) {
                $rowErrors['contactNotes'] = 'Contact notes must be 2000 characters or fewer.';
            }
            if ($rowErrors !== []) {
                $skipped++;
                if (count($errors) < 100) {
                    $errors[] = ['row' => $rowNumber, 'fields' => $rowErrors, 'message' => (string) (reset($rowErrors) ?: 'Invalid contact row.')];
                }
                continue;
            }
            $now = Dates::now();
            [$company, $companyCreated] = $this->upsertImportedCompany($tenantId, $companyClean, $record, $clean['source'], $now);
            if ($companyCreated) {
                $createdCompanies++;
            }
            [$contact, $contactCreated] = $this->upsertImportedContact($tenantId, $company->id, $clean, $record, $now);
            if ($contactCreated) {
                $createdContacts++;
            }
            if ($existingLead !== null) {
                $existingLead->companyId = $company->id;
                $existingLead->contactId = $contact->id;
                $existingLead->companyName = $clean['companyName'];
                $existingLead->contactName = $clean['contactName'];
                $existingLead->email = $clean['email'];
                $existingLead->phone = $clean['phone'];
                $existingLead->jobTitle = $clean['jobTitle'];
                $existingLead->source = $clean['source'];
                $existingLead->status = $clean['status'];
                $existingLead->rating = $clean['rating'];
                $existingLead->ownerId = $clean['ownerId'];
                $existingLead->estimatedValue = $clean['estimatedValue'];
                $existingLead->currency = $clean['currency'];
                $existingLead->notes = $clean['notes'];
                $existingLead->nextStep = $clean['nextStep'];
                $existingLead->interest = $clean['interest'];
                $existingLead->callbackAt = $clean['callbackAt'];
                $existingLead->campaignId = $clean['campaignId'];
                $existingLead->companyNotes = $clean['companyNotes'];
                $existingLead->contactNotes = $clean['contactNotes'];
                $existingLead->callScriptOverride = $clean['callScriptOverride'];
                $existingLead->employees = $clean['employees'];
                $existingLead->annualTurnover = $clean['annualTurnover'];
                $existingLead->profitTrend = $clean['profitTrend'];
                $existingLead->keyPeople = $clean['keyPeople'];
                $existingLead->referrerName = $clean['referrerName'];
                $existingLead->referrerEmail = $clean['referrerEmail'];
                $existingLead->referrerPhone = $clean['referrerPhone'];
                $existingLead->referredFromLeadId = $clean['referredFromLeadId'];
                $existingLead->updatedAt = $now;
                $this->repo->saveLead($existingLead);
                $leadsByEmail[$existingLead->email] = $existingLead;
                $updated++;
            } else {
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
                    checklist: [],
                    createdAt: $now,
                    updatedAt: $now,
                    interest: $clean['interest'],
                    callbackAt: $clean['callbackAt'],
                    campaignId: $clean['campaignId'],
                    companyNotes: $clean['companyNotes'],
                    contactNotes: $clean['contactNotes'],
                    callScriptOverride: $clean['callScriptOverride'],
                    employees: $clean['employees'],
                    annualTurnover: $clean['annualTurnover'],
                    profitTrend: $clean['profitTrend'],
                    keyPeople: $clean['keyPeople'],
                    referrerName: $clean['referrerName'],
                    referrerEmail: $clean['referrerEmail'],
                    referrerPhone: $clean['referrerPhone'],
                    referredFromLeadId: $clean['referredFromLeadId'],
                    ownerTeamId: $clean['ownerTeamId'] ?? null,
                );
                $this->repo->saveLead($lead);
                $leadsByEmail[$lead->email] = $lead;
                $imported++;
            }
        }

        return [
            'format' => $format,
            'total' => count($records),
            'imported' => $imported,
            'updated' => $updated,
            'skipped' => $skipped,
            'createdCompanies' => $createdCompanies,
            'createdContacts' => $createdContacts,
            'errors' => $errors,
            'errorCount' => $skipped,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function transferLead(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        if (!$this->allows($ctx, 'app:sale_sail:transfer')) {
            throw HttpException::forbidden('Your role cannot transfer leads into Tiny Tickets.', 'sale_sail_transfer_forbidden');
        }
        $lead = $this->findVisibleLeadOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $lead->ownerId, 'lead', $lead->ownerTeamId);
        if ($lead->status === 'converted' || $lead->convertedOrganisationId !== null) {
            throw HttpException::conflict('This lead has already been transferred into Tiny Tickets.', 'lead_already_converted');
        }
        if ($lead->status === 'disqualified') {
            throw HttpException::conflict('Disqualified leads cannot be transferred.', 'lead_disqualified');
        }
        $checklistCompany = $lead->companyId !== null ? $this->repo->findCompany($ctx->tenant->id, $lead->companyId) : null;
        $checklistContact = $lead->contactId !== null ? $this->repo->findContact($ctx->tenant->id, $lead->contactId) : null;
        $state = $this->leadChecklistState($lead, $checklistCompany, $checklistContact);
        $progress = $state['progress'];
        if (!$progress['complete']) {
            $details = ['missing' => $progress['missing']];
            if ($state['missingFields'] !== []) {
                $details['missingFields'] = $state['missingFields'];
            }
            throw new HttpException(409, 'checklist_incomplete', 'Finish the cold-call checklist and its required preparation fields before converting this lead to Tiny Tickets.', $details);
        }
        if (array_key_exists('offerAccepted', $input) && Input::bool($input['offerAccepted'], false) && !array_key_exists('stage', $input)) {
            $input['stage'] = 'won';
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
        $this->requireTinyTicketsProvider($ctx);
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
                $company->description, $organisationId, $now, $company->createdAt, $now, $company->ownerTeamId
            ));
        }
        $contact = $lead->contactId !== null ? $this->repo->findContact($tenantId, $lead->contactId) : null;
        if ($contact !== null) {
            $this->repo->saveContact(new SaleSailContactDTO(
                $contact->id, $contact->tenantId, $contact->companyId, $contact->name, $contact->email,
                $contact->phone, $contact->jobTitle, $contact->notes, $contact->source,
                $contactId, $now, $contact->createdAt, $now, $contact->ownerTeamId
            ));
        }

        $stage = $transfer['stage'];
        $amount = $transfer['amount'];
        $probability = $transfer['probability'];
        $opportunity = new SaleSailOpportunityDTO(
            id: Ids::new('sso'),
            tenantId: $tenantId,
            leadId: $lead->id,
            name: $transfer['opportunityName'] !== '' ? $transfer['opportunityName'] : mb_substr($lead->companyName . ' - ' . $lead->contactName, 0, 160),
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
            ownerTeamId: $lead->ownerTeamId,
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
        $onboarding = $this->createOnboardingPlan($ctx, $ctx->tenant->id, $lead->id, $lead->convertedOpportunityId, $lead->companyName, $lead->contactName, $lead->ownerId, $now);

        return [
            'transferred' => true,
            'lead' => $this->leadDetail($lead, $ctx),
            'opportunity' => $this->opportunityDetail($opportunity, $ctx),
            'organisation' => $transferred['organisation'],
            'contact' => $transferred['contact'],
            'contract' => $transferred['contract'] ?? null,
            'onboarding' => $onboarding,
        ];
    }

    /**
     * Convert a won opportunity (offer accepted) into Tiny Tickets customer
     * records and create a lightweight onboarding task plan.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function transferOpportunity(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        if (!$this->allows($ctx, 'app:sale_sail:transfer')) {
            throw HttpException::forbidden('Your role cannot convert opportunities into Tiny Tickets customers.', 'sale_sail_transfer_forbidden');
        }
        $tenantId = $ctx->tenant->id;
        $opportunity = $this->findVisibleOpportunityOrFail($ctx, $id);
        $this->assertRecordManageable($ctx, $opportunity->ownerId, 'opportunity', $opportunity->ownerTeamId);
        if ($opportunity->convertedOrganisationId !== null) {
            throw HttpException::conflict('This opportunity has already been converted into Tiny Tickets.', 'opportunity_already_converted');
        }
        if ($opportunity->stage === 'lost') {
            throw HttpException::conflict('Lost opportunities cannot be converted into customers.', 'sale_sail_opportunity_lost');
        }
        if ($opportunity->stage !== 'won') {
            throw HttpException::conflict('Move the opportunity to Won (offer accepted) before converting it into a customer.', 'opportunity_not_won');
        }
        // Opportunities are already past preparation when an offer is won; do not block
        // customer conversion on the lead/prep checklist UI.
        $linkedLead = $opportunity->leadId !== null ? $this->repo->findLead($tenantId, $opportunity->leadId) : null;
        $now = Dates::now();
        $validationLead = $linkedLead !== null ? clone $linkedLead : new SaleSailLeadDTO(
            '', $tenantId, null, null, $opportunity->companyName, $opportunity->contactName, $opportunity->email,
            '', '', 'manual', 'qualified', 'warm', $opportunity->ownerId, $opportunity->amount, $opportunity->currency,
            $opportunity->notes, $opportunity->nextStep, $opportunity->checklist, createdAt: $now, updatedAt: $now
        );
        if ($linkedLead !== null) {
            $validationLead->companyName = $opportunity->companyName !== '' ? $opportunity->companyName : $linkedLead->companyName;
            $validationLead->contactName = $opportunity->contactName !== '' ? $opportunity->contactName : $linkedLead->contactName;
            $validationLead->email = $opportunity->email !== '' ? $opportunity->email : $linkedLead->email;
            $validationLead->estimatedValue = $opportunity->amount;
            $validationLead->currency = $opportunity->currency;
            $validationLead->ownerId = $opportunity->ownerId ?? $linkedLead->ownerId;
        }
        $transferInput = $input;
        $transferInput['stage'] = 'won';
        $errors = [];
        $transfer = $this->validateTransferInput($ctx, $validationLead, $transferInput, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $createContract = $transfer['createContract'];
        $companyName = $validationLead->companyName;
        $contactName = $validationLead->contactName;
        $email = $validationLead->email;
        $payload = [
            'companyName' => $companyName,
            'contactName' => $contactName,
            'email' => $email,
            'phone' => $validationLead->phone,
            'jobTitle' => $validationLead->jobTitle,
            'notes' => $validationLead->notes !== '' ? $validationLead->notes : $opportunity->notes,
            'description' => 'Transferred from Sale Sail opportunity ' . $opportunity->id . '.',
            'createContract' => $createContract,
        ];
        if ($createContract) {
            $payload['contractName'] = $transfer['contractName'] !== '' ? $transfer['contractName'] : $companyName . ' agreement';
            $payload['contractReference'] = $transfer['contractReference'];
        }
        $this->requireTinyTicketsProvider($ctx);
        $transferred = $this->customers->transfer($ctx, $payload);
        $organisationId = (string) ($transferred['organisation']['id'] ?? '');
        $contactId = (string) ($transferred['contact']['id'] ?? '');
        $contractId = isset($transferred['contract']['id']) ? (string) $transferred['contract']['id'] : null;

        // Mark matching prospect company/contact converted (prefer the linked lead records).
        $prospectCompany = $linkedLead?->companyId !== null ? $this->repo->findCompany($tenantId, (string) $linkedLead->companyId) : null;
        if ($prospectCompany === null) {
            foreach ($this->repo->companiesForTenant($tenantId) as $candidate) {
                if (strcasecmp($candidate->name, $companyName) === 0) {
                    $prospectCompany = $candidate;
                    break;
                }
            }
        }
        if ($prospectCompany !== null && $prospectCompany->convertedOrganisationId === null) {
            $this->repo->saveCompany(new SaleSailCompanyDTO(
                $prospectCompany->id, $prospectCompany->tenantId, $prospectCompany->name, $prospectCompany->website, $prospectCompany->industry,
                $prospectCompany->phone, $prospectCompany->city, $prospectCompany->country, 'active', $prospectCompany->source,
                $prospectCompany->description, $organisationId, $now, $prospectCompany->createdAt, $now, $prospectCompany->ownerTeamId
            ));
        }
        $prospectContact = $linkedLead?->contactId !== null ? $this->repo->findContact($tenantId, (string) $linkedLead->contactId) : null;
        if ($prospectContact === null) {
            foreach ($this->repo->contactsForTenant($tenantId) as $candidate) {
                if (strcasecmp($candidate->email, $email) === 0) {
                    $prospectContact = $candidate;
                    break;
                }
            }
        }
        if ($prospectContact !== null && $prospectContact->convertedContactId === null) {
            $this->repo->saveContact(new SaleSailContactDTO(
                $prospectContact->id, $prospectContact->tenantId, $prospectContact->companyId, $prospectContact->name, $prospectContact->email,
                $prospectContact->phone, $prospectContact->jobTitle, $prospectContact->notes, $prospectContact->source,
                $contactId, $now, $prospectContact->createdAt, $now, $prospectContact->ownerTeamId
            ));
        }

        if ($linkedLead !== null) {
            $linkedLead->status = 'converted';
            $linkedLead->companyName = $companyName;
            $linkedLead->contactName = $contactName;
            $linkedLead->convertedOrganisationId = $organisationId;
            $linkedLead->convertedContactId = $contactId;
            $linkedLead->convertedContractId = $contractId;
            $linkedLead->convertedOpportunityId = $opportunity->id;
            $linkedLead->convertedAt = $now;
            $linkedLead->updatedAt = $now;
            $this->repo->saveLead($linkedLead);
        }
        $winReason = trim((string) ($input['winReason'] ?? $opportunity->winReason));
        if (mb_strlen($winReason) > 500) {
            throw HttpException::validation(['winReason' => 'Win reason must be 500 characters or fewer.']);
        }
        $convertedOpportunity = new SaleSailOpportunityDTO(
            $opportunity->id,
            $opportunity->tenantId,
            $opportunity->leadId,
            $opportunity->name,
            $companyName,
            $contactName,
            $email,
            'won',
            $transfer['amount'],
            $opportunity->currency,
            $transfer['probability'],
            $transfer['expectedCloseDate'] ?? $opportunity->expectedCloseDate,
            $opportunity->ownerId,
            $transfer['nextStep'] !== '' ? $transfer['nextStep'] : $opportunity->nextStep,
            $opportunity->notes !== '' ? $opportunity->notes : $validationLead->notes,
            '',
            $opportunity->checklist,
            $opportunity->closedAt ?? $now,
            $opportunity->createdAt,
            $now,
            $organisationId,
            $contactId,
            $contractId,
            $now,
            $winReason,
            $opportunity->ownerTeamId ?? $linkedLead?->ownerTeamId
        );
        $this->repo->saveOpportunity($convertedOpportunity);
        $onboarding = $this->createOnboardingPlan($ctx, $tenantId, $linkedLead?->id, $opportunity->id, $companyName, $contactName, $opportunity->ownerId ?? $ctx->user->id, $now);
        return [
            'transferred' => true,
            'converted' => true,
            'opportunity' => $this->opportunityDetail($convertedOpportunity, $ctx),
            'lead' => $linkedLead !== null ? $this->leadDetail($linkedLead, $ctx) : null,
            'organisation' => $transferred['organisation'],
            'contact' => $transferred['contact'],
            'contract' => $transferred['contract'] ?? null,
            'onboarding' => $onboarding,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function createOnboardingPlan(AuthContextDTO $ctx, string $tenantId, ?string $leadId, ?string $opportunityId, string $companyName, string $contactName, ?string $ownerId, string $now): array
    {
        $created = [];
        $ownerId = $ownerId ?? $ctx->user->id;
        $key = $leadId ?? $opportunityId ?? Ids::new('ssa');
        foreach ($this->onboardingTemplate() as $step) {
            $dueDate = (new \DateTimeImmutable($now))
                ->modify('+' . (int) $step['dueDays'] . ' days')
                ->format('Y-m-d');
            $activity = new SaleSailActivityDTO(
                Ids::new('ssa'),
                $tenantId,
                $leadId,
                $opportunityId,
                'task',
                'Onboarding: ' . $step['label'],
                'Customer onboarding step for ' . $companyName . ' after the offer was accepted.',
                '',
                $dueDate,
                null,
                $ownerId,
                'onboarding',
                'onboarding:' . $key . ':' . $step['id'],
                $now,
                $now
            );
            $this->repo->saveActivity($activity);
            $created[] = $this->activityView($activity);
        }
        return $created;
    }

    /** @return array<string, mixed> */
    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function reports(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        if (!$this->allows($ctx, 'app:sale_sail:reports.view')) {
            throw HttpException::forbidden('Your role cannot view Sale Sail reports.', 'sale_sail_reports_forbidden');
        }
        $tenantId = $ctx->tenant->id;
        $visibleLeads = array_values(array_filter(
            $this->repo->leadsForTenant($tenantId),
            fn (SaleSailLeadDTO $lead): bool => $this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)
        ));
        $visibleOpportunities = array_values(array_filter(
            $this->repo->opportunitiesForTenant($tenantId),
            fn (SaleSailOpportunityDTO $opp): bool => $this->canViewRecord($ctx, $opp->ownerId, $opp->ownerTeamId)
        ));
        $visibleActivities = $this->filterVisibleActivities(
            $ctx,
            $this->repo->activitiesForTenant($tenantId),
            $visibleLeads,
            $visibleOpportunities
        );
        $ownerFilter = $this->ownerFilterValue($params);
        $teamFilter = $this->teamFilterValue($params);
        $leads = $ownerFilter === '' ? $visibleLeads : array_values(array_filter($visibleLeads, fn (SaleSailLeadDTO $lead): bool => $this->ownerMatchesFilter($lead->ownerId, $ctx, $ownerFilter)));
        $opportunities = $ownerFilter === '' ? $visibleOpportunities : array_values(array_filter($visibleOpportunities, fn (SaleSailOpportunityDTO $opp): bool => $this->ownerMatchesFilter($opp->ownerId, $ctx, $ownerFilter)));
        $activities = $ownerFilter === '' ? $visibleActivities : array_values(array_filter($visibleActivities, fn (SaleSailActivityDTO $activity): bool => $this->ownerMatchesFilter($activity->ownerId, $ctx, $ownerFilter)));
        if ($teamFilter !== '') {
            $matchedLeadIds = [];
            $leads = array_values(array_filter($leads, static function (SaleSailLeadDTO $lead) use ($teamFilter, &$matchedLeadIds): bool {
                $ok = ($lead->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($lead->ownerTeamId ?? '') === '');
                if ($ok) { $matchedLeadIds[$lead->id] = true; }
                return $ok;
            }));
            $matchedOppIds = [];
            $opportunities = array_values(array_filter($opportunities, static function (SaleSailOpportunityDTO $opp) use ($teamFilter, &$matchedOppIds): bool {
                $ok = ($opp->ownerTeamId ?? '') === $teamFilter || ($teamFilter === 'unassigned' && ($opp->ownerTeamId ?? '') === '');
                if ($ok) { $matchedOppIds[$opp->id] = true; }
                return $ok;
            }));
            $activities = array_values(array_filter($activities, static function (SaleSailActivityDTO $activity) use ($matchedLeadIds, $matchedOppIds): bool {
                return ($activity->leadId !== null && isset($matchedLeadIds[$activity->leadId]))
                    || ($activity->opportunityId !== null && isset($matchedOppIds[$activity->opportunityId]));
            }));
        }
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
        $winReasons = [];
        $lossReasons = [];
        $defaultCurrency = $this->defaultCurrency();
        $forecastBuckets = [];
        foreach ($opportunities as $opportunity) {
            $currency = $opportunity->currency !== '' ? strtoupper($opportunity->currency) : $defaultCurrency;
            $pipeline[$opportunity->stage]['count']++;
            $pipeline[$opportunity->stage]['byCurrency'][$currency] ??= ['currency' => $currency, 'value' => 0.0, 'weighted' => 0.0];
            $pipeline[$opportunity->stage]['byCurrency'][$currency]['value'] += $opportunity->amount;
            if ($opportunity->stage === 'won') {
                $wonCount++;
                $reason = trim($opportunity->winReason);
                if ($reason !== '') {
                    $winReasons[$reason] = ($winReasons[$reason] ?? 0) + 1;
                }
            } elseif ($opportunity->stage === 'lost') {
                $lostCount++;
                $reason = trim($opportunity->lostReason);
                if ($reason !== '') {
                    $lossReasons[$reason] = ($lossReasons[$reason] ?? 0) + 1;
                }
            } else {
                $weighted = $opportunity->amount * $opportunity->probability / 100;
                $pipeline[$opportunity->stage]['byCurrency'][$currency]['weighted'] += $weighted;
                $month = $opportunity->expectedCloseDate !== null && preg_match('/^\d{4}-\d{2}/', $opportunity->expectedCloseDate) === 1
                    ? substr($opportunity->expectedCloseDate, 0, 7)
                    : 'unscheduled';
                $forecastBuckets[$month] ??= ['month' => $month, 'count' => 0, 'byCurrency' => []];
                $forecastBuckets[$month]['count']++;
                $forecastBuckets[$month]['byCurrency'][$currency] ??= ['currency' => $currency, 'value' => 0.0, 'weighted' => 0.0];
                $forecastBuckets[$month]['byCurrency'][$currency]['value'] += $opportunity->amount;
                $forecastBuckets[$month]['byCurrency'][$currency]['weighted'] += $weighted;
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
        uksort($forecastBuckets, static fn (string $a, string $b): int => ($a === 'unscheduled' ? 1 : ($b === 'unscheduled' ? -1 : strcmp($a, $b))));
        $forecast = [];
        foreach ($forecastBuckets as $month => $bucket) {
            ksort($bucket['byCurrency']);
            $bucket['byCurrency'] = array_values(array_map(
                static fn (array $row): array => [
                    'currency' => $row['currency'],
                    'value' => round($row['value'], 2),
                    'weighted' => round($row['weighted'], 2),
                ],
                $bucket['byCurrency']
            ));
            $forecast[] = $bucket;
        }

        $checklistDone = 0;
        $checklistTotal = 0;
        foreach ($leads as $lead) {
            $summary = $this->checklistProgress($lead->checklist, $template);
            $checklistDone += $summary['done'];
            $checklistTotal += $summary['total'];
        }
        $converted = count(array_filter($leads, static fn (SaleSailLeadDTO $lead): bool => $lead->status === 'converted'));

        // Per-owner performance and forecast breakdown (team view for managers).
        $ownerRows = [];
        $ensureOwner = function (?string $ownerId) use (&$ownerRows, $tenantId): string {
            $key = $ownerId ?? '__unassigned__';
            if (!isset($ownerRows[$key])) {
                $ownerRows[$key] = [
                    'ownerId' => $ownerId,
                    'ownerName' => $ownerId !== null ? ($this->ownerName($ownerId, $tenantId) ?: $ownerId) : 'Unassigned',
                    'leads' => ['total' => 0, 'converted' => 0, 'conversionRate' => 0],
                    'opportunities' => ['total' => 0, 'open' => 0, 'won' => 0, 'lost' => 0, 'winRate' => 0, 'byCurrency' => []],
                    'activities' => ['total' => 0, 'calls' => 0, 'emails' => 0, 'offers' => 0],
                ];
            }
            return $key;
        };
        foreach ($leads as $lead) {
            $key = $ensureOwner($lead->ownerId);
            $ownerRows[$key]['leads']['total']++;
            if ($lead->status === 'converted') {
                $ownerRows[$key]['leads']['converted']++;
            }
        }
        foreach ($opportunities as $opportunity) {
            $key = $ensureOwner($opportunity->ownerId);
            $ownerRows[$key]['opportunities']['total']++;
            $currency = $opportunity->currency !== '' ? strtoupper($opportunity->currency) : $defaultCurrency;
            $ownerRows[$key]['opportunities']['byCurrency'][$currency] ??= ['currency' => $currency, 'value' => 0.0, 'weighted' => 0.0];
            if ($opportunity->stage === 'won') {
                $ownerRows[$key]['opportunities']['won']++;
                $ownerRows[$key]['opportunities']['byCurrency'][$currency]['value'] += $opportunity->amount;
            } elseif ($opportunity->stage === 'lost') {
                $ownerRows[$key]['opportunities']['lost']++;
            } else {
                $ownerRows[$key]['opportunities']['open']++;
                $ownerRows[$key]['opportunities']['byCurrency'][$currency]['value'] += $opportunity->amount;
                $ownerRows[$key]['opportunities']['byCurrency'][$currency]['weighted'] += $opportunity->amount * $opportunity->probability / 100;
            }
        }
        foreach ($activities as $activity) {
            $key = $ensureOwner($activity->ownerId);
            $ownerRows[$key]['activities']['total']++;
            if ($activity->type === 'call') {
                $ownerRows[$key]['activities']['calls']++;
            } elseif (in_array($activity->type, ['email', 'info_email', 'info_package', 'recap'], true)) {
                $ownerRows[$key]['activities']['emails']++;
            } elseif ($activity->type === 'offering') {
                $ownerRows[$key]['activities']['offers']++;
            }
        }
        foreach ($ownerRows as &$ownerRow) {
            $lt = $ownerRow['leads']['total'];
            $ownerRow['leads']['conversionRate'] = $lt > 0 ? (int) round($ownerRow['leads']['converted'] * 100 / $lt) : 0;
            $closed = $ownerRow['opportunities']['won'] + $ownerRow['opportunities']['lost'];
            $ownerRow['opportunities']['winRate'] = $closed > 0 ? (int) round($ownerRow['opportunities']['won'] * 100 / $closed) : 0;
            ksort($ownerRow['opportunities']['byCurrency']);
            $ownerRow['opportunities']['byCurrency'] = array_values(array_map(
                static fn (array $row): array => ['currency' => $row['currency'], 'value' => round($row['value'], 2), 'weighted' => round($row['weighted'], 2)],
                $ownerRow['opportunities']['byCurrency']
            ));
        }
        unset($ownerRow);
        $byOwner = array_values($ownerRows);
        usort($byOwner, static fn (array $a, array $b): int => ($a['ownerId'] === null ? 1 : ($b['ownerId'] === null ? -1 : strnatcasecmp($a['ownerName'], $b['ownerName']))));

        $teamRows = [];
        foreach (array_merge($leads, $opportunities) as $row) {
            $ownerTeamId = $row->ownerTeamId ?? '';
            $teamRows[$ownerTeamId] ??= ['ownerTeamId' => $ownerTeamId !== '' ? $ownerTeamId : null, 'teamName' => $ownerTeamId !== '' ? $this->teamName($ownerTeamId, $tenantId) : 'Unassigned', 'leads' => 0, 'opportunities' => 0];
            if ($row instanceof SaleSailLeadDTO) {
                $teamRows[$ownerTeamId]['leads']++;
            } else {
                $teamRows[$ownerTeamId]['opportunities']++;
            }
        }
        return [
            'ownerFilter' => $ownerFilter,
            'teamFilter' => $teamFilter,
            'byTeam' => array_values($teamRows),
            'leads' => [
                'total' => count($leads),
                'converted' => $converted,
                'conversionRate' => count($leads) > 0 ? (int) round($converted * 100 / count($leads)) : 0,
                'bySource' => array_values($bySource),
            ],
            'pipeline' => array_values($pipeline),
            'forecast' => $forecast,
            'byOwner' => $byOwner,
            'opportunities' => [
                'total' => count($opportunities),
                'won' => $wonCount,
                'lost' => $lostCount,
                'winRate' => ($wonCount + $lostCount) > 0 ? (int) round($wonCount * 100 / ($wonCount + $lostCount)) : 0,
                'winReasons' => array_map(static fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count], array_keys($winReasons), array_values($winReasons)),
                'lossReasons' => array_map(static fn (string $reason, int $count): array => ['reason' => $reason, 'count' => $count], array_keys($lossReasons), array_values($lossReasons)),
            ],
            'checklist' => [
                'done' => $checklistDone,
                'total' => $checklistTotal,
                'percent' => $checklistTotal > 0 ? (int) round($checklistDone * 100 / $checklistTotal) : 0,
            ],
            'ownerFilter' => $ownerFilter,
            'generatedAt' => Dates::now(),
            'access' => $this->authAccessMap($ctx, 'sale_sail_report', SaleSailPolicies::reportObject($ctx->tenant->id), SaleSailPolicies::REPORT_OPERATIONS),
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
        if ($this->mail === null) {
            throw new HttpException(500, 'mail_unavailable', 'Sale Sail mail is not configured.');
        }
        $result = $this->mail->inbound($ctx, $input);
        if (($result['status'] ?? '') === 'accepted' && !empty($result['leadId'])) {
            $lead = $this->repo->findLead($ctx->tenant->id, (string) $result['leadId']);
            if ($lead !== null) {
                $result['lead'] = $this->leadView($lead);
            }
        }
        return $result;
    }

    /**
     * @param array<int, SaleSailActivityDTO> $activities
     * @return array<string, mixed>
     */
    private function coldCallingLeadView(
        SaleSailLeadDTO $lead,
        ?SaleSailCompanyDTO $company,
        ?SaleSailContactDTO $contact,
        array $activities
    ): array {
        $now = Dates::now();
        $row = $lead->toArray();
        $row['callbackDue'] = $lead->callbackAt !== null && Dates::diffMs($now, $lead->callbackAt) <= 0;
        $row += $this->leadUrgency($lead, $now);
        $row['ownerName'] = $this->ownerName($lead->ownerId, $lead->tenantId);
        $row['teamName'] = $this->teamName($lead->ownerTeamId, $lead->tenantId);
        $row['company'] = $company !== null ? [
            'id' => $company->id,
            'name' => $company->name,
            'website' => $company->website,
            'industry' => $company->industry,
            'phone' => $company->phone,
            'city' => $company->city,
            'country' => $company->country,
            'description' => $company->description,
        ] : null;
        $row['contact'] = $contact !== null ? [
            'id' => $contact->id,
            'name' => $contact->name,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'jobTitle' => $contact->jobTitle,
            'notes' => $contact->notes,
        ] : null;
        $row['companyWebsite'] = $company?->website ?? '';
        $row['companyIndustry'] = $company?->industry ?? '';
        $row['companyCity'] = $company?->city ?? '';
        $row['companyCountry'] = $company?->country ?? '';
        $row['companyDescription'] = $company?->description ?? '';
        $row['contactRecordNotes'] = $contact?->notes ?? '';
        $campaign = $lead->campaignId !== null ? $this->repo->findCampaign($lead->tenantId, $lead->campaignId) : null;
        $row['campaign'] = $campaign?->toArray();
        $row['callScript'] = $this->callScriptForLead($campaign, $lead, $company, $contact);
        $row['activities'] = array_map(
            fn (SaleSailActivityDTO $activity): array => $this->activityView($activity),
            $activities
        );
        return $row;
    }

    private function findOwnedLeadOrFail(AuthContextDTO $ctx, string $id): SaleSailLeadDTO
    {
        $lead = $this->repo->findLead($ctx->tenant->id, $id);
        if ($lead === null || $lead->ownerId !== $ctx->user->id) {
            throw HttpException::notFound('Lead not found in your call queue.', 'sale_sail_lead_not_found');
        }
        return $lead;
    }

    private function detectImportFormat(string $contents): ?string
    {
        $trimmed = ltrim($contents, "\xEF\xBB\xBF \t\r\n");
        if ($trimmed === '') {
            return null;
        }
        if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
            return 'json';
        }
        if (stripos($contents, 'BEGIN:VCARD') !== false) {
            return 'vcard';
        }
        $firstLine = '';
        foreach (preg_split('/\r\n|\n|\r/', substr($contents, 0, 2000)) ?: [] as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;
                break;
            }
        }
        if (str_contains($firstLine, ',') || str_contains($firstLine, ';') || str_contains($firstLine, "\t")) {
            return 'csv';
        }
        return null;
    }

    /** @return array<int, array<string, mixed>> */
    private function parseCsvContacts(string $contents): array
    {
        $contents = ltrim($contents, "\xEF\xBB\xBF");
        $firstLine = '';
        foreach (preg_split('/\r\n|\n|\r/', substr($contents, 0, 2000)) ?: [] as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;
                break;
            }
        }
        $delimiters = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($delimiters);
        $delimiter = (string) array_key_first($delimiters);
        if ($delimiter === '' || ($delimiters[$delimiter] ?? 0) === 0) {
            $delimiter = ',';
        }
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw HttpException::validation(['file' => 'The CSV file could not be parsed.']);
        }
        fwrite($stream, $contents);
        rewind($stream);
        $headers = fgetcsv($stream, 0, $delimiter, '"', '\\');
        if (!is_array($headers) || $headers === []) {
            fclose($stream);
            return [];
        }
        $normalizedHeaders = array_map(fn (mixed $header): string => $this->normaliseImportKey((string) $header), $headers);
        $records = [];
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '\\')) !== false) {
            if (!is_array($row) || $row === [null]) {
                continue;
            }
            $record = [];
            $nonEmpty = false;
            foreach ($normalizedHeaders as $index => $header) {
                if ($header === '') {
                    continue;
                }
                $value = isset($row[$index]) && is_scalar($row[$index]) ? trim((string) $row[$index]) : '';
                if ($value !== '') {
                    $nonEmpty = true;
                }
                if (!array_key_exists($header, $record)) {
                    $record[$header] = $value;
                }
            }
            if ($nonEmpty) {
                $records[] = $record;
            }
            if (count($records) > 5000) {
                break;
            }
        }
        fclose($stream);
        return $records;
    }

    /** @return array<int, mixed> */
    private function parseJsonContacts(string $contents): array
    {
        $contents = ltrim($contents, "\xEF\xBB\xBF");
        try {
            $decoded = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw HttpException::validation(['file' => 'The JSON file is not valid JSON.']);
        }
        if (!is_array($decoded)) {
            throw HttpException::validation(['file' => 'The JSON file must contain an object or an array of contacts.']);
        }
        if (array_is_list($decoded)) {
            return $decoded;
        }
        foreach (['leads', 'contacts', 'items', 'data'] as $key) {
            if (is_array($decoded[$key] ?? null) && array_is_list($decoded[$key])) {
                return $decoded[$key];
            }
        }
        return [$decoded];
    }

    /** @return array<int, array<string, mixed>> */
    private function parseVcardContacts(string $contents): array
    {
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);
        $contents = preg_replace("/\n[ \t]+/", '', $contents) ?? $contents;
        $lines = explode("\n", $contents);
        $records = [];
        $current = null;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $upper = strtoupper($line);
            if ($upper === 'BEGIN:VCARD') {
                $current = [
                    'contactName' => '', 'companyName' => '', 'email' => '', 'phone' => '',
                    'jobTitle' => '', 'website' => '', 'city' => '', 'country' => '',
                    'notes' => '', 'interest' => '',
                ];
                continue;
            }
            if ($upper === 'END:VCARD') {
                if (is_array($current)) {
                    $current = $this->finaliseVcardRecord($current);
                    if ($current !== null) {
                        $records[] = $current;
                    }
                }
                $current = null;
                continue;
            }
            if (!is_array($current)) {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $left = substr($line, 0, $colon);
            $value = substr($line, $colon + 1);
            $parts = explode(';', $left);
            $property = strtoupper((string) array_shift($parts));
            if (str_contains($property, '.')) {
                $property = substr($property, strrpos($property, '.') + 1);
            }
            $params = strtoupper(implode(';', $parts));
            if (str_contains($params, 'QUOTED-PRINTABLE')) {
                $value = quoted_printable_decode($value);
            }
            if (str_contains($params, 'BASE64')) {
                $decoded = base64_decode($value, true);
                if ($decoded !== false) {
                    $value = $decoded;
                }
            }
            if (in_array($property, ['N', 'ORG', 'ADR'], true)) {
                $structured = $this->splitVcardStructured($value);
                if ($property === 'N' && $current['contactName'] === '') {
                    $given = trim((string) ($structured[1] ?? ''));
                    $family = trim((string) ($structured[0] ?? ''));
                    $current['contactName'] = trim($given . ' ' . $family);
                } elseif ($property === 'ORG' && $current['companyName'] === '') {
                    $current['companyName'] = trim((string) ($structured[0] ?? ''));
                } elseif ($property === 'ADR') {
                    if ($current['city'] === '') {
                        $current['city'] = trim((string) ($structured[3] ?? ''));
                    }
                    if ($current['country'] === '') {
                        $current['country'] = trim((string) ($structured[6] ?? ''));
                    }
                }
                continue;
            }
            $text = $this->decodeVcardText($value);
            switch ($property) {
                case 'FN':
                    if ($current['contactName'] === '' && trim($text) !== '') {
                        $current['contactName'] = trim($text);
                    }
                    break;
                case 'TITLE':
                    if ($current['jobTitle'] === '') {
                        $current['jobTitle'] = trim($text);
                    }
                    break;
                case 'TEL':
                    if ($current['phone'] === '' && trim($text) !== '') {
                        $current['phone'] = trim((string) preg_replace('/^tel:/i', '', trim($text)));
                    }
                    break;
                case 'EMAIL':
                    if ($current['email'] === '' && trim($text) !== '') {
                        $current['email'] = strtolower(trim((string) preg_replace('/^mailto:/i', '', trim($text))));
                    }
                    break;
                case 'URL':
                    if ($current['website'] === '' && trim($text) !== '') {
                        $current['website'] = trim($text);
                    }
                    break;
                case 'NOTE':
                    $note = trim($text);
                    if ($note !== '') {
                        $current['notes'] = $current['notes'] === '' ? $note : $current['notes'] . "\n" . $note;
                    }
                    break;
                case 'CATEGORIES':
                case 'X-INTEREST':
                case 'INTEREST':
                    $interest = trim($text);
                    if ($interest !== '') {
                        $current['interest'] = $current['interest'] === '' ? $interest : $current['interest'] . ', ' . $interest;
                    }
                    break;
                case 'X-COMPANY':
                case 'ORG-NAME':
                    if ($current['companyName'] === '') {
                        $current['companyName'] = trim($text);
                    }
                    break;
            }
        }
        return $records;
    }

    /** @param array<string, string> $record @return array<string, mixed>|null */
    private function finaliseVcardRecord(array $record): ?array
    {
        foreach ($record as $key => $value) {
            $record[$key] = trim((string) $value);
        }
        if ($record['contactName'] === '' && $record['email'] !== '' && str_contains($record['email'], '@')) {
            $record['contactName'] = ucfirst((string) strstr($record['email'], '@', true));
        }
        if ($record['companyName'] === '' && $record['email'] !== '' && str_contains($record['email'], '@')) {
            $record['companyName'] = substr(strrchr($record['email'], '@'), 1) ?: '';
        }
        if ($record['companyName'] === '' && $record['contactName'] !== '') {
            $record['companyName'] = $record['contactName'];
        }
        if ($record['contactName'] === '' && $record['companyName'] === '' && $record['email'] === '' && $record['phone'] === '') {
            return null;
        }
        $record['notes'] = $record['notes'];
        $record['source'] = 'manual';
        return $record;
    }

    /** @return string[] */
    private function splitVcardStructured(string $value): array
    {
        $parts = [];
        $buffer = '';
        $escaped = false;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($escaped) {
                $buffer .= '\\' . $char;
                $escaped = false;
                continue;
            }
            if ($char === '\\') {
                $escaped = true;
                continue;
            }
            if ($char === ';') {
                $parts[] = $this->decodeVcardText($buffer);
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        if ($escaped) {
            $buffer .= '\\';
        }
        $parts[] = $this->decodeVcardText($buffer);
        return $parts;
    }

    private function decodeVcardText(string $value): string
    {
        return str_replace(['\\n', '\\N', '\\,', '\\;', '\\\\'], ["\n", "\n", ',', ';', '\\'], $value);
    }

    private function normaliseImportKey(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]+/i', '', $key));
    }

    /** @param array<string, mixed> $raw @return array<string, mixed> */
    private function normaliseImportRecord(array $raw): array
    {
        $flat = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && (is_scalar($value) || $value === null)) {
                $normalized = $this->normaliseImportKey($key);
                if ($normalized !== '' && !array_key_exists($normalized, $flat)) {
                    $flat[$normalized] = is_string($value) ? trim($value) : $value;
                }
            }
        }
        if (is_array($raw['lead'] ?? null)) {
            foreach ($raw['lead'] as $key => $value) {
                if (is_string($key) && (is_scalar($value) || $value === null)) {
                    $normalized = $this->normaliseImportKey($key);
                    if ($normalized !== '' && !array_key_exists($normalized, $flat)) {
                        $flat[$normalized] = is_string($value) ? trim($value) : $value;
                    }
                }
            }
        }
        $nested = ['company' => [], 'contact' => []];
        foreach (['company', 'contact'] as $section) {
            if (!is_array($raw[$section] ?? null)) {
                continue;
            }
            foreach ($raw[$section] as $key => $value) {
                if (is_string($key) && (is_scalar($value) || $value === null)) {
                    $normalized = $this->normaliseImportKey($key);
                    if ($normalized !== '' && !array_key_exists($normalized, $nested[$section])) {
                        $nested[$section][$normalized] = is_string($value) ? trim($value) : $value;
                    }
                }
            }
        }
        $pick = function (array $flatKeys, ?string $section = null, array $nestedKeys = []) use ($flat, $nested): array {
            foreach ($flatKeys as $key) {
                $normalized = $this->normaliseImportKey($key);
                if (array_key_exists($normalized, $flat)) {
                    return [trim((string) $flat[$normalized]), true];
                }
            }
            if ($section !== null) {
                foreach ($nestedKeys as $key) {
                    $normalized = $this->normaliseImportKey($key);
                    if (array_key_exists($normalized, $nested[$section] ?? [])) {
                        return [trim((string) $nested[$section][$normalized]), true];
                    }
                }
            }
            return ['', false];
        };

        [$companyName] = $pick(['companyName', 'company', 'organisation', 'organization', 'account', 'employer'], 'company', ['name', 'companyName']);
        [$contactName] = $pick(['contactName', 'contact', 'fullName', 'name', 'person'], 'contact', ['name', 'contactName', 'fullName']);
        if ($contactName === '') {
            [$firstName] = $pick(['firstName', 'givenName'], 'contact', ['firstName', 'givenName']);
            [$lastName] = $pick(['lastName', 'familyName', 'surname'], 'contact', ['lastName', 'familyName', 'surname']);
            $contactName = trim($firstName . ' ' . $lastName);
        }
        [$email] = $pick(['email', 'emailAddress', 'workEmail', 'primaryEmail', 'mail'], 'contact', ['email', 'emailAddress', 'workEmail']);
        [$phone] = $pick(['phone', 'phoneNumber', 'mobile', 'mobilePhone', 'workPhone', 'tel', 'telephone', 'cell'], 'contact', ['phone', 'phoneNumber', 'mobile', 'tel']);
        [$jobTitle] = $pick(['jobTitle', 'title', 'position', 'role', 'designation'], 'contact', ['jobTitle', 'title', 'position', 'role']);
        [$contactNotes] = $pick(['contactNotes', 'contactNote'], 'contact', ['notes', 'note', 'comments']);
        [$companyPhone] = $pick(['companyPhone', 'companyTelephone'], 'company', ['phone', 'telephone']);
        [$website] = $pick(['website', 'url', 'web', 'companyWebsite'], 'company', ['website', 'url', 'web']);
        [$industry] = $pick(['industry', 'sector'], 'company', ['industry', 'sector']);
        [$city] = $pick(['city', 'town', 'locality'], 'company', ['city', 'town']);
        [$country] = $pick(['country'], 'company', ['country']);
        [$description] = $pick(['description', 'companyDescription', 'about', 'companyAbout'], 'company', ['description', 'about', 'notes']);
        [$source, $hasSource] = $pick(['source', 'leadSource', 'origin', 'leadOrigin']);
        [$status, $hasStatus] = $pick(['status', 'leadStatus']);
        [$rating, $hasRating] = $pick(['rating', 'leadRating', 'temperature']);
        [$estimatedValue, $hasValue] = $pick(['estimatedValue', 'value', 'dealValue', 'potentialValue', 'amount']);
        [$currency, $hasCurrency] = $pick(['currency', 'currencyCode']);
        [$interest, $hasInterest] = $pick(['interest', 'interests', 'needs', 'interestNeeds', 'requirement', 'requirements', 'pain', 'painPoints']);
        [$notes, $hasNotes] = $pick(['notes', 'note', 'comments', 'remarks']);
        [$nextStep, $hasNextStep] = $pick(['nextStep', 'nextAction', 'followUp', 'followUpAction']);
        [$callbackAt, $hasCallback] = $pick(['callbackAt', 'callback', 'callbackTime', 'remindAt', 'reminderTime']);
        [$campaign, $hasCampaign] = $pick(['campaign', 'campaignName', 'campaignId']);
        [$ownerEmail, $hasOwner] = $pick(['ownerEmail', 'owner', 'ownerEmailAddress']);
        [$ownerId] = $pick(['ownerId']);

        $email = strtolower(trim($email));
        $companyName = trim($companyName);
        $contactName = trim($contactName);
        if ($companyName === '' && $email !== '' && str_contains($email, '@')) {
            $companyName = (string) (substr(strrchr($email, '@'), 1) ?: '');
        }
        if ($contactName === '' && $email !== '' && str_contains($email, '@')) {
            $contactName = ucfirst((string) strstr($email, '@', true));
        }
        if ($companyName === '' && $contactName !== '') {
            $companyName = $contactName;
        }
        $sourceRaw = strtolower(trim($source));
        $sourceKey = $this->normaliseImportKey($sourceRaw);
        $sourceMap = [
            'coldcall' => 'outbound_call', 'coldcalling' => 'outbound_call', 'outboundcall' => 'outbound_call',
            'outboundcoldcall' => 'outbound_call', 'outbound' => 'outbound_call', 'inbound' => 'inbound_email',
            'inboundemail' => 'inbound_email', 'website' => 'web', 'web' => 'web', 'companywebsite' => 'web',
            'companysite' => 'web', 'websiteinbound' => 'web', 'referral' => 'referral',
            'event' => 'event', 'tradeshow' => 'event', 'other' => 'manual', 'othermanual' => 'manual',
            'manual' => 'manual', 'existingcustomer' => 'existing_customer', 'existingttcustomer' => 'existing_customer',
        ];
        $source = $sourceRaw === '' ? 'manual' : ($sourceMap[$sourceKey] ?? $sourceRaw);
        $statusRaw = strtolower(trim($status));
        $status = match ($statusRaw) {
            '', 'new' => 'new',
            'contacted', 'working', 'inprogress', 'in progress', 'open', 'active' => 'working',
            'qualified', 'qualification' => 'qualified',
            'disqualified', 'notinterested', 'not interested', 'lost' => 'disqualified',
            default => $statusRaw,
        };
        $ratingRaw = strtolower(trim($rating));
        if ($ratingRaw === '') {
            $rating = 'warm';
        } elseif (is_numeric($ratingRaw)) {
            $score = (int) round((float) $ratingRaw);
            $rating = $score >= 4 ? 'hot' : ($score >= 3 ? 'warm' : 'cold');
        } else {
            $rating = match ($ratingRaw) {
                'hot', 'high', 'a' => 'hot',
                'cold', 'low', 'c' => 'cold',
                default => 'warm',
            };
        }
        $currency = strtoupper(trim($currency));
        if (is_string($estimatedValue)) {
            $estimatedValue = str_replace([',', ' '], '', trim($estimatedValue));
        }
        $provided = [];
        if ($hasSource) { $provided[] = 'source'; }
        if ($hasStatus) { $provided[] = 'status'; }
        if ($hasRating) { $provided[] = 'rating'; }
        if ($hasValue) { $provided[] = 'estimatedValue'; }
        if ($hasCurrency) { $provided[] = 'currency'; }
        if ($hasInterest) { $provided[] = 'interest'; }
        if ($hasNotes) { $provided[] = 'notes'; }
        if ($hasNextStep) { $provided[] = 'nextStep'; }
        if ($hasCallback) { $provided[] = 'callbackAt'; }
        if ($hasOwner || $ownerId !== '') { $provided[] = 'owner'; }
        if ($hasCampaign) { $provided[] = 'campaign'; }
        if ($phone !== '') { $provided[] = 'phone'; }
        if ($jobTitle !== '') { $provided[] = 'jobTitle'; }
        if ($contactNotes !== '') { $provided[] = 'contactNotes'; }
        return [
            'companyName' => $companyName,
            'contactName' => $contactName,
            'email' => $email,
            'phone' => $phone,
            'companyPhone' => $companyPhone,
            'jobTitle' => $jobTitle,
            'contactNotes' => $contactNotes,
            'website' => $website,
            'industry' => $industry,
            'city' => $city,
            'country' => $country,
            'description' => $description,
            'source' => $source,
            'status' => $status,
            'rating' => $rating,
            'estimatedValue' => $estimatedValue,
            'currency' => $currency,
            'interest' => $interest,
            'notes' => $notes,
            'nextStep' => $nextStep,
            'callbackAt' => $callbackAt,
            'campaign' => $campaign,
            'ownerEmail' => $ownerEmail,
            'ownerId' => $ownerId,
            '_provided' => $provided,
        ];
    }

    /** @param array<string, mixed> $record @param array<string, string> $errors */
    private function resolveImportOwner(AuthContextDTO $ctx, array $record, array &$errors): string
    {
        $ownerEmail = strtolower(trim((string) ($record['ownerEmail'] ?? '')));
        $ownerId = trim((string) ($record['ownerId'] ?? ''));
        if ($this->users === null) {
            return $ctx->user->id;
        }
        if ($ownerEmail !== '') {
            $user = $this->users->findByTenantEmail($ctx->tenant->id, $ownerEmail);
            if ($user !== null && $user->tenantId === $ctx->tenant->id && $user->active && $this->isSalesUser($user)) {
                return $user->id;
            }
            // Unknown/unavailable sales owner on import falls back to the importing rep.
            return $ctx->user->id;
        }
        if ($ownerId !== '') {
            $user = $this->users->findById($ownerId);
            if ($user !== null && $user->tenantId === $ctx->tenant->id && $user->active && $this->isSalesUser($user)) {
                return $user->id;
            }
            return $ctx->user->id;
        }
        return $ctx->user->id;
    }

    /** @param array<string, mixed> $companyClean @param array<string, mixed> $record @return array{0:SaleSailCompanyDTO,1:bool} */
    private function upsertImportedCompany(string $tenantId, array $companyClean, array $record, string $source, string $now): array
    {
        $normalised = mb_strtolower(trim((string) $companyClean['name']));
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            if (mb_strtolower(trim($company->name)) !== $normalised) {
                continue;
            }
            $updated = new SaleSailCompanyDTO(
                $company->id,
                $company->tenantId,
                $company->name,
                $record['website'] !== '' ? $record['website'] : $company->website,
                $record['industry'] !== '' ? $record['industry'] : $company->industry,
                $record['companyPhone'] !== '' ? $record['companyPhone'] : $company->phone,
                $record['city'] !== '' ? $record['city'] : $company->city,
                $record['country'] !== '' ? $record['country'] : $company->country,
                $company->status,
                $company->source,
                $record['description'] !== '' ? $record['description'] : $company->description,
                $company->convertedOrganisationId,
                $company->convertedAt,
                $company->createdAt,
                $now
            );
            if ($updated->toArray() !== $company->toArray()) {
                $this->repo->saveCompany($updated);
            }
            return [$updated, false];
        }
        $company = new SaleSailCompanyDTO(
            Ids::new('ssc'),
            $tenantId,
            (string) $companyClean['name'],
            $record['website'],
            $record['industry'],
            $record['companyPhone'],
            $record['city'],
            $record['country'],
            'prospect',
            $source,
            $record['description'],
            null,
            null,
            $now,
            $now,
            $companyClean['ownerTeamId'] ?? null
        );
        $this->repo->saveCompany($company);
        return [$company, true];
    }

    /** @param array<string, mixed> $clean @param array<string, mixed> $record @return array{0:SaleSailContactDTO,1:bool} */
    private function upsertImportedContact(string $tenantId, string $companyId, array $clean, array $record, string $now): array
    {
        $email = (string) $clean['email'];
        $contactNotes = trim((string) ($record['contactNotes'] ?? ''));
        if ($contactNotes === '') {
            $contactNotes = mb_substr(trim((string) $clean['notes']), 0, 2000);
        }
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            if ($contact->email !== $email) {
                continue;
            }
            $updated = new SaleSailContactDTO(
                $contact->id,
                $contact->tenantId,
                $contact->companyId ?? $companyId,
                $contact->name !== '' ? $contact->name : (string) $clean['contactName'],
                $contact->email,
                $contact->phone !== '' ? $contact->phone : (string) $clean['phone'],
                $contact->jobTitle !== '' ? $contact->jobTitle : (string) $clean['jobTitle'],
                $contact->notes !== '' ? $contact->notes : $contactNotes,
                $contact->source,
                $contact->convertedContactId,
                $contact->convertedAt,
                $contact->createdAt,
                $now
            );
            if ($updated->toArray() !== $contact->toArray()) {
                $this->repo->saveContact($updated);
            }
            return [$updated, false];
        }
        $contact = new SaleSailContactDTO(
            Ids::new('ssp'),
            $tenantId,
            $companyId,
            (string) $clean['contactName'],
            $email,
            (string) $clean['phone'],
            (string) $clean['jobTitle'],
            $contactNotes,
            $record['source'] ?? 'manual',
            null,
            null,
            $now,
            $now,
            $clean['ownerTeamId'] ?? null
        );
        $this->repo->saveContact($contact);
        return [$contact, true];
    }

    /** @param array<string, mixed> $input */
    private function validateLead(AuthContextDTO $ctx, array $input, ?SaleSailLeadDTO $existing, array &$errors): array
    {
        $companyName = trim((string) ($input['companyName'] ?? ''));
        if (mb_strlen($companyName) < 2 || mb_strlen($companyName) > 160) {
            $errors['companyName'] = 'Company name must be between 2 and 160 characters.';
        }
        $companyIndustry = trim((string) ($input['industry'] ?? ''));
        if (mb_strlen($companyIndustry) > 80) { $errors['industry'] = 'Industry must be 80 characters or fewer.'; }
        $companyWebsite = trim((string) ($input['website'] ?? ''));
        if ($companyWebsite !== '') {
            $scheme = strtolower((string) (parse_url($companyWebsite, PHP_URL_SCHEME) ?? ''));
            if (filter_var($companyWebsite, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                $errors['website'] = 'Enter a valid http(s) website URL.';
            }
            if (mb_strlen($companyWebsite) > 200) { $errors['website'] = 'Website must be 200 characters or fewer.'; }
        }
        $companyCity = trim((string) ($input['city'] ?? ''));
        if (mb_strlen($companyCity) > 80) { $errors['city'] = 'City must be 80 characters or fewer.'; }
        $companyCountry = trim((string) ($input['country'] ?? ''));
        if (mb_strlen($companyCountry) > 80) { $errors['country'] = 'Country must be 80 characters or fewer.'; }
        $companyDescription = trim((string) ($input['companyDescription'] ?? ''));
        if (mb_strlen($companyDescription) > 2000) { $errors['companyDescription'] = 'Company description must be 2000 characters or fewer.'; }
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
        $ownerId = $this->validateOwner($ctx, $rawOwnerId, $errors, $existing?->ownerId === $rawOwnerId && $existing?->ownerId !== null, $existing?->ownerId);
        $ownerTeamId = $this->ownerTeamIdFromInput($ctx, $input, $existing?->ownerTeamId, $errors, $ownerId);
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
        $interest = trim((string) ($input['interest'] ?? ''));
        if (mb_strlen($interest) > 1000) {
            $errors['interest'] = 'Interest / needs must be 1000 characters or fewer.';
        }
        $callbackAt = null;
        $rawCallback = $input['callbackAt'] ?? ($existing?->callbackAt ?? null);
        if (is_string($rawCallback) && trim($rawCallback) !== '') {
            $callbackAt = $this->normaliseDateTime($rawCallback);
            if ($callbackAt === null) {
                $errors['callbackAt'] = 'Enter a valid callback date and time.';
            }
        } elseif ($rawCallback !== null && !is_string($rawCallback)) {
            $errors['callbackAt'] = 'Enter a valid callback date and time.';
        }
        $callReason = trim((string) ($input['callReason'] ?? ''));
        if (mb_strlen($callReason) > 500) {
            $errors['callReason'] = 'Call reason must be 500 characters or fewer.';
        }
        $timeline = trim((string) ($input['timeline'] ?? ''));
        if (mb_strlen($timeline) > 200) {
            $errors['timeline'] = 'Timeline must be 200 characters or fewer.';
        }
        $budget = trim((string) ($input['budget'] ?? ''));
        if (mb_strlen($budget) > 200) {
            $errors['budget'] = 'Budget must be 200 characters or fewer.';
        }
        $nextActionAt = $existing?->nextActionAt;
        if (array_key_exists('nextActionAt', $input)) {
            $rawNextAction = $input['nextActionAt'];
            if ($rawNextAction === null || (is_string($rawNextAction) && trim($rawNextAction) === '')) {
                $nextActionAt = null;
            } elseif (is_string($rawNextAction)) {
                $nextActionAt = $this->normaliseDateTime($rawNextAction);
                if ($nextActionAt === null) {
                    $errors['nextActionAt'] = 'Enter a valid next action date and time.';
                }
            } else {
                $errors['nextActionAt'] = 'Enter a valid next action date and time.';
            }
        }
        $nextActionType = strtolower(trim((string) ($input['nextActionType'] ?? $existing?->nextActionType ?? '')));
        if ($nextActionType !== '' && !in_array($nextActionType, $this->actionTypeOptions(), true)) {
            $errors['nextActionType'] = 'Select a valid next action type.';
        }
        $callAttempts = array_key_exists('callAttempts', $input) ? Input::int($input['callAttempts'], $existing?->callAttempts ?? 0) : ($existing?->callAttempts ?? 0);
        if ($callAttempts === null || $callAttempts < 0 || $callAttempts > 100000) {
            $errors['callAttempts'] = 'Call attempts must be a non-negative whole number.';
            $callAttempts = $existing?->callAttempts ?? 0;
        }
        $bestCallTime = trim((string) ($input['bestCallTime'] ?? $existing?->bestCallTime ?? ''));
        if (mb_strlen($bestCallTime) > 120) {
            $errors['bestCallTime'] = 'Best time to call must be 120 characters or fewer.';
        }
        $doNotCall = array_key_exists('doNotCall', $input)
            ? Input::bool($input['doNotCall'], false)
            : ($existing?->doNotCall ?? false);
        $currentSolution = trim((string) ($input['currentSolution'] ?? $existing?->currentSolution ?? ''));
        if (mb_strlen($currentSolution) > 1000) {
            $errors['currentSolution'] = 'Current solution must be 1000 characters or fewer.';
        }
        $stakeholders = trim((string) ($input['stakeholders'] ?? $existing?->stakeholders ?? ''));
        if (mb_strlen($stakeholders) > 1000) {
            $errors['stakeholders'] = 'Stakeholders must be 1000 characters or fewer.';
        }
        $campaignId = array_key_exists('campaignId', $input)
            ? trim((string) ($input['campaignId'] ?? ''))
            : ($existing?->campaignId ?? '');
        if ($campaignId !== '' && $this->repo->findCampaign($ctx->tenant->id, $campaignId) === null) {
            $errors['campaignId'] = 'Select an existing campaign.';
            $campaignId = $existing?->campaignId ?? '';
        }
        $companyNotes = trim((string) ($input['companyNotes'] ?? $existing?->companyNotes ?? ''));
        if (mb_strlen($companyNotes) > 5000) {
            $errors['companyNotes'] = 'Company notes must be 5000 characters or fewer.';
        }
        $contactNotes = trim((string) ($input['contactNotes'] ?? $existing?->contactNotes ?? ''));
        if (mb_strlen($contactNotes) > 5000) {
            $errors['contactNotes'] = 'Contact notes must be 5000 characters or fewer.';
        }
        $callScriptOverride = trim((string) ($input['callScriptOverride'] ?? $existing?->callScriptOverride ?? ''));
        if (mb_strlen($callScriptOverride) > 5000) {
            $errors['callScriptOverride'] = 'Call script override must be 5000 characters or fewer.';
        }
        $employees = trim((string) ($input['employees'] ?? $existing?->employees ?? ''));
        if (mb_strlen($employees) > 120) { $errors['employees'] = 'Employees must be 120 characters or fewer.'; }
        $annualTurnover = trim((string) ($input['annualTurnover'] ?? $existing?->annualTurnover ?? ''));
        if (mb_strlen($annualTurnover) > 120) { $errors['annualTurnover'] = 'Annual turnover must be 120 characters or fewer.'; }
        $profitTrend = trim((string) ($input['profitTrend'] ?? $existing?->profitTrend ?? ''));
        if (mb_strlen($profitTrend) > 200) { $errors['profitTrend'] = 'Profit trend must be 200 characters or fewer.'; }
        $keyPeople = trim((string) ($input['keyPeople'] ?? $existing?->keyPeople ?? ''));
        if (mb_strlen($keyPeople) > 1000) { $errors['keyPeople'] = 'Key people must be 1000 characters or fewer.'; }
        $referrerName = trim((string) ($input['referrerName'] ?? $existing?->referrerName ?? ''));
        if (mb_strlen($referrerName) > 160) { $errors['referrerName'] = 'Referrer name must be 160 characters or fewer.'; }
        $referrerEmail = strtolower(trim((string) ($input['referrerEmail'] ?? $existing?->referrerEmail ?? '')));
        if ($referrerEmail !== '' && !Input::isEmail($referrerEmail)) { $errors['referrerEmail'] = 'Enter a valid referrer email address.'; }
        $referrerPhone = trim((string) ($input['referrerPhone'] ?? $existing?->referrerPhone ?? ''));
        if (mb_strlen($referrerPhone) > 60) { $errors['referrerPhone'] = 'Referrer phone must be 60 characters or fewer.'; }
        $referredFromLeadId = array_key_exists('referredFromLeadId', $input)
            ? trim((string) ($input['referredFromLeadId'] ?? ''))
            : ($existing?->referredFromLeadId ?? '');
        $referredFromLeadId = $referredFromLeadId !== '' ? $referredFromLeadId : null;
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
            'ownerTeamId' => $ownerTeamId,
            'estimatedValue' => $estimatedValue,
            'currency' => $currency,
            'notes' => $notes,
            'nextStep' => $nextStep,
            'interest' => $interest,
            'callbackAt' => $callbackAt,
            'callReason' => $callReason,
            'timeline' => $timeline,
            'budget' => $budget,
            'nextActionAt' => $nextActionAt,
            'nextActionType' => $nextActionType,
            'callAttempts' => $callAttempts,
            'bestCallTime' => $bestCallTime,
            'doNotCall' => $doNotCall,
            'currentSolution' => $currentSolution,
            'stakeholders' => $stakeholders,
            'companyIndustry' => $companyIndustry,
            'companyWebsite' => $companyWebsite,
            'companyCity' => $companyCity,
            'companyCountry' => $companyCountry,
            'companyDescription' => $companyDescription,
            'campaignId' => $campaignId !== '' ? $campaignId : null,
            'companyNotes' => $companyNotes,
            'contactNotes' => $contactNotes,
            'callScriptOverride' => $callScriptOverride,
            'employees' => $employees,
            'annualTurnover' => $annualTurnover,
            'profitTrend' => $profitTrend,
            'keyPeople' => $keyPeople,
            'referrerName' => $referrerName,
            'referrerEmail' => $referrerEmail,
            'referrerPhone' => $referrerPhone,
            'referredFromLeadId' => $referredFromLeadId,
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
                $errors['amount'] = 'Amount must be zero or a positive number.';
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
        $ownerId = $this->validateOwner($ctx, $rawOwnerId, $errors, $existing?->ownerId === $rawOwnerId && $existing?->ownerId !== null, $existing?->ownerId);
        $ownerTeamId = $this->ownerTeamIdFromInput($ctx, $input, $existing?->ownerTeamId, $errors, $ownerId);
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
        $winReason = trim((string) ($input['winReason'] ?? ''));
        if (mb_strlen($winReason) > 500) {
            $errors['winReason'] = 'Win reason must be 500 characters or fewer.';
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
            'ownerTeamId' => $ownerTeamId,
            'nextStep' => $nextStep,
            'notes' => $notes,
            'lostReason' => $lostReason,
            'winReason' => $winReason,
        ];
    }

    /** @param array<string, mixed> $input */
    private function validateCompany(AuthContextDTO $ctx, array $input, ?SaleSailCompanyDTO $existing, array &$errors): array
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
        $ownerTeamId = $this->ownerTeamIdFromInput($ctx, $input, $existing?->ownerTeamId, $errors);
        return [
            'name' => $name,
            'ownerTeamId' => $ownerTeamId,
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
        $ownerTeamId = $this->ownerTeamIdFromInput($ctx, $input, $existing?->ownerTeamId, $errors);
        return [
            'companyId' => $companyId !== '' ? $companyId : null,
            'ownerTeamId' => $ownerTeamId,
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
            $errors['type'] = 'Select call, email, info email, offering, follow-up, meeting, note or task.';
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
    private function leadDetail(SaleSailLeadDTO $lead, ?AuthContextDTO $ctx = null): array
    {
        $tenantId = $lead->tenantId;
        $template = $this->checklistTemplate();
        $company = $lead->companyId !== null ? $this->repo->findCompany($tenantId, $lead->companyId) : null;
        $contact = $lead->contactId !== null ? $this->repo->findContact($tenantId, $lead->contactId) : null;
        $activities = array_values(array_filter(
            $this->repo->activitiesForTenant($tenantId),
            static fn (SaleSailActivityDTO $activity): bool => $activity->leadId === $lead->id
        ));
        usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        $opportunities = array_values(array_filter(
            $this->repo->opportunitiesForTenant($tenantId),
            static fn (SaleSailOpportunityDTO $o): bool => $o->leadId === $lead->id
        ));
        $state = $this->leadChecklistState($lead, $company, $contact, $template);
        $progress = $state['progress'];
        $onboardingActivities = array_values(array_filter(
            $activities,
            static fn (SaleSailActivityDTO $activity): bool => $activity->source === 'onboarding'
        ));
        $onboardingItems = array_map(
            fn (SaleSailActivityDTO $a): array => $this->activityView($a, $ctx),
            array_reverse($onboardingActivities)
        );
        $onboardingDone = count(array_filter($onboardingItems, static fn (array $a): bool => (bool) ($a['done'] ?? false)));
        $campaign = $lead->campaignId !== null ? $this->repo->findCampaign($tenantId, $lead->campaignId) : null;
        $detail = $this->leadView($lead, $ctx) + [
            'company' => $company?->toArray(),
            'contact' => $contact?->toArray(),
            'campaign' => $campaign?->toArray(),
            'callScript' => $this->callScriptForLead($campaign, $lead, $company, $contact),
            'checklistState' => ['items' => $state['items']] + [
                'complete' => $progress['complete'],
                'done' => $progress['done'],
                'total' => $progress['total'],
                'percent' => $progress['percent'],
                'missing' => $progress['missing'],
                'next' => $progress['next'],
                'missingFields' => $state['missingFields'],
                'fieldsComplete' => $state['missingFields'] === [],
            ],
            'activities' => array_map(fn (SaleSailActivityDTO $a): array => $this->activityView($a, $ctx), $activities),
            'offers' => array_map(fn (SaleSailOfferDTO $o): array => $this->offerView($o, $ctx), $this->offersForLead($tenantId, $lead->id)),
            'opportunities' => array_map(fn (SaleSailOpportunityDTO $o): array => $this->opportunityView($o, $ctx), $opportunities),
            'onboarding' => [
                'items' => $onboardingItems,
                'done' => $onboardingDone,
                'total' => count($onboardingItems),
                'percent' => count($onboardingItems) > 0 ? (int) round($onboardingDone * 100 / count($onboardingItems)) : 0,
            ],
            'transferReady' => $progress['complete'] && $lead->status !== 'converted' && $lead->status !== 'disqualified',
            'assistantPrompt' => $this->assistantPrompt($lead->status, $progress),
            'assistantPromptState' => $this->assistantPromptState($lead->status, $progress),
        ];
        if ($ctx !== null) {
            $detail['permissions'] = [
                'canManage' => $this->canManageRecord($ctx, $lead->ownerId, $lead->ownerTeamId),
                'canAssign' => $this->canManageRecord($ctx, $lead->ownerId, $lead->ownerTeamId),
                'canClaim' => $this->allows($ctx, 'app:sale_sail:manage') && $lead->ownerId === null,
                'canApproveOffers' => $this->canApproveOffers($ctx),
                'canTransfer' => $this->allows($ctx, 'app:sale_sail:transfer') && $this->canManageRecord($ctx, $lead->ownerId, $lead->ownerTeamId),
            ];
            $detail['access'] = $this->leadAccessMap($ctx, $lead);
        }
        return $detail;
    }

    /** @return array<string, mixed> */
    private function leadView(SaleSailLeadDTO $lead, ?AuthContextDTO $ctx = null): array
    {
        $template = $this->checklistTemplate();
        $progress = $this->checklistProgress($lead->checklist, $template);
        $row = $lead->toArray();
        $row['checklistDone'] = $progress['done'];
        $row['checklistTotal'] = $progress['total'];
        $row['checklistPercent'] = $progress['percent'];
        $row['checklistComplete'] = $progress['complete'];
        $row['checklistNext'] = $progress['next'];
        $row += $this->leadUrgency($lead, Dates::now());
        $campaign = $lead->campaignId !== null ? $this->repo->findCampaign($lead->tenantId, $lead->campaignId) : null;
        $row['campaignName'] = $campaign?->name ?? '';
        $row['ownerName'] = $this->ownerName($lead->ownerId, $lead->tenantId);
        $row['teamName'] = $this->teamName($lead->ownerTeamId, $lead->tenantId);
        if ($ctx !== null) {
            $row['ownership'] = $this->ownershipState($ctx, $lead->ownerId, $lead->ownerTeamId);
            $row['permissions'] = [
                'canManage' => $this->canManageRecord($ctx, $lead->ownerId, $lead->ownerTeamId),
                'canClaim' => $this->allows($ctx, 'app:sale_sail:manage') && $lead->ownerId === null,
                'canAssign' => $this->canAssignRecords($ctx) || ($lead->ownerId === $ctx->user?->id),
            ];
            $row['access'] = $this->leadAccessMap($ctx, $lead);
        }
        return $row;
    }

    /** @return array{nextActionOverdue:bool,stale:bool,staleDays:int,staleAfterDays:int} */
    private function leadUrgency(SaleSailLeadDTO $lead, string $now): array
    {
        $nextActionOverdue = $lead->nextActionAt !== null && Dates::diffMs($now, $lead->nextActionAt) < 0;
        $threshold = $this->staleAfterDays();
        $lastTouch = $lead->lastContactAt ?? $lead->createdAt;
        $staleDays = 0;
        if ($lastTouch !== '') {
            $staleDays = max(0, (int) floor(Dates::diffMs($lastTouch, $now) / 86_400_000));
        }
        $open = !in_array($lead->status, ['converted', 'disqualified'], true);
        return [
            'nextActionOverdue' => $nextActionOverdue,
            'stale' => $open && $staleDays >= $threshold,
            'staleDays' => $staleDays,
            'staleAfterDays' => $threshold,
        ];
    }

    private function staleAfterDays(): int
    {
        $raw = $this->config->get('saleSail', []);
        $value = is_array($raw) && is_array($raw['reminders'] ?? null) ? ($raw['reminders']['staleAfterDays'] ?? 14) : 14;
        return max(1, min(365, (int) $value));
    }

    /** @return array<string, mixed> */
    private function opportunityDetail(SaleSailOpportunityDTO $opportunity, ?AuthContextDTO $ctx = null): array
    {
        $template = $this->checklistTemplate();
        $activities = array_values(array_filter(
            $this->repo->activitiesForTenant($opportunity->tenantId),
            static fn (SaleSailActivityDTO $activity): bool => $activity->opportunityId === $opportunity->id
        ));
        usort($activities, static fn (SaleSailActivityDTO $a, SaleSailActivityDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        $progress = $this->checklistProgress($opportunity->checklist, $template);
        $onboardingActivities = array_values(array_filter(
            $activities,
            static fn (SaleSailActivityDTO $activity): bool => $activity->source === 'onboarding'
        ));
        $onboardingItems = array_map(
            fn (SaleSailActivityDTO $a): array => $this->activityView($a, $ctx),
            array_reverse($onboardingActivities)
        );
        $onboardingDone = count(array_filter($onboardingItems, static fn (array $a): bool => (bool) ($a['done'] ?? false)));
        $items = $this->checklistItems($opportunity->checklist, $template);
        if ($opportunity->leadId !== null) {
            $linkedLead = $this->repo->findLead($opportunity->tenantId, $opportunity->leadId);
            if ($linkedLead !== null) {
                $company = $linkedLead->companyId !== null ? $this->repo->findCompany($opportunity->tenantId, $linkedLead->companyId) : null;
                $contact = $linkedLead->contactId !== null ? $this->repo->findContact($opportunity->tenantId, $linkedLead->contactId) : null;
                $leadItems = $this->leadChecklistState($linkedLead, $company, $contact, $template)['items'];
                $byId = [];
                foreach ($leadItems as $leadItem) {
                    $byId[$leadItem['id']] = $leadItem;
                }
                foreach ($items['items'] as &$oppItem) {
                    if (isset($byId[$oppItem['id']])) {
                        $oppItem['fields'] = $byId[$oppItem['id']]['fields'];
                    }
                }
                unset($oppItem);
            }
        }
        $detail = $this->opportunityView($opportunity, $ctx) + [
            'checklistState' => $items + [
                'complete' => $progress['complete'],
                'done' => $progress['done'],
                'total' => $progress['total'],
                'percent' => $progress['percent'],
                'missing' => $progress['missing'],
                'next' => $progress['next'],
            ],
            'activities' => array_map(fn (SaleSailActivityDTO $a): array => $this->activityView($a, $ctx), $activities),
            'offers' => array_map(fn (SaleSailOfferDTO $o): array => $this->offerView($o, $ctx), $this->offersForOpportunity($opportunity)),
            'onboarding' => [
                'items' => $onboardingItems,
                'done' => $onboardingDone,
                'total' => count($onboardingItems),
                'percent' => count($onboardingItems) > 0 ? (int) round($onboardingDone * 100 / count($onboardingItems)) : 0,
            ],
            'weightedAmount' => round($opportunity->amount * $opportunity->probability / 100, 2),
        ];
        if ($ctx !== null) {
            $detail['permissions'] = [
                'canManage' => $this->canManageRecord($ctx, $opportunity->ownerId, $opportunity->ownerTeamId),
                'canAssign' => $this->canManageRecord($ctx, $opportunity->ownerId, $opportunity->ownerTeamId),
                'canClaim' => $this->allows($ctx, 'app:sale_sail:manage') && $opportunity->ownerId === null,
                'canApproveOffers' => $this->canApproveOffers($ctx),
                'canTransfer' => $this->allows($ctx, 'app:sale_sail:transfer') && $this->canManageRecord($ctx, $opportunity->ownerId, $opportunity->ownerTeamId),
            ];
            $detail['access'] = $this->opportunityAccessMap($ctx, $opportunity);
        }
        return $detail;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     * @return array{title:string,amount:float,currency:string,status:string,notes:string,bodyText:string,offerType:string,leadId:?string,opportunityId:?string}
     */
    private function validateOffer(AuthContextDTO $ctx, array $input, ?SaleSailOfferDTO $existing, array &$errors): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if (mb_strlen($title) < 2 || mb_strlen($title) > 160) {
            $errors['title'] = 'Offer title must be between 2 and 160 characters.';
        }
        $rawAmount = $input['amount'] ?? null;
        if ($rawAmount === null || $rawAmount === '' || !is_numeric($rawAmount)) {
            $errors['amount'] = 'Enter a valid offer amount.';
            $amount = 0.0;
        } elseif ((float) $rawAmount < 0 || (float) $rawAmount > 1_000_000_000_000) {
            $errors['amount'] = 'Amount must be a positive number.';
            $amount = 0.0;
        } else {
            $amount = round((float) $rawAmount, 2);
        }
        $currency = $this->validateCurrency($input['currency'] ?? ($existing?->currency ?? ''), $errors);
        $statuses = $this->offerStatusOptions();
        $status = strtolower(trim((string) ($input['status'] ?? ($existing?->status ?? 'draft'))));
        if ($status === '') {
            $status = 'draft';
        }
        if (!in_array($status, $statuses, true)) {
            $errors['status'] = 'Select a valid offer status.';
        }
        $notes = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 5000) {
            $errors['notes'] = 'Offer notes must be 5000 characters or fewer.';
        }
        $bodyText = trim((string) ($input['bodyText'] ?? ''));
        if (mb_strlen($bodyText) < 2 || mb_strlen($bodyText) > 10000) {
            $errors['bodyText'] = 'Offer wording must be between 2 and 10000 characters.';
        }
        $offerTypeDefinitions = $this->offerTypeDefinitions();
        $offerType = strtolower(trim((string) ($input['offerType'] ?? ($existing?->offerType ?? $this->defaultOfferType()))));
        if ($offerType === '') {
            $offerType = $this->defaultOfferType();
        }
        if (!isset($offerTypeDefinitions[$offerType])) {
            $errors['offerType'] = 'Select a valid offer type.';
        }
        $opportunityId = trim((string) ($input['opportunityId'] ?? ''));
        $leadId = null;
        if ($opportunityId === '') {
            $errors['opportunityId'] = 'Select the opportunity this offer belongs to.';
        } else {
            $opportunity = $this->repo->findOpportunity($ctx->tenant->id, $opportunityId);
            if ($opportunity === null) {
                $errors['opportunityId'] = 'Select a valid opportunity.';
            } else {
                $leadId = $opportunity->leadId;
            }
        }
        return [
            'title' => $title,
            'amount' => $amount,
            'currency' => $currency,
            'status' => $status,
            'notes' => $notes,
            'bodyText' => $bodyText,
            'offerType' => $offerType,
            'leadId' => $leadId,
            'opportunityId' => $opportunityId !== '' ? $opportunityId : null,
        ];
    }

    /** @return string[] */
    private function offerStatusOptions(): array
    {
        $raw = $this->config->get('saleSail', []);
        $statuses = is_array($raw) && is_array($raw['offerStatuses'] ?? null) ? $raw['offerStatuses'] : [];
        $out = [];
        foreach ($statuses as $status) {
            if (is_string($status) && trim($status) !== '') {
                $out[] = strtolower(trim($status));
            }
        }
        return array_values(array_unique($out !== [] ? $out : SaleSailOfferDTO::STATUSES));
    }

    /** @return array<string, mixed> */
    private function offerView(SaleSailOfferDTO $offer, ?AuthContextDTO $ctx = null): array
    {
        $row = $offer->toArray();
        $typeDefinitions = $this->offerTypeDefinitions();
        $typeDefinition = $typeDefinitions[$offer->offerType] ?? ['label' => ucfirst($offer->offerType), 'requiresPdf' => true];
        $row['offerTypeRequiresPdf'] = $typeDefinition['requiresPdf'];
        if ($offer->leadId !== null) {
            $lead = $this->repo->findLead($offer->tenantId, $offer->leadId);
            $row['ownerId'] = $lead?->ownerId;
        } else {
            $row['ownerId'] = null;
        }
        if ($offer->opportunityId !== null) {
            $opportunity = $this->repo->findOpportunity($offer->tenantId, $offer->opportunityId);
            $row['opportunityName'] = $opportunity?->name ?? '';
            if ($row['ownerId'] === null) {
                $row['ownerId'] = $opportunity?->ownerId;
            }
        } else {
            $row['opportunityName'] = '';
        }
        $recipientEmail = '';
        if ($offer->opportunityId !== null) {
            $opportunityForEmail = $this->repo->findOpportunity($offer->tenantId, $offer->opportunityId);
            $recipientEmail = trim((string) ($opportunityForEmail?->email ?? ''));
        }
        if ($recipientEmail === '' && $offer->leadId !== null) {
            $leadForEmail = $this->repo->findLead($offer->tenantId, $offer->leadId);
            $recipientEmail = trim((string) ($leadForEmail?->email ?? ''));
        }
        $row['recipientEmail'] = $recipientEmail;
        $row['ownerName'] = $this->ownerName($row['ownerId'] ?? null, $offer->tenantId);
        $row['submittedByName'] = $this->ownerName($offer->submittedById, $offer->tenantId);
        $row['decidedByName'] = $this->ownerName($offer->decidedById, $offer->tenantId);
        $row['sentByName'] = $this->ownerName($offer->sentById, $offer->tenantId);
        $mailStatus = null;
        $mailError = null;
        if ($offer->sentMailMessageId !== null) {
            $sentMessage = $this->repo->findMailMessage($offer->tenantId, $offer->sentMailMessageId);
            if ($sentMessage !== null) {
                $mailStatus = $sentMessage->status;
                $mailError = $sentMessage->error;
            }
        }
        $row['mailStatus'] = $mailStatus;
        $row['mailError'] = $mailError;
        $attachmentRows = [];
        if ($this->attachments !== null) {
            foreach ($this->attachments->itemsForEntity($offer->tenantId, 'sale_sail_offer', $offer->id) as $attachment) {
                $attachmentRows[] = [
                    'id' => $attachment->id,
                    'filename' => $attachment->filename,
                    'mime' => $attachment->mime,
                    'extension' => $attachment->extension,
                    'sizeBytes' => $attachment->sizeBytes,
                    'description' => $attachment->description,
                    'uploadedById' => $attachment->uploadedById,
                    'uploadedByName' => $attachment->uploadedByName,
                    'uploadedAt' => $attachment->uploadedAt,
                ];
            }
        }
        $row['attachments'] = $attachmentRows;
        $row['selfApproved'] = $offer->decidedById !== null
            && $offer->submittedById !== null
            && $offer->decidedById === $offer->submittedById;
        if ($ctx !== null) {
            $isApprover = $this->canApproveOffers($ctx);
            $manageable = $this->offerManageableBy($ctx, $offer);
            $editable = $manageable && in_array($offer->status, ['draft', 'changes_requested'], true);
            $selfBlocked = false;
            $selfSole = false;
            if ($isApprover && $offer->status === 'pending_approval'
                && $offer->submittedById !== null && $offer->submittedById === $ctx->user->id) {
                $verdict = $this->offerSelfApprovalVerdict($ctx, $offer);
                $selfBlocked = $verdict['blocked'];
                $selfSole = $verdict['soleApprover'];
            }
            $row['permissions'] = [
                'canEdit' => $editable,
                'canDelete' => $manageable && $offer->status !== 'pending_approval'
                    && ($isApprover || in_array($offer->status, ['draft', 'changes_requested'], true)),
                'canSubmit' => $manageable && in_array($offer->status, ['draft', 'changes_requested'], true),
                'canApprove' => $isApprover && $offer->status === 'pending_approval' && !$selfBlocked,
                'canRequestChanges' => $isApprover && $offer->status === 'pending_approval',
                'selfApprovalSole' => $selfSole,
                'selfApprovalBlocked' => $selfBlocked,
                'canSendOffer' => ($manageable || $isApprover) && $offer->status === 'prepared',
                'canMarkAccepted' => ($manageable || $isApprover) && $offer->status === 'sent',
                'canMarkDeclined' => ($manageable || $isApprover) && in_array($offer->status, ['prepared', 'sent'], true),
                'canSupersede' => ($isApprover && in_array($offer->status, ['draft', 'prepared', 'sent', 'accepted', 'declined'], true))
                    || ($manageable && in_array($offer->status, ['prepared', 'sent', 'accepted', 'declined'], true)),
            ];
            $row['access'] = $this->offerAccessMap($ctx, $offer, $selfBlocked, $selfSole);
        }
        return $row;
    }

    /** @return SaleSailOfferDTO[] */
    private function offersForLead(string $tenantId, string $leadId): array
    {
        $items = array_values(array_filter(
            $this->repo->offersForTenant($tenantId),
            static fn (SaleSailOfferDTO $offer): bool => $offer->leadId === $leadId
        ));
        usort($items, static fn (SaleSailOfferDTO $a, SaleSailOfferDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        return $items;
    }

    /** @return SaleSailOfferDTO[] */
    private function offersForOpportunity(SaleSailOpportunityDTO $opportunity): array
    {
        $items = array_values(array_filter(
            $this->repo->offersForTenant($opportunity->tenantId),
            static fn (SaleSailOfferDTO $offer): bool => $offer->opportunityId === $opportunity->id
        ));
        usort($items, static fn (SaleSailOfferDTO $a, SaleSailOfferDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        return $items;
    }

    private function recordOfferActivity(AuthContextDTO $ctx, SaleSailOfferDTO $offer, string $now): void
    {
        if ($offer->leadId === null && $offer->opportunityId === null) {
            return;
        }
        $body = sprintf('Price offer: %s %s - %s', number_format($offer->amount, 2, '.', ''), $offer->currency, ucfirst($offer->status));
        if ($offer->notes !== '') {
            $body .= "\n" . $offer->notes;
        }
        $this->repo->saveActivity(new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $ctx->tenant->id,
            leadId: $offer->leadId,
            opportunityId: $offer->opportunityId,
            type: 'offering',
            subject: mb_substr('Price offer - ' . $offer->title, 0, 200),
            body: mb_substr($body, 0, 5000),
            direction: 'outbound',
            dueAt: null,
            completedAt: $now,
            ownerId: $ctx->user->id,
            source: 'offer',
            externalId: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    /** @return \TinyTickets\Dto\AttachmentDTO[] */
    private function offerPdfAttachments(string $tenantId, string $offerId): array
    {
        if ($this->attachments === null) {
            return [];
        }
        return array_values(array_filter(
            $this->attachments->itemsForEntity($tenantId, 'sale_sail_offer', $offerId),
            static fn (\TinyTickets\Dto\AttachmentDTO $attachment): bool => strtolower($attachment->extension) === 'pdf'
                || strtolower($attachment->mime) === 'application/pdf'
        ));
    }

    private function purgeOfferAttachments(string $tenantId, string $offerId): void
    {
        $this->attachments?->purgeForEntity($tenantId, 'sale_sail_offer', $offerId);
    }

    private function findOfferOrFail(AuthContextDTO $ctx, string $id): SaleSailOfferDTO
    {
        return $this->findVisibleOfferOrFail($ctx, $id);
    }

    /** @return array<string, mixed> */
    private function opportunityView(SaleSailOpportunityDTO $opportunity, ?AuthContextDTO $ctx = null): array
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
        $row['converted'] = $opportunity->convertedOrganisationId !== null;
        $row['conversionReady'] = $opportunity->stage === 'won' && $opportunity->convertedOrganisationId === null && $progress['complete'];
        $row['ownerName'] = $this->ownerName($opportunity->ownerId, $opportunity->tenantId);
        $row['teamName'] = $this->teamName($opportunity->ownerTeamId, $opportunity->tenantId);
        if ($ctx !== null) {
            $row['ownership'] = $this->ownershipState($ctx, $opportunity->ownerId, $opportunity->ownerTeamId);
            $row['permissions'] = [
                'canManage' => $this->canManageRecord($ctx, $opportunity->ownerId, $opportunity->ownerTeamId),
                'canClaim' => $this->allows($ctx, 'app:sale_sail:manage') && $opportunity->ownerId === null,
                'canAssign' => $this->canAssignRecords($ctx) || ($opportunity->ownerId === $ctx->user?->id),
            ];
            $row['access'] = $this->opportunityAccessMap($ctx, $opportunity);
        }
        return $row;
    }

    /** @return array<string, mixed> */
    private function companyView(SaleSailCompanyDTO $company, ?int $contactCount = null, ?AuthContextDTO $ctx = null): array
    {
        $row = $company->toArray();
        $row['contactCount'] = $contactCount ?? count(array_filter(
            $this->repo->contactsForTenant($company->tenantId),
            static fn (SaleSailContactDTO $c): bool => $c->companyId === $company->id
        ));
        $row['converted'] = $company->convertedOrganisationId !== null;
        $row['teamName'] = $this->teamName($company->ownerTeamId, $company->tenantId);
        $owners = [];
        foreach ($this->repo->leadsForTenant($company->tenantId) as $lead) {
            if ($lead->companyId === $company->id && $lead->ownerId !== null) {
                $owners[$lead->ownerId] = true;
            }
        }
        $primaryOwnerId = array_key_first($owners);
        $row['primaryOwnerId'] = $primaryOwnerId;
        $row['primaryOwnerName'] = $primaryOwnerId !== null ? $this->ownerName($primaryOwnerId, $company->tenantId) : '';
        $row['ownerCount'] = count($owners);
        if ($ctx !== null) {
            $row['ownership'] = $this->ownershipState($ctx, $primaryOwnerId, $company->ownerTeamId, count($owners) > 1);
            $row['collision'] = $this->collisionState($ctx, $primaryOwnerId, $company->ownerTeamId, count($owners) > 1);
            $row['access'] = $this->companyAccessMap($ctx, $company);
        }
        return $row;
    }

    /** @param array<string, string> $companies @return array<string, mixed> */
    private function contactView(SaleSailContactDTO $contact, array $companies, ?AuthContextDTO $ctx = null): array
    {
        $row = $contact->toArray();
        $row['companyName'] = $contact->companyId !== null ? ($companies[$contact->companyId] ?? '') : '';
        $row['converted'] = $contact->convertedContactId !== null;
        $row['teamName'] = $this->teamName($contact->ownerTeamId, $contact->tenantId);
        $owners = [];
        foreach ($this->repo->leadsForTenant($contact->tenantId) as $lead) {
            if ($lead->contactId === $contact->id && $lead->ownerId !== null) {
                $owners[$lead->ownerId] = true;
            }
        }
        $primaryOwnerId = array_key_first($owners);
        $row['primaryOwnerId'] = $primaryOwnerId;
        $row['primaryOwnerName'] = $primaryOwnerId !== null ? $this->ownerName($primaryOwnerId, $contact->tenantId) : '';
        $row['ownerCount'] = count($owners);
        if ($ctx !== null) {
            $row['ownership'] = $this->ownershipState($ctx, $primaryOwnerId, $contact->ownerTeamId, count($owners) > 1);
            $row['collision'] = $this->collisionState($ctx, $primaryOwnerId, $contact->ownerTeamId, count($owners) > 1);
            $row['access'] = $this->contactAccessMap($ctx, $contact);
        }
        return $row;
    }

    /** @return array{state:string,label:string,yours:bool,unassigned:bool,colleagueOwned:bool,otherTeam:bool,teamReadable:bool} */
    private function ownershipState(AuthContextDTO $ctx, ?string $ownerId, ?string $ownerTeamId, bool $shared = false): array
    {
        $yours = $ownerId !== null && $ownerId === $ctx->user?->id;
        $unassigned = $ownerId === null;
        $teamReadable = $this->teamVisible($ctx, $ownerTeamId);
        $otherTeam = $ownerTeamId !== null && !$teamReadable && !$this->canViewAll($ctx) && $ownerId !== $ctx->user?->id;
        $state = $yours ? 'yours' : ($unassigned ? 'unassigned' : (($otherTeam) ? 'other_team' : 'colleague_owned'));
        $label = match ($state) {
            'yours' => 'Yours',
            'unassigned' => 'Unassigned',
            'other_team' => 'Other team',
            default => 'Colleague-owned',
        };
        return [
            'state' => $state,
            'label' => $label,
            'yours' => $yours,
            'unassigned' => $unassigned,
            'colleagueOwned' => $state === 'colleague_owned',
            'otherTeam' => $otherTeam,
            'teamReadable' => $teamReadable,
            'shared' => $shared,
        ];
    }

    /** @return array{ownedByOther:bool,shared:bool,message:string} */
    private function collisionState(AuthContextDTO $ctx, ?string $ownerId, ?string $ownerTeamId, bool $shared = false): array
    {
        $ownedByOther = $ownerId !== null && $ownerId !== $ctx->user?->id;
        $sameTeam = $this->teamVisible($ctx, $ownerTeamId);
        $message = '';
        if ($shared || $ownedByOther) {
            $otherName = $ownerId !== null ? $this->ownerName($ownerId, $ctx->tenant->id) : '';
            if ($shared) {
                $message = 'Shared record with multiple owners' . ($otherName !== '' ? ' including ' . $otherName : '') . '.';
            } elseif ($ownedByOther && $sameTeam) {
                $message = 'Colleague-owned by ' . ($otherName !== '' ? $otherName : 'another sales user') . ' in your team; editing requires ownership or manager authority.';
            } elseif ($ownedByOther) {
                $message = 'Owned by another sales user' . ($otherName !== '' ? ' (' . $otherName . ')' : '') . '; editing requires ownership or manager authority.';
            }
        }
        return ['ownedByOther' => $ownedByOther, 'shared' => $shared, 'message' => $message];
    }

    /** @return array<string, mixed> */
    private function activityView(SaleSailActivityDTO $activity, ?AuthContextDTO $ctx = null): array
    {
        $row = $activity->toArray();
        $row['done'] = $activity->completedAt !== null;
        if ($ctx !== null) {
            $row['access'] = $this->activityAccessMap($ctx, $activity);
        }
        return $row;
    }

    /**
     * @param array<int, array<string, mixed>> $template
     * @return array{items:array<int,array<string,mixed>>,progress:array<string,mixed>,missingFields:array<string,string[]>}
     */
    private function leadChecklistState(SaleSailLeadDTO $lead, ?SaleSailCompanyDTO $company, ?SaleSailContactDTO $contact, ?array $template = null): array
    {
        $template ??= $this->checklistTemplate();
        $items = [];
        $effective = [];
        $missingFields = [];
        foreach ($template as $item) {
            $hydrated = $item;
            $hydrated['fields'] = [];
            foreach (($item['fields'] ?? []) as $field) {
                $field['value'] = $this->fieldCurrentValue($lead, $company, $contact, (string) $field['key']);
                $hydrated['fields'][] = $field;
            }
            $missing = $this->missingRequiredFieldsForItem($hydrated, $lead, $company, $contact);
            if ($missing !== []) {
                $missingFields[(string) $item['id']] = $missing;
            }
            $done = !empty($lead->checklist[(string) $item['id']]) && $missing === [];
            $hydrated['done'] = $done;
            $items[] = $hydrated;
            $effective[(string) $item['id']] = $done;
        }
        return [
            'items' => $items,
            'progress' => $this->checklistProgress($effective, $items),
            'missingFields' => $missingFields,
        ];
    }

    private function fieldCurrentValue(SaleSailLeadDTO $lead, ?SaleSailCompanyDTO $company, ?SaleSailContactDTO $contact, string $key): string
    {
        return match ($key) {
            'company.industry' => $company?->industry ?? '',
            'company.website' => $company?->website ?? '',
            'company.city' => $company?->city ?? '',
            'company.country' => $company?->country ?? '',
            'company.description' => $company?->description ?? '',
            'company.phone' => $company?->phone ?? '',
            'contact.jobTitle' => $lead->jobTitle !== '' ? $lead->jobTitle : ($contact?->jobTitle ?? ''),
            'contact.notes' => $contact?->notes ?? '',
            'contact.phone' => $lead->phone !== '' ? $lead->phone : ($contact?->phone ?? ''),
            'lead.callReason' => $lead->callReason,
            'lead.interest' => $lead->interest,
            'lead.timeline' => $lead->timeline,
            'lead.budget' => $lead->budget,
            'lead.estimatedValue' => $lead->estimatedValue > 0 ? rtrim(rtrim(number_format($lead->estimatedValue, 2, '.', ''), '0'), '.') : '',
            'lead.nextStep' => $lead->nextStep,
            'lead.notes' => $lead->notes,
            'lead.nextActionAt' => $lead->nextActionAt ?? '',
            'lead.nextActionType' => $lead->nextActionType,
            'lead.currentSolution' => $lead->currentSolution,
            'lead.stakeholders' => $lead->stakeholders,
            'lead.employees' => $lead->employees,
            'lead.annualTurnover' => $lead->annualTurnover,
            'lead.profitTrend' => $lead->profitTrend,
            'lead.keyPeople' => $lead->keyPeople,
            default => '',
        };
    }

    /** @param array<string, mixed> $item @return string[] */
    private function missingRequiredFieldsForItem(array $item, SaleSailLeadDTO $lead, ?SaleSailCompanyDTO $company, ?SaleSailContactDTO $contact): array
    {
        $missing = [];
        foreach (($item['fields'] ?? []) as $field) {
            if (empty($field['required'])) {
                continue;
            }
            $value = $this->fieldCurrentValue($lead, $company, $contact, (string) $field['key']);
            if (trim($value) === '') {
                $missing[] = (string) $field['key'];
            }
        }
        return $missing;
    }

    /**
     * Validate input values for one checklist step and return sanitized values.
     *
     * @param array<string, mixed> $item
     * @param array<string, mixed> $fields
     * @param array<string, string> $errors
     * @return array<string, string>
     */
    private function sanitizeChecklistFields(array $item, array $fields, array &$errors): array
    {
        $allowed = [];
        foreach (($item['fields'] ?? []) as $field) {
            $allowed[(string) $field['key']] = $field;
        }
        $out = [];
        foreach ($fields as $key => $raw) {
            $key = (string) $key;
            if (!isset($allowed[$key])) {
                continue;
            }
            $field = $allowed[$key];
            $value = is_scalar($raw) || $raw === null ? trim((string) ($raw ?? '')) : '';
            $max = (int) ($field['maxLength'] ?? 0);
            if ($max > 0 && mb_strlen($value) > $max) {
                $errors[$key] = $field['label'] . ' must be ' . $max . ' characters or fewer.';
                continue;
            }
            $type = (string) ($field['type'] ?? 'text');
            if ($type === 'number' && $value !== '' && (!is_numeric($value) || (float) $value < 0)) {
                $errors[$key] = $field['label'] . ' must be a positive number.';
                continue;
            }
            if ($type === 'url' && $value !== '') {
                $scheme = strtolower((string) (parse_url($value, PHP_URL_SCHEME) ?? ''));
                if (filter_var($value, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
                    $errors[$key] = $field['label'] . ' must be a valid http(s) URL.';
                    continue;
                }
            }
            if ($type === 'select' && $value !== '' && !empty($field['options'])) {
                $values = array_map(static fn (array $o): string => (string) $o['value'], $field['options']);
                if (!in_array($value, $values, true)) {
                    $errors[$key] = 'Select a valid ' . strtolower((string) $field['label']) . '.';
                    continue;
                }
            }
            if ($type === 'datetime-local' && $value !== '') {
                $normalised = $this->normaliseDateTime($value);
                if ($normalised === null) {
                    $errors[$key] = $field['label'] . ' must be a valid date and time.';
                    continue;
                }
                $value = $normalised;
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /** @param array<string, string> $values */
    private function applyChecklistFields(SaleSailLeadDTO $lead, ?SaleSailCompanyDTO &$company, ?SaleSailContactDTO &$contact, array $values): void
    {
        $now = Dates::now();
        $companyValues = array_filter($values, static fn (string $key): bool => str_starts_with($key, 'company.'), ARRAY_FILTER_USE_KEY);
        if ($companyValues !== []) {
            if ($company === null) {
                $company = $this->findOrCreateCompany($lead->tenantId, $lead->companyName, $lead->source, $now);
                $lead->companyId = $company->id;
            }
            $company = new SaleSailCompanyDTO(
                $company->id,
                $company->tenantId,
                $company->name,
                $companyValues['company.website'] ?? $company->website,
                $companyValues['company.industry'] ?? $company->industry,
                $companyValues['company.phone'] ?? $company->phone,
                $companyValues['company.city'] ?? $company->city,
                $companyValues['company.country'] ?? $company->country,
                $company->status,
                $company->source,
                $companyValues['company.description'] ?? $company->description,
                $company->convertedOrganisationId,
                $company->convertedAt,
                $company->createdAt,
                $now
            );
            $this->repo->saveCompany($company);
        }
        $contactValues = array_filter($values, static fn (string $key): bool => str_starts_with($key, 'contact.'), ARRAY_FILTER_USE_KEY);
        if ($contactValues !== []) {
            if ($contact === null) {
                $contact = $this->findOrCreateContact($lead->tenantId, (string) $lead->companyId, $lead->contactName, $lead->email, $lead->phone, $lead->jobTitle, $lead->source, $now);
                $lead->contactId = $contact->id;
            }
            $jobTitle = $contactValues['contact.jobTitle'] ?? ($lead->jobTitle !== '' ? $lead->jobTitle : $contact->jobTitle);
            $phone = $contactValues['contact.phone'] ?? ($lead->phone !== '' ? $lead->phone : $contact->phone);
            $notes = $contactValues['contact.notes'] ?? $contact->notes;
            $contact = new SaleSailContactDTO(
                $contact->id,
                $contact->tenantId,
                $contact->companyId,
                $contact->name,
                $contact->email,
                $phone,
                $jobTitle,
                $notes,
                $contact->source,
                $contact->convertedContactId,
                $contact->convertedAt,
                $contact->createdAt,
                $now
            );
            $this->repo->saveContact($contact);
            $lead->jobTitle = $jobTitle;
            $lead->phone = $phone;
        }
        if (array_key_exists('lead.callReason', $values)) {
            $lead->callReason = $values['lead.callReason'];
        }
        if (array_key_exists('lead.interest', $values)) {
            $lead->interest = $values['lead.interest'];
        }
        if (array_key_exists('lead.timeline', $values)) {
            $lead->timeline = $values['lead.timeline'];
        }
        if (array_key_exists('lead.budget', $values)) {
            $lead->budget = $values['lead.budget'];
        }
        if (array_key_exists('lead.estimatedValue', $values)) {
            $lead->estimatedValue = $values['lead.estimatedValue'] === '' ? 0.0 : round((float) $values['lead.estimatedValue'], 2);
        }
        if (array_key_exists('lead.nextStep', $values)) {
            $lead->nextStep = $values['lead.nextStep'];
        }
        if (array_key_exists('lead.notes', $values)) {
            $lead->notes = $values['lead.notes'];
        }
        if (array_key_exists('lead.nextActionAt', $values)) {
            $lead->nextActionAt = $values['lead.nextActionAt'] === '' ? null : $values['lead.nextActionAt'];
        }
        if (array_key_exists('lead.nextActionType', $values)) {
            $lead->nextActionType = $values['lead.nextActionType'];
        }
        if (array_key_exists('lead.currentSolution', $values)) {
            $lead->currentSolution = $values['lead.currentSolution'];
        }
        if (array_key_exists('lead.stakeholders', $values)) {
            $lead->stakeholders = $values['lead.stakeholders'];
        }
        if (array_key_exists('lead.employees', $values)) { $lead->employees = $values['lead.employees']; }
        if (array_key_exists('lead.annualTurnover', $values)) { $lead->annualTurnover = $values['lead.annualTurnover']; }
        if (array_key_exists('lead.profitTrend', $values)) { $lead->profitTrend = $values['lead.profitTrend']; }
        if (array_key_exists('lead.keyPeople', $values)) { $lead->keyPeople = $values['lead.keyPeople']; }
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

    /** @return array{code:string, params:array<string,string>} */
    private function assistantPromptState(string $status, array $progress): array
    {
        if ($status === 'converted') {
            return ['code' => 'lead_transferred', 'params' => []];
        }
        if ($status === 'disqualified') {
            return ['code' => 'lead_disqualified', 'params' => []];
        }
        if ($progress['complete']) {
            return ['code' => 'checklist_complete', 'params' => []];
        }
        foreach ($this->checklistTemplate() as $item) {
            if (($item['id'] ?? '') === $progress['next']) {
                return [
                    'code' => 'next_checklist_step',
                    'params' => [
                        'itemId' => (string) ($item['id'] ?? ''),
                        'label' => (string) ($item['label'] ?? ''),
                        'hint' => (string) ($item['hint'] ?? ''),
                    ],
                ];
            }
        }
        return ['code' => 'checklist_in_progress', 'params' => []];
    }

    private function assistantPrompt(string $status, array $progress): string
    {
        $state = $this->assistantPromptState($status, $progress);
        return match ($state['code']) {
            'lead_transferred' => 'Lead transferred to Tiny Tickets. Keep the opportunity moving through the pipeline.',
            'lead_disqualified' => 'This lead is disqualified; record the reason in the notes and move on to the next call.',
            'checklist_complete' => 'Checklist complete - the lead is ready to convert and transfer into Tiny Tickets.',
            'next_checklist_step' => 'Next step: ' . ($state['params']['label'] ?? '') . ' - ' . ($state['params']['hint'] ?? ''),
            default => 'Work through the checklist before converting the lead.',
        };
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

    /** @param array<string, mixed> $clean */
    private function saveLeadCompanyProfile(SaleSailCompanyDTO $company, array $clean, string $now): SaleSailCompanyDTO
    {
        $website = (string) ($clean['companyWebsite'] ?? '');
        $industry = (string) ($clean['companyIndustry'] ?? '');
        $city = (string) ($clean['companyCity'] ?? '');
        $country = (string) ($clean['companyCountry'] ?? '');
        $description = (string) ($clean['companyDescription'] ?? '');
        if ($website === '' && $industry === '' && $city === '' && $country === '' && $description === '') {
            return $company;
        }
        $updated = new SaleSailCompanyDTO(
            $company->id, $company->tenantId, $company->name,
            $website !== '' ? $website : $company->website,
            $industry !== '' ? $industry : $company->industry,
            $company->phone,
            $city !== '' ? $city : $company->city,
            $country !== '' ? $country : $company->country,
            $company->status, $company->source,
            $description !== '' ? $description : $company->description,
            $company->convertedOrganisationId, $company->convertedAt, $company->createdAt, $now, $company->ownerTeamId
        );
        $this->repo->saveCompany($updated);
        return $updated;
    }

    private function findOrCreateCompany(string $tenantId, string $name, string $source, string $now, ?string $ownerTeamId = null): SaleSailCompanyDTO
    {
        $normalised = mb_strtolower(trim($name));
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            if (mb_strtolower(trim($company->name)) === $normalised) {
                if ($company->ownerTeamId === null && $ownerTeamId !== null) {
                    $updated = new SaleSailCompanyDTO(
                        $company->id, $company->tenantId, $company->name, $company->website, $company->industry,
                        $company->phone, $company->city, $company->country, $company->status, $company->source,
                        $company->description, $company->convertedOrganisationId, $company->convertedAt,
                        $company->createdAt, $now, $ownerTeamId
                    );
                    $this->repo->saveCompany($updated);
                    return $updated;
                }
                return $company;
            }
        }
        $company = new SaleSailCompanyDTO(
            Ids::new('ssc'), $tenantId, trim($name), '', '', '', '', '', 'prospect', $source, '', null, null, $now, $now, $ownerTeamId
        );
        $this->repo->saveCompany($company);
        return $company;
    }

    private function findOrCreateContact(string $tenantId, string $companyId, string $name, string $email, string $phone, string $jobTitle, string $source, string $now, ?string $ownerTeamId = null): SaleSailContactDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            if ($email !== '' && $contact->email === $email) {
                if ($contact->ownerTeamId === null && $ownerTeamId !== null) {
                    $updated = new SaleSailContactDTO(
                        $contact->id, $contact->tenantId, $contact->companyId, $contact->name, $contact->email,
                        $contact->phone, $contact->jobTitle, $contact->notes, $contact->source,
                        $contact->convertedContactId, $contact->convertedAt, $contact->createdAt, $now, $ownerTeamId
                    );
                    $this->repo->saveContact($updated);
                    return $updated;
                }
                return $contact;
            }
        }
        $contact = new SaleSailContactDTO(
            Ids::new('ssp'), $tenantId, $companyId, trim($name), $email, trim($phone), trim($jobTitle), '', $source, null, null, $now, $now, $ownerTeamId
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

    /** Normalize an ISO/HTML datetime-local value to the UTC storage format. */
    private function normaliseDateTime(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if ($text === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', $text) === 1) {
            $text = str_replace(' ', 'T', $text) . ':00Z';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/', $text) !== 1) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($text);
        } catch (\Exception) {
            return null;
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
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
    private function validateOwner(AuthContextDTO $ctx, mixed $rawOwnerId, array &$errors, bool $allowInactiveExisting = false, ?string $existingOwnerId = null): ?string
    {
        $ownerId = trim((string) ($rawOwnerId ?? ''));
        if ($ownerId === '') {
            return null;
        }
        if (strtolower($ownerId) === 'me' || $ownerId === $ctx->user->id) {
            return $ctx->user->id;
        }
        if (!$this->canAssignRecords($ctx) && $existingOwnerId !== $ctx->user->id) {
            $errors['ownerId'] = 'Only a sales manager can assign new records to another owner.';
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
            if (!$allowInactiveExisting && !$this->isSalesUser($owner)) {
                $errors['ownerId'] = 'Select an active sales user from this tenant.';
                return null;
            }
        }
        return $ownerId;
    }

    /** @return string[] */
    private function salesRoles(): array
    {
        $raw = $this->config->get('saleSail', []);
        $roles = is_array($raw) && is_array($raw['salesRoles'] ?? null) ? $raw['salesRoles'] : [];
        $out = [];
        foreach ($roles as $role) {
            if (is_string($role) && trim($role) !== '') {
                $out[] = trim($role);
            }
        }
        return array_values(array_unique($out !== [] ? $out : ['app:sale_sail:sales_rep', 'app:sale_sail:sales_manager']));
    }

    public function isSalesUser(?\TinyTickets\Dto\UserDTO $user): bool
    {
        if ($user === null) {
            return false;
        }
        foreach ($this->salesRoles() as $role) {
            if ($user->hasRole($role)) {
                return true;
            }
        }
        return false;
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
        $currency = is_array($raw) ? strtoupper(trim((string) ($raw['defaultCurrency'] ?? 'EUR'))) : 'EUR';
        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'EUR';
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

    /** @return array<string, bool> */
    private function leadAccessMap(AuthContextDTO $ctx, SaleSailLeadDTO $lead): array
    {
        return $this->authAccessMap($ctx, 'sale_sail_lead', SaleSailPolicies::leadObject($lead), SaleSailPolicies::LEAD_OPERATIONS);
    }

    /** @return array<string, bool> */
    private function opportunityAccessMap(AuthContextDTO $ctx, SaleSailOpportunityDTO $opportunity): array
    {
        return $this->authAccessMap($ctx, 'sale_sail_opportunity', SaleSailPolicies::opportunityObject($opportunity), SaleSailPolicies::LEAD_OPERATIONS);
    }

    /** @return array<string, bool> */
    private function offerAccessMap(AuthContextDTO $ctx, SaleSailOfferDTO $offer, bool $selfBlocked = false, bool $selfSole = false): array
    {
        $map = $this->authAccessMap($ctx, 'sale_sail_offer', $this->offerPolicyObject($offer), SaleSailPolicies::OFFER_OPERATIONS);
        if ($selfBlocked) {
            $map['approve'] = false;
        }
        $map['self_approval_sole'] = $selfSole;
        $map['self_approval_blocked'] = $selfBlocked;
        return $map;
    }

    /** @return array<string, bool> */
    private function companyAccessMap(AuthContextDTO $ctx, SaleSailCompanyDTO $company): array
    {
        $linked = false;
        $owners = [];
        $teams = $company->ownerTeamId !== null ? [$company->ownerTeamId] : [];
        foreach ($this->repo->leadsForTenant($company->tenantId) as $lead) {
            if ($lead->companyId === $company->id) {
                $linked = true;
                $owners[] = $lead->ownerId;
                if ($lead->ownerTeamId !== null) {
                    $teams[] = $lead->ownerTeamId;
                }
            }
        }
        $object = SaleSailPolicies::ownershipObject($company->id, $company->tenantId, $linked, $owners, array_values(array_unique($teams)));
        return $this->authAccessMap($ctx, 'sale_sail_company', $object, SaleSailPolicies::COMPANY_OPERATIONS);
    }

    /** @return array<string, bool> */
    private function contactAccessMap(AuthContextDTO $ctx, SaleSailContactDTO $contact): array
    {
        $linked = false;
        $owners = [];
        $teams = $contact->ownerTeamId !== null ? [$contact->ownerTeamId] : [];
        foreach ($this->repo->leadsForTenant($contact->tenantId) as $lead) {
            if ($lead->contactId === $contact->id) {
                $linked = true;
                $owners[] = $lead->ownerId;
                if ($lead->ownerTeamId !== null) {
                    $teams[] = $lead->ownerTeamId;
                }
            }
        }
        $object = SaleSailPolicies::ownershipObject($contact->id, $contact->tenantId, $linked, $owners, array_values(array_unique($teams)));
        return $this->authAccessMap($ctx, 'sale_sail_contact', $object, SaleSailPolicies::CONTACT_OPERATIONS);
    }

    /** @return array<string, bool> */
    private function activityAccessMap(AuthContextDTO $ctx, SaleSailActivityDTO $activity): array
    {
        $lead = $activity->leadId !== null ? $this->repo->findLead($activity->tenantId, $activity->leadId) : null;
        $opportunity = $activity->opportunityId !== null ? $this->repo->findOpportunity($activity->tenantId, $activity->opportunityId) : null;
        $object = SaleSailPolicies::activityObject($activity, [
            'leadExists' => $lead !== null,
            'leadOwnerId' => $lead?->ownerId,
            'leadTeamId' => $lead?->ownerTeamId,
            'opportunityExists' => $opportunity !== null,
            'opportunityOwnerId' => $opportunity?->ownerId,
            'opportunityTeamId' => $opportunity?->ownerTeamId,
        ]);
        return $this->authAccessMap($ctx, 'sale_sail_activity', $object, SaleSailPolicies::ACTIVITY_OPERATIONS);
    }

    /** @return array<string, bool> */
    private function campaignAccessMap(AuthContextDTO $ctx, SaleSailCampaignDTO $campaign): array
    {
        return $this->authAccessMap($ctx, 'sale_sail_campaign', SaleSailPolicies::campaignObject($campaign), SaleSailPolicies::CAMPAIGN_OPERATIONS);
    }

    private function findLeadOrFail(AuthContextDTO $ctx, string $id): SaleSailLeadDTO
    {
        $lead = $this->repo->findLead($ctx->tenant->id, $id);
        if ($lead === null) {
            throw HttpException::notFound('Lead not found.', 'sale_sail_lead_not_found');
        }
        return $lead;
    }

    private function findVisibleLeadOrFail(AuthContextDTO $ctx, string $id): SaleSailLeadDTO
    {
        $lead = $this->repo->findLead($ctx->tenant->id, $id);
        if ($lead === null || !$this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)) {
            throw HttpException::notFound('Lead not found.', 'sale_sail_lead_not_found');
        }
        return $lead;
    }

    private function findVisibleOpportunityOrFail(AuthContextDTO $ctx, string $id): SaleSailOpportunityDTO
    {
        $opportunity = $this->repo->findOpportunity($ctx->tenant->id, $id);
        if ($opportunity === null || !$this->canViewRecord($ctx, $opportunity->ownerId, $opportunity->ownerTeamId)) {
            throw HttpException::notFound('Opportunity not found.', 'sale_sail_opportunity_not_found');
        }
        return $opportunity;
    }

    private function findVisibleOfferOrFail(AuthContextDTO $ctx, string $id): SaleSailOfferDTO
    {
        $offer = $this->repo->findOffer($ctx->tenant->id, $id);
        if ($offer === null || !$this->offerVisibleTo($ctx, $offer)) {
            throw HttpException::notFound('Offer not found.', 'sale_sail_offer_not_found');
        }
        return $offer;
    }

    private function findVisibleCompanyOrFail(AuthContextDTO $ctx, string $id): SaleSailCompanyDTO
    {
        $company = $this->repo->findCompany($ctx->tenant->id, $id);
        $visible = $this->visibleCompanyIds($ctx);
        if ($company === null || ($visible !== null && !in_array($company->id, $visible, true))) {
            throw HttpException::notFound('Company not found.', 'sale_sail_company_not_found');
        }
        return $company;
    }

    private function findVisibleContactOrFail(AuthContextDTO $ctx, string $id): SaleSailContactDTO
    {
        $contact = $this->repo->findContact($ctx->tenant->id, $id);
        $visible = $this->visibleContactIds($ctx);
        if ($contact === null || ($visible !== null && !in_array($contact->id, $visible, true))) {
            throw HttpException::notFound('Contact not found.', 'sale_sail_contact_not_found');
        }
        return $contact;
    }

    private function canViewAll(AuthContextDTO $ctx): bool
    {
        return $ctx->tenantCan('app:sale_sail:viewAll');
    }

    private function canAssignRecords(AuthContextDTO $ctx): bool
    {
        return $this->allows($ctx, 'app:sale_sail:assign');
    }

    private function canApproveOffers(AuthContextDTO $ctx): bool
    {
        return $this->allows($ctx, 'app:sale_sail:offers.approve');
    }

    /** @return array{self:bool,allowed:bool,blocked:bool,soleApprover:bool,strict:bool,peerCount:int} */
    private function offerSelfApprovalVerdict(AuthContextDTO $ctx, SaleSailOfferDTO $offer): array
    {
        $isSelf = $offer->submittedById !== null && $offer->submittedById === $ctx->user->id;
        if ($this->approvalPolicy !== null) {
            return $this->approvalPolicy->verdict($ctx, $isSelf, 'app:sale_sail:offers.approve');
        }
        $strict = (bool) ($ctx->tenant->strictFourEyes ?? false);
        return [
            'self' => $isSelf,
            'allowed' => !$isSelf,
            'blocked' => $isSelf,
            'soleApprover' => false,
            'strict' => $strict,
            'peerCount' => 0,
        ];
    }

    private function requireAssign(AuthContextDTO $ctx): void
    {
        if (!$this->canAssignRecords($ctx)) {
            throw HttpException::forbidden('Your role cannot reassign Sale Sail records.', 'sale_sail_assign_forbidden');
        }
    }

    private function requireOfferApproval(AuthContextDTO $ctx): void
    {
        if (!$this->canApproveOffers($ctx)) {
            throw HttpException::forbidden('Your role cannot approve Sale Sail offers.', 'sale_sail_offer_approval_forbidden');
        }
    }

    private function canViewRecord(AuthContextDTO $ctx, ?string $ownerId, ?string $ownerTeamId = null): bool
    {
        return SaleSailPolicies::recordVisible($ctx, ['ownerId' => $ownerId, 'ownerTeamId' => $ownerTeamId]);
    }

    private function canManageRecord(AuthContextDTO $ctx, ?string $ownerId, ?string $ownerTeamId = null): bool
    {
        return SaleSailPolicies::recordManageable($ctx, ['ownerId' => $ownerId, 'ownerTeamId' => $ownerTeamId]);
    }

    private function assertRecordManageable(AuthContextDTO $ctx, ?string $ownerId, string $label, ?string $ownerTeamId = null): void
    {
        if ($this->canManageRecord($ctx, $ownerId, $ownerTeamId)) {
            return;
        }
        if ($ownerId === null) {
            throw new HttpException(403, 'sale_sail_claim_required', 'Claim this ' . $label . ' before editing or working on it.');
        }
        throw new HttpException(403, 'sale_sail_record_forbidden', 'This ' . $label . ' belongs to another sales owner.');
    }

    /** @param array<string, mixed> $params */
    private function ownerFilterValue(array $params): string
    {
        $value = $params['ownerId'] ?? ($params['owner'] ?? '');
        $value = strtolower(trim((string) $value));
        return $value === 'all' ? '' : $value;
    }

    private function teamFilterValue(array $params): string
    {
        $value = trim((string) ($params['ownerTeamId'] ?? ''));
        $lower = strtolower($value);
        if ($lower === 'none' || $lower === 'unassigned') {
            return 'unassigned';
        }
        return $lower === 'all' ? '' : $value;
    }

    private function ownerMatchesFilter(?string $ownerId, AuthContextDTO $ctx, string $filter): bool
    {
        if ($filter === '') {
            return true;
        }
        if ($filter === 'me') {
            return $ownerId === $ctx->user->id;
        }
        if ($filter === 'unassigned') {
            return $ownerId === null;
        }
        return $ownerId === $filter;
    }

    /** @param SaleSailActivityDTO[] $activities @param SaleSailLeadDTO[] $visibleLeads @param SaleSailOpportunityDTO[] $visibleOpportunities @return SaleSailActivityDTO[] */
    private function filterVisibleActivities(AuthContextDTO $ctx, array $activities, array $visibleLeads, array $visibleOpportunities): array
    {
        if ($this->canViewAll($ctx)) {
            return $activities;
        }
        $leadIds = [];
        foreach ($visibleLeads as $lead) {
            $leadIds[$lead->id] = true;
        }
        $opportunityIds = [];
        foreach ($visibleOpportunities as $opportunity) {
            $opportunityIds[$opportunity->id] = true;
        }
        return array_values(array_filter($activities, static function (SaleSailActivityDTO $activity) use ($ctx, $leadIds, $opportunityIds): bool {
            if ($activity->leadId !== null && isset($leadIds[$activity->leadId])) {
                return true;
            }
            if ($activity->opportunityId !== null && isset($opportunityIds[$activity->opportunityId])) {
                return true;
            }
            if ($activity->leadId === null && $activity->opportunityId === null) {
                return $activity->ownerId === null || $activity->ownerId === $ctx->user->id;
            }
            return false;
        }));
    }

    private function findManageableActivityOrFail(AuthContextDTO $ctx, string $id): SaleSailActivityDTO
    {
        $activity = $this->repo->findActivity($ctx->tenant->id, $id);
        if ($activity === null) {
            throw HttpException::notFound('Activity not found.', 'sale_sail_activity_not_found');
        }
        if ($this->canViewAll($ctx) || ($activity->ownerId !== null && $activity->ownerId === $ctx->user->id)) {
            return $activity;
        }
        if ($activity->leadId !== null) {
            $lead = $this->repo->findLead($ctx->tenant->id, $activity->leadId);
            if ($lead !== null && $this->canManageRecord($ctx, $lead->ownerId, $lead->ownerTeamId)) {
                return $activity;
            }
        }
        if ($activity->opportunityId !== null) {
            $opportunity = $this->repo->findOpportunity($ctx->tenant->id, $activity->opportunityId);
            if ($opportunity !== null && $this->canManageRecord($ctx, $opportunity->ownerId, $opportunity->ownerTeamId)) {
                return $activity;
            }
        }
        throw HttpException::notFound('Activity not found.', 'sale_sail_activity_not_found');
    }

    /** @return string[]|null null means every company is visible (manager/view-all scope). */
    private function visibleCompanyIds(AuthContextDTO $ctx): ?array
    {
        if ($this->canViewAll($ctx)) {
            return null;
        }
        $tenantId = $ctx->tenant->id;
        $linked = [];
        $visible = [];
        foreach ($this->repo->leadsForTenant($tenantId) as $lead) {
            if ($lead->companyId === null) {
                continue;
            }
            $linked[$lead->companyId] = true;
            if ($this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)) {
                $visible[$lead->companyId] = true;
            }
        }
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            if (!isset($linked[$company->id]) || $this->teamVisible($ctx, $company->ownerTeamId)) {
                $visible[$company->id] = true;
            }
        }
        return array_keys($visible);
    }

    /** @return string[]|null null means every contact is visible (manager/view-all scope). */
    private function visibleContactIds(AuthContextDTO $ctx): ?array
    {
        if ($this->canViewAll($ctx)) {
            return null;
        }
        $tenantId = $ctx->tenant->id;
        $linked = [];
        $visible = [];
        foreach ($this->repo->leadsForTenant($tenantId) as $lead) {
            if ($lead->contactId === null) {
                continue;
            }
            $linked[$lead->contactId] = true;
            if ($this->canViewRecord($ctx, $lead->ownerId, $lead->ownerTeamId)) {
                $visible[$lead->contactId] = true;
            }
        }
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            if (!isset($linked[$contact->id]) || $this->teamVisible($ctx, $contact->ownerTeamId)) {
                $visible[$contact->id] = true;
            }
        }
        return array_keys($visible);
    }

    /** @return array{linked:bool,owners:array<int,?string>} */
    private function offerAccessInfo(SaleSailOfferDTO $offer): array
    {
        $linked = false;
        $owners = [];
        $teams = [];
        if ($offer->leadId !== null) {
            $lead = $this->repo->findLead($offer->tenantId, $offer->leadId);
            if ($lead !== null) {
                $linked = true;
                $owners[] = $lead->ownerId;
                if ($lead->ownerTeamId !== null) {
                    $teams[] = $lead->ownerTeamId;
                }
            }
        }
        if ($offer->opportunityId !== null) {
            $opportunity = $this->repo->findOpportunity($offer->tenantId, $offer->opportunityId);
            if ($opportunity !== null) {
                $linked = true;
                $owners[] = $opportunity->ownerId;
                if ($opportunity->ownerTeamId !== null) {
                    $teams[] = $opportunity->ownerTeamId;
                }
            }
        }
        return ['linked' => $linked, 'owners' => $owners, 'teams' => array_values(array_unique($teams))];
    }

    private function offerPolicyObject(SaleSailOfferDTO $offer): array
    {
        $info = $this->offerAccessInfo($offer);
        return SaleSailPolicies::offerObject($offer, (bool) $info['linked'], $info['owners'], ['ownerTeamIds' => $info['teams']]);
    }

    private function offerVisibleTo(AuthContextDTO $ctx, SaleSailOfferDTO $offer): bool
    {
        return SaleSailPolicies::offerVisible($ctx, $this->offerPolicyObject($offer));
    }

    private function offerManageableBy(AuthContextDTO $ctx, SaleSailOfferDTO $offer): bool
    {
        return SaleSailPolicies::offerManageable($ctx, $this->offerPolicyObject($offer));
    }

    private function assertOfferManageable(AuthContextDTO $ctx, SaleSailOfferDTO $offer): void
    {
        if ($this->offerManageableBy($ctx, $offer)) {
            return;
        }
        $info = $this->offerAccessInfo($offer);
        if (!$info['linked']) {
            throw HttpException::notFound('Offer not found.', 'sale_sail_offer_not_found');
        }
        if (in_array(null, $info['owners'], true)) {
            throw new HttpException(403, 'sale_sail_claim_required', 'Claim the linked lead or opportunity before changing this offer.');
        }
        throw new HttpException(403, 'sale_sail_record_forbidden', 'This offer belongs to another sales owner.');
    }

    private function assertOfferTargetsManageable(AuthContextDTO $ctx, ?string $leadId, ?string $opportunityId, ?SaleSailOfferDTO $existing = null): void
    {
        $unchangedLead = $existing !== null && $existing->leadId === $leadId;
        $unchangedOpportunity = $existing !== null && $existing->opportunityId === $opportunityId;
        if ($leadId !== null && !$unchangedLead) {
            $lead = $this->findVisibleLeadOrFail($ctx, $leadId);
            $this->assertRecordManageable($ctx, $lead->ownerId, 'lead', $lead->ownerTeamId);
        }
        if ($opportunityId !== null && !$unchangedOpportunity) {
            $opportunity = $this->findVisibleOpportunityOrFail($ctx, $opportunityId);
            $this->assertRecordManageable($ctx, $opportunity->ownerId, 'opportunity', $opportunity->ownerTeamId);
        }
    }

    private function assignableOwner(AuthContextDTO $ctx, mixed $rawOwnerId): ?string
    {
        $ownerId = trim((string) ($rawOwnerId ?? ''));
        if ($ownerId === '') {
            return null;
        }
        if ($this->users === null) {
            throw HttpException::validation(['ownerId' => 'Select an active sales user from this tenant.']);
        }
        $owner = $this->users->findById($ownerId);
        if ($owner === null || $owner->tenantId !== $ctx->tenant->id || !$owner->active || !$this->isSalesUser($owner)) {
            throw HttpException::validation(['ownerId' => 'Select an active sales user from this tenant.']);
        }
        return $owner->id;
    }

    private function reassignLinkedMail(string $tenantId, ?string $leadId, ?string $opportunityId, ?string $oldOwnerId, ?string $newOwnerId, string $now, ?string $ownerTeamId = null): void
    {
        $threadIds = [];
        foreach ($this->repo->mailThreadsForTenant($tenantId) as $thread) {
            $matchesLead = $leadId !== null && $thread->leadId === $leadId;
            $matchesOpp = $opportunityId !== null && $thread->opportunityId === $opportunityId;
            if (!$matchesLead && !$matchesOpp) {
                continue;
            }
            $threadIds[$thread->id] = true;
            if ($thread->ownerId !== $newOwnerId) {
                $thread->ownerId = $newOwnerId;
                $thread->updatedAt = $now;
                $this->repo->saveMailThread($thread);
            }
            if ($ownerTeamId !== null && $thread->ownerTeamId !== $ownerTeamId) {
                $thread->ownerTeamId = $ownerTeamId;
                $thread->updatedAt = $now;
                $this->repo->saveMailThread($thread);
            }
        }
        if ($threadIds === []) {
            return;
        }
        foreach ($this->repo->mailMessagesForTenant($tenantId) as $message) {
            if (!isset($threadIds[$message->threadId])) {
                continue;
            }
            $changed = false;
            if (($message->ownerId === null || $message->ownerId === $oldOwnerId) && $message->ownerId !== $newOwnerId) {
                $message->ownerId = $newOwnerId;
                $changed = true;
            }
            if ($ownerTeamId !== null && $message->ownerTeamId !== $ownerTeamId) {
                $message->ownerTeamId = $ownerTeamId;
                $changed = true;
            }
            if ($changed) {
                $message->updatedAt = $now;
                $this->repo->saveMailMessage($message);
            }
        }
        foreach ($this->repo->offersForTenant($tenantId) as $offer) {
            $matchesLead = $leadId !== null && $offer->leadId === $leadId;
            $matchesOpp = $opportunityId !== null && $offer->opportunityId === $opportunityId;
            if (!$matchesLead && !$matchesOpp) {
                continue;
            }
            if ($ownerTeamId !== null && $offer->ownerTeamId !== $ownerTeamId) {
                $offer->ownerTeamId = $ownerTeamId;
                $offer->updatedAt = $now;
                $this->repo->saveOffer($offer);
            }
        }
    }

    private function recordAssignmentActivity(AuthContextDTO $ctx, ?string $leadId, ?string $opportunityId, string $label, ?string $oldOwnerId, ?string $newOwnerId, string $now, string $action): void
    {
        if ($leadId === null && $opportunityId === null) {
            return;
        }
        $newName = $newOwnerId !== null ? ($this->ownerName($newOwnerId, $ctx->tenant->id) ?: $newOwnerId) : 'Unassigned';
        $oldName = $oldOwnerId !== null ? ($this->ownerName($oldOwnerId, $ctx->tenant->id) ?: $oldOwnerId) : 'Unassigned';
        $subject = match ($action) {
            'claimed' => $label . ' claimed by ' . ($this->ownerName($ctx->user->id, $ctx->tenant->id) ?: $ctx->user->name),
            default => $newOwnerId === null
                ? $label . ' returned to unassigned pool'
                : $label . ' assigned to ' . $newName . ($oldOwnerId !== null ? ' (was ' . $oldName . ')' : ''),
        };
        $body = sprintf('%s by %s at %s.', $subject, $ctx->user->name, $now);
        $this->repo->saveActivity(new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $ctx->tenant->id,
            leadId: $leadId,
            opportunityId: $opportunityId,
            type: 'note',
            subject: mb_substr($subject, 0, 200),
            body: mb_substr($body, 0, 5000),
            direction: '',
            dueAt: null,
            completedAt: $now,
            ownerId: $ctx->user->id,
            source: 'assignment',
            externalId: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    /** @return string[] */
    private function offerApproverIds(string $tenantId): array
    {
        if ($this->users === null) {
            return [];
        }
        $ids = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active || $user->apiOnly) {
                continue;
            }
            $permissions = $this->config->permissionsForRoles($user->roles);
            if ($this->rolePacks !== null) {
                foreach ($user->roles as $roleId) {
                    $definition = $this->rolePacks->role((string) $roleId);
                    if ($definition === null) {
                        continue;
                    }
                    foreach (array_merge($definition->capabilities, is_array($definition->metadata['authContextPermissions'] ?? null) ? $definition->metadata['authContextPermissions'] : []) as $capability) {
                        if (is_string($capability) && trim($capability) !== '' && !in_array(trim($capability), $permissions, true)) {
                            $permissions[] = trim($capability);
                        }
                    }
                }
            }
            if (in_array('*', $permissions, true) || in_array('app:sale_sail:offers.approve', $permissions, true)) {
                $ids[] = $user->id;
            }
        }
        return $ids;
    }

    private function notifyOfferApprovers(AuthContextDTO $ctx, SaleSailOfferDTO $offer, string $type, string $dedupeSuffix): void
    {
        $recipients = $this->offerApproverIds($offer->tenantId);
        if ($recipients === []) {
            return;
        }
        $actionHref = UserNotificationService::actionHrefFor('sale_sail_offer', $offer->id, true);
        $params = ['title' => $offer->title, 'offerId' => $offer->id, 'status' => $offer->status];
        $dedupeKey = 'sale_sail_offer:' . $offer->id . ':' . $type . ':' . $dedupeSuffix;
        if ($this->domainEvents !== null) {
            $this->domainEvents->notify($ctx, 'sale_sail', $type, [
                'recipientIds' => $recipients,
                'entityType' => 'sale_sail_offer',
                'entityId' => $offer->id,
                'reference' => $offer->title,
                'actionHref' => $actionHref,
                'params' => $params,
                'dedupeKey' => $dedupeKey,
            ]);
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyMany($offer->tenantId, $recipients, [
            'appId' => 'sale_sail',
            'type' => $type,
            'entityType' => 'sale_sail_offer',
            'entityId' => $offer->id,
            'reference' => $offer->title,
            'actionHref' => $actionHref,
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'params' => $params,
            'dedupeKey' => $dedupeKey,
        ]);
    }

    private function notifyOfferSubmitter(AuthContextDTO $ctx, SaleSailOfferDTO $offer, string $type, string $dedupeSuffix): void
    {
        if ($offer->submittedById === null || $offer->submittedById === '') {
            return;
        }
        $actionHref = UserNotificationService::actionHrefFor('sale_sail_offer', $offer->id, true);
        $params = ['title' => $offer->title, 'offerId' => $offer->id, 'status' => $offer->status];
        $dedupeKey = 'sale_sail_offer:' . $offer->id . ':' . $type . ':' . $dedupeSuffix;
        if ($this->domainEvents !== null) {
            $this->domainEvents->notify($ctx, 'sale_sail', $type, [
                'recipientIds' => [$offer->submittedById],
                'entityType' => 'sale_sail_offer',
                'entityId' => $offer->id,
                'reference' => $offer->title,
                'actionHref' => $actionHref,
                'params' => $params,
                'dedupeKey' => $dedupeKey,
            ]);
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyMany($offer->tenantId, [$offer->submittedById], [
            'appId' => 'sale_sail',
            'type' => $type,
            'entityType' => 'sale_sail_offer',
            'entityId' => $offer->id,
            'reference' => $offer->title,
            'actionHref' => $actionHref,
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'params' => $params,
            'dedupeKey' => $dedupeKey,
        ]);
    }

    private function publishOfferEvent(AuthContextDTO $ctx, string $type, SaleSailOfferDTO $offer, string $idempotencyKey): void
    {
        $payload = [
            'offerId' => $offer->id,
            'title' => $offer->title,
            'status' => $offer->status,
            'leadId' => $offer->leadId,
            'opportunityId' => $offer->opportunityId,
        ];
        $this->publishDomainEvent($ctx, 'sale_sail', $type, $payload, $idempotencyKey);
    }

    private function publishDomainEvent(AuthContextDTO $ctx, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null): void
    {
        if ($this->domainEvents !== null) {
            $this->domainEvents->publish($ctx, $appId, $type, $payload, $idempotencyKey, $correlationId);
            return;
        }
        $this->events?->emit($ctx, $appId, $type, $payload, $idempotencyKey, $correlationId);
    }

    private function recordOfferApprovalActivity(AuthContextDTO $ctx, SaleSailOfferDTO $offer, string $action, string $now, string $note, bool $selfApproved = false): void
    {
        if ($offer->leadId === null && $offer->opportunityId === null) {
            return;
        }
        $labels = ['submitted' => 'Offer submitted for approval', 'approved' => 'Offer approved', 'changes_requested' => 'Offer changes requested'];
        $subject = ($labels[$action] ?? 'Offer approval') . ' - ' . $offer->title;
        $body = sprintf('%s %s %s for "%s" by %s.', ucfirst($action), number_format($offer->amount, 2, '.', ''), $offer->currency, $offer->title, $ctx->user->name);
        if ($selfApproved) {
            $body .= ' Self-approved as the sole eligible approver.';
        }
        if ($note !== '') {
            $body .= "
" . $note;
        }
        $this->repo->saveActivity(new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $ctx->tenant->id,
            leadId: $offer->leadId,
            opportunityId: $offer->opportunityId,
            type: 'note',
            subject: mb_substr($subject, 0, 200),
            body: mb_substr($body, 0, 5000),
            direction: '',
            dueAt: null,
            completedAt: $now,
            ownerId: $ctx->user->id,
            source: 'offer_approval',
            externalId: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    private function findCampaignOrFail(AuthContextDTO $ctx, string $id): SaleSailCampaignDTO
    {
        $campaign = $this->repo->findCampaign($ctx->tenant->id, $id);
        if ($campaign === null) {
            throw HttpException::notFound('Campaign not found.', 'sale_sail_campaign_not_found');
        }
        return $campaign;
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
        return $this->allows($ctx, 'app:sale_sail:manage');
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'app:sale_sail:view')) {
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
