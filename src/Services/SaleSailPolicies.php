<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCampaignDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailMailThreadDTO;
use TinyTickets\Dto\SaleSailOfferDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;

/**
 * Core policy descriptors for Sale Sail CRM records, offers, mail, reports,
 * cold-calling queues and onboarding work. Ownership visibility remains a
 * domain constraint hook; role capabilities stay in configured permissions
 * and the JSON security catalog.
 */
final class SaleSailPolicies
{
    public const LEAD_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete', 'claim', 'assign', 'transfer', 'checklist'];
    public const OFFER_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete', 'submit', 'approve', 'request_changes', 'send', 'mark_accepted', 'mark_declined', 'supersede'];
    public const RECORD_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete'];
    public const ACTIVITY_OPERATIONS = ['read', 'create', 'manage', 'update', 'complete', 'delete'];
    public const CAMPAIGN_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete'];
    public const COMPANY_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete'];
    public const CONTACT_OPERATIONS = ['read', 'create', 'manage', 'update', 'delete'];
    public const MAIL_THREAD_OPERATIONS = ['read', 'compose', 'manage'];
    public const MAIL_MESSAGE_OPERATIONS = ['read', 'manage', 'update', 'send', 'retry'];
    public const MAIL_ATTACHMENT_OPERATIONS = ['read', 'download'];
    public const MAIL_SETTINGS_OPERATIONS = ['read', 'manage', 'send'];
    public const REPORT_OPERATIONS = ['read', 'export'];
    public const QUEUE_OPERATIONS = ['read', 'manage'];
    public const ONBOARDING_OPERATIONS = ['read', 'manage'];
    public const AGENT_OPERATIONS = ['queue', 'lease', 'ack', 'fail', 'bounce', 'heartbeat', 'inbound', 'inbound_policy'];
    public const INBOUND_OPERATIONS = ['receive'];

    public const ROLE_REP = 'app:sale_sail:sales_rep';
    public const ROLE_MANAGER = 'app:sale_sail:sales_manager';
    public const ROLE_INBOUND = 'app:sale_sail:inbound_agent';
    public const ROLE_MAIL_AGENT = 'app:sale_sail:mail_agent';

    public const ROLE_LABELS = [
        self::ROLE_REP => 'Sales rep',
        self::ROLE_MANAGER => 'Sales manager',
        self::ROLE_INBOUND => 'Sale Sail inbound agent',
        self::ROLE_MAIL_AGENT => 'Sale Sail mail agent',
    ];

    public static function roleLabel(string $role): string
    {
        if (isset(self::ROLE_LABELS[$role])) {
            return self::ROLE_LABELS[$role];
        }
        $tail = str_contains($role, ':') ? substr($role, strrpos($role, ':') + 1) : $role;
        return ucfirst(str_replace('_', ' ', $tail));
    }

    /** @return array<string, mixed> */
    public static function leadObject(SaleSailLeadDTO $lead, array $extra = []): array
    {
        return $extra + [
            'id' => $lead->id,
            'tenantId' => $lead->tenantId,
            'ownerId' => $lead->ownerId,
            'ownerTeamId' => $lead->ownerTeamId,
            'status' => $lead->status,
            'companyName' => $lead->companyName,
            'converted' => $lead->status === 'converted',
        ];
    }

    /** @return array<string, mixed> */
    public static function opportunityObject(SaleSailOpportunityDTO $opportunity, array $extra = []): array
    {
        return $extra + [
            'id' => $opportunity->id,
            'tenantId' => $opportunity->tenantId,
            'ownerId' => $opportunity->ownerId,
            'ownerTeamId' => $opportunity->ownerTeamId,
            'stage' => $opportunity->stage,
            'converted' => $opportunity->convertedOrganisationId !== null,
        ];
    }

    /** @param string[] $ownerIds @return array<string, mixed> */
    public static function offerObject(SaleSailOfferDTO $offer, bool $linked, array $ownerIds, array $extra = []): array
    {
        return $extra + [
            'id' => $offer->id,
            'tenantId' => $offer->tenantId,
            'status' => $offer->status,
            'linked' => $linked,
            'ownerIds' => array_values($ownerIds),
            'leadId' => $offer->leadId,
            'opportunityId' => $offer->opportunityId,
            'submittedById' => $offer->submittedById,
            'offerType' => $offer->offerType,
        ];
    }

    /** @param string[] $ownerIds @return array<string, mixed> */
    /** @param string[] $ownerIds @param string[] $ownerTeamIds */
    public static function ownershipObject(string $id, string $tenantId, bool $linked, array $ownerIds, array $ownerTeamIds = [], array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'tenantId' => $tenantId,
            'linked' => $linked,
            'ownerIds' => array_values($ownerIds),
            'ownerTeamIds' => array_values(array_filter($ownerTeamIds, static fn ($id): bool => is_string($id) && $id !== '')),
        ];
    }

    /** @return array<string, mixed> */
    public static function activityObject(SaleSailActivityDTO $activity, array $extra = []): array
    {
        return $extra + [
            'id' => $activity->id,
            'tenantId' => $activity->tenantId,
            'ownerId' => $activity->ownerId,
            'leadId' => $activity->leadId,
            'opportunityId' => $activity->opportunityId,
        ];
    }

    /** @return array<string, mixed> */
    public static function campaignObject(SaleSailCampaignDTO $campaign): array
    {
        return ['id' => $campaign->id, 'tenantId' => $campaign->tenantId, 'name' => $campaign->name];
    }

    /** @return array<string, mixed> */
    public static function mailThreadObject(SaleSailMailThreadDTO $thread, array $extra = []): array
    {
        return $extra + [
            'id' => $thread->id,
            'tenantId' => $thread->tenantId,
            'ownerId' => $thread->ownerId,
            'ownerTeamId' => $thread->ownerTeamId,
            'leadId' => $thread->leadId,
            'opportunityId' => $thread->opportunityId,
            'companyId' => $thread->companyId,
            'contactId' => $thread->contactId,
        ];
    }

    /** @return array<string, mixed> */
    public static function mailMessageObject(SaleSailMailMessageDTO $message, array $extra = []): array
    {
        return $extra + [
            'id' => $message->id,
            'tenantId' => $message->tenantId,
            'threadId' => $message->threadId,
            'ownerId' => $message->ownerId,
            'direction' => $message->direction,
            'status' => $message->status,
        ];
    }

    /** @return array<string, mixed> */
    public static function mailSettingsObject(string $tenantId): array
    {
        return ['id' => 'mail_settings', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function reportObject(string $tenantId): array
    {
        return ['id' => 'reports', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function queueObject(string $tenantId, ?string $ownerId = null): array
    {
        return ['id' => 'cold_calling_queue', 'tenantId' => $tenantId, 'ownerId' => $ownerId];
    }

    /** @return array<string, mixed> */
    public static function onboardingObject(string $tenantId, string $id = 'onboarding'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function agentObject(string $tenantId): array
    {
        return ['id' => 'sale_sail_mail_agent', 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function inboundObject(string $tenantId): array
    {
        return ['id' => 'inbound', 'tenantId' => $tenantId];
    }

    public static function canViewAllTenant($ctx): bool
    {
        return $ctx->tenantCan('app:sale_sail:viewAll');
    }

    public static function teamScopedManager($ctx, mixed $ownerTeamId, string $permission = 'app:sale_sail:manage'): bool
    {
        if (!is_string($ownerTeamId) || $ownerTeamId === '' || $ctx->user === null) {
            return false;
        }
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType !== 'team' || $assignment->scopeId !== $ownerTeamId) {
                continue;
            }
            if (!$ctx->roleAllows($assignment->role, 'app:sale_sail:viewAll')) {
                continue;
            }
            if ($ctx->roleAllows($assignment->role, $permission)
                || $ctx->roleAllows($assignment->role, 'app:sale_sail:manage')
                || $ctx->roleAllows($assignment->role, 'app:sale_sail:mail.manage')) {
                return true;
            }
        }
        return false;
    }

    public static function teamAllowsRead($ctx, mixed $ownerTeamId): bool
    {
        if (!is_string($ownerTeamId) || $ownerTeamId === '') {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        return $ctx->isTeamMember($ownerTeamId) || self::teamScopedManager($ctx, $ownerTeamId);
    }

    public static function teamAllowsManage($ctx, mixed $ownerTeamId, string $permission = 'app:sale_sail:manage'): bool
    {
        if (!is_string($ownerTeamId) || $ownerTeamId === '') {
            return false;
        }
        if (self::canViewAllTenant($ctx) && ($ctx->can($permission) || $ctx->can('app:sale_sail:manage'))) {
            return true;
        }
        return self::teamScopedManager($ctx, $ownerTeamId, $permission);
    }

    /** @param array<int, string|null> $ownerIds */
    public static function recordVisible($ctx, array $object): bool
    {
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        if (!array_key_exists('ownerId', $object)) {
            return false;
        }
        $ownerId = $object['ownerId'];
        if ($ownerId === null || $ownerId === $ctx->user->id) {
            return true;
        }
        return self::teamAllowsRead($ctx, $object['ownerTeamId'] ?? null);
    }

    /** @param array<int, string|null> $ownerIds */
    public static function recordManageable($ctx, array $object): bool
    {
        if (!$ctx->can('app:sale_sail:manage')) {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $ownerId = $object['ownerId'] ?? null;
        if ($ownerId !== null && $ownerId === $ctx->user->id) {
            return true;
        }
        return self::teamAllowsManage($ctx, $object['ownerTeamId'] ?? null);
    }

    public static function ownershipVisible($ctx, array $object): bool
    {
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $linked = (bool) ($object['linked'] ?? false);
        if (!$linked) {
            return true;
        }
        foreach (($object['ownerIds'] ?? []) as $ownerId) {
            if ($ownerId === null || $ownerId === $ctx->user->id) {
                return true;
            }
        }
        foreach (($object['ownerTeamIds'] ?? []) as $ownerTeamId) {
            if (self::teamAllowsRead($ctx, $ownerTeamId)) {
                return true;
            }
        }
        return false;
    }

    public static function offerVisible($ctx, array $object): bool
    {
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        if (empty($object['linked'])) {
            return false;
        }
        foreach (($object['ownerIds'] ?? []) as $ownerId) {
            if ($ownerId === null || $ownerId === $ctx->user->id) {
                return true;
            }
        }
        foreach (($object['ownerTeamIds'] ?? []) as $ownerTeamId) {
            if (self::teamAllowsRead($ctx, $ownerTeamId)) {
                return true;
            }
        }
        return false;
    }

    public static function offerManageable($ctx, array $object): bool
    {
        if (!$ctx->can('app:sale_sail:manage')) {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        foreach (($object['ownerIds'] ?? []) as $ownerId) {
            if ($ownerId !== null && $ownerId === $ctx->user->id) {
                return true;
            }
        }
        foreach (($object['ownerTeamIds'] ?? []) as $ownerTeamId) {
            if (self::teamAllowsManage($ctx, $ownerTeamId)) {
                return true;
            }
        }
        return false;
    }

    public static function threadVisible($ctx, array $object): bool
    {
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $ownerId = !empty($object['leadExists'])
            ? ($object['leadOwnerId'] ?? null)
            : (!empty($object['opportunityExists']) ? ($object['opportunityOwnerId'] ?? null) : ($object['ownerId'] ?? null));
        $ownerTeamId = $object['ownerTeamId'] ?? $object['leadTeamId'] ?? $object['opportunityTeamId'] ?? null;
        $mode = (string) ($object['sharingMode'] ?? 'owner_only');
        if ($mode === 'tenant_view_all') {
            return true;
        }
        // Managers and team-scoped managers keep explicit oversight in every mode.
        if (self::teamAllowsManage($ctx, $ownerTeamId, 'app:sale_sail:mail.manage')
            || self::teamAllowsManage($ctx, $ownerTeamId, 'app:sale_sail:manage')) {
            return true;
        }
        if ($ownerId === null || $ownerId === $ctx->user->id) {
            return true;
        }
        if ($mode === 'team_shared') {
            return self::teamAllowsRead($ctx, $ownerTeamId);
        }
        return false;
    }

    public static function threadManageable($ctx, array $object): bool
    {
        if (!$ctx->can('app:sale_sail:mail.use') && !$ctx->can('app:sale_sail:manage') && !$ctx->can('app:sale_sail:mail.manage')) {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $ownerId = null;
        if (!empty($object['leadExists'])) {
            $ownerId = $object['leadOwnerId'] ?? null;
        } elseif (!empty($object['opportunityExists'])) {
            $ownerId = $object['opportunityOwnerId'] ?? null;
        } else {
            $ownerId = $object['ownerId'] ?? null;
        }
        if ($ownerId !== null && $ownerId === $ctx->user->id) {
            return true;
        }
        $ownerTeamId = $object['ownerTeamId'] ?? $object['leadTeamId'] ?? $object['opportunityTeamId'] ?? null;
        return self::teamAllowsManage($ctx, $ownerTeamId, 'app:sale_sail:manage')
            || self::teamAllowsManage($ctx, $ownerTeamId, 'app:sale_sail:mail.manage');
    }

    public static function messageVisible($ctx, array $object): bool
    {
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $thread = is_array($object['thread'] ?? null) ? $object['thread'] : null;
        if ($thread !== null) {
            return self::threadVisible($ctx, $thread);
        }
        return self::recordVisible($ctx, ['ownerId' => $object['ownerId'] ?? null]);
    }

    public static function messageManageable($ctx, array $object): bool
    {
        if (!$ctx->can('app:sale_sail:mail.use')
            && !$ctx->can('app:sale_sail:manage')
            && !$ctx->can('app:sale_sail:mail.manage')) {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $ownerId = $object['ownerId'] ?? null;
        if ($ownerId !== null && $ownerId === $ctx->user->id) {
            return true;
        }
        $thread = is_array($object['thread'] ?? null) ? $object['thread'] : null;
        if ($thread !== null) {
            $ownerTeamId = $thread['ownerTeamId'] ?? $thread['leadTeamId'] ?? $thread['opportunityTeamId'] ?? null;
            return self::teamAllowsManage($ctx, $ownerTeamId, 'app:sale_sail:manage')
                || self::teamAllowsManage($ctx, $ownerTeamId, 'app:sale_sail:mail.manage');
        }
        return false;
    }

    public static function activityVisible($ctx, array $object): bool
    {
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $leadId = $object['leadId'] ?? null;
        $opportunityId = $object['opportunityId'] ?? null;
        if ($leadId !== null && !empty($object['leadExists']) && self::recordVisible($ctx, ['ownerId' => $object['leadOwnerId'] ?? null, 'ownerTeamId' => $object['leadTeamId'] ?? null])) {
            return true;
        }
        if ($opportunityId !== null && !empty($object['opportunityExists']) && self::recordVisible($ctx, ['ownerId' => $object['opportunityOwnerId'] ?? null, 'ownerTeamId' => $object['opportunityTeamId'] ?? null])) {
            return true;
        }
        if ($leadId === null && $opportunityId === null) {
            $ownerId = $object['ownerId'] ?? null;
            return $ownerId === null || $ownerId === $ctx->user->id;
        }
        return false;
    }

    public static function activityManageable($ctx, array $object): bool
    {
        if (!$ctx->can('app:sale_sail:manage')) {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        $ownerId = $object['ownerId'] ?? null;
        if ($ownerId !== null && $ownerId === $ctx->user->id) {
            return true;
        }
        if (!empty($object['leadExists']) && self::recordManageable($ctx, ['ownerId' => $object['leadOwnerId'] ?? null, 'ownerTeamId' => $object['leadTeamId'] ?? null])) {
            return true;
        }
        if (!empty($object['opportunityExists']) && self::recordManageable($ctx, ['ownerId' => $object['opportunityOwnerId'] ?? null, 'ownerTeamId' => $object['opportunityTeamId'] ?? null])) {
            return true;
        }
        return false;
    }

    /**
     * Direct domain access map for a Sale Sail resource. Replaces the legacy
     * AuthorizationPolicyRegistry descriptors with the same visibility,
     * ownership, manager/team and workflow constraints used by the services.
     *
     * @param array<string,mixed> $object
     * @param string[] $operations
     * @return array<string,bool>
     */
    public static function accessMap($ctx, string $type, array $object, array $operations): array
    {
        $maps = [
            'sale_sail_lead' => self::leadAccessMap($ctx, $object, $operations),
            'sale_sail_opportunity' => self::leadAccessMap($ctx, $object, $operations),
            'sale_sail_offer' => self::offerAccessMap($ctx, $object, $operations),
            'sale_sail_company' => self::ownershipAccessMap($ctx, $object, $operations),
            'sale_sail_contact' => self::ownershipAccessMap($ctx, $object, $operations),
            'sale_sail_activity' => self::activityAccessMap($ctx, $object, $operations),
            'sale_sail_campaign' => self::campaignAccessMap($ctx, $object, $operations),
            'sale_sail_mail_thread' => self::mailThreadAccessMap($ctx, $object, $operations),
            'sale_sail_mail_message' => self::mailMessageAccessMap($ctx, $object, $operations),
            'sale_sail_mail_attachment' => self::mailAttachmentAccessMap($ctx, $object, $operations),
            'sale_sail_mail_settings' => self::mailSettingsAccessMap($ctx, $object, $operations),
            'sale_sail_report' => self::reportAccessMap($ctx, $object, $operations),
            'sale_sail_cold_calling_queue' => self::queueAccessMap($ctx, $object, $operations),
            'sale_sail_onboarding_task' => self::queueAccessMap($ctx, $object, $operations),
            'sale_sail_mail_agent' => self::agentAccessMap($ctx, $object, $operations),
            'sale_sail_inbound' => self::inboundAccessMap($ctx, $object, $operations),
            'sale_sail' => self::workspaceAccessMap($ctx, $object, $operations),
        ];
        $aliases = [
            'lead' => 'sale_sail_lead', 'opportunity' => 'sale_sail_opportunity',
            'offer' => 'sale_sail_offer', 'company' => 'sale_sail_company',
            'contact' => 'sale_sail_contact', 'activity' => 'sale_sail_activity',
            'campaign' => 'sale_sail_campaign', 'mail_thread' => 'sale_sail_mail_thread',
            'mail_message' => 'sale_sail_mail_message', 'mail_attachment' => 'sale_sail_mail_attachment',
            'cold_calling_queue' => 'sale_sail_cold_calling_queue', 'onboarding_task' => 'sale_sail_onboarding_task',
        ];
        $type = $aliases[$type] ?? $type;
        return $maps[$type] ?? array_fill_keys($operations, false);
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function leadAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $view = $ctx->can('app:sale_sail:view');
        $manage = $ctx->can('app:sale_sail:manage');
        $visible = self::recordVisible($ctx, $object);
        $manageable = self::recordManageable($ctx, $object);
        $ownerId = $object['ownerId'] ?? null;
        foreach ($operations as $op) {
            $out[$op] = match ($op) {
                'read' => $view && $visible,
                'create' => $manage,
                'manage', 'update', 'delete', 'checklist' => $manage && $manageable,
                'claim' => $manage && array_key_exists('ownerId', $object) && $ownerId === null,
                'assign' => $manage && ($ctx->can('app:sale_sail:assign') || ($ownerId !== null && $ownerId === ($ctx->user->id ?? null))),
                'transfer' => $manage && $ctx->can('app:sale_sail:transfer') && $manageable,
                default => $manage && $manageable,
            };
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function offerAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $view = $ctx->can('app:sale_sail:view');
        $manage = $ctx->can('app:sale_sail:manage');
        $approver = $ctx->can('app:sale_sail:offers.approve');
        $visible = self::offerVisible($ctx, $object);
        $manageable = self::offerManageable($ctx, $object);
        $status = (string) ($object['status'] ?? '');
        $linked = !empty($object['linked']);
        foreach ($operations as $op) {
            $out[$op] = match ($op) {
                'read' => $view && $visible,
                'create' => $manage,
                'manage' => $manage && $manageable,
                'update' => $manage && $manageable && $linked && in_array($status, ['draft', 'changes_requested'], true),
                'delete' => $manage && $manageable && $linked && $status !== 'pending_approval'
                    && ($approver || in_array($status, ['draft', 'changes_requested'], true)),
                'submit' => $manage && $manageable && $linked && in_array($status, ['draft', 'changes_requested'], true),
                'approve', 'request_changes' => $manage && $approver && $visible && $linked && $status === 'pending_approval',
                'send' => $manage && ($manageable || $approver) && $status === 'prepared',
                'mark_accepted' => $manage && ($manageable || $approver) && $status === 'sent',
                'mark_declined' => $manage && ($manageable || $approver) && in_array($status, ['prepared', 'sent'], true),
                'supersede' => $manage && (
                    ($approver && in_array($status, ['draft', 'prepared', 'sent', 'accepted', 'declined'], true))
                    || ($manageable && in_array($status, ['prepared', 'sent', 'accepted', 'declined'], true))
                ),
                default => $manage && $manageable,
            };
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function ownershipAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $view = $ctx->can('app:sale_sail:view');
        $manage = $ctx->can('app:sale_sail:manage');
        $visible = self::ownershipVisible($ctx, $object);
        foreach ($operations as $op) {
            $out[$op] = $op === 'read' ? ($view && $visible) : ($op === 'create' ? $manage : ($manage && $visible));
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function activityAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $view = $ctx->can('app:sale_sail:view');
        $manage = $ctx->can('app:sale_sail:manage');
        $visible = self::activityVisible($ctx, $object);
        $manageable = self::activityManageable($ctx, $object);
        foreach ($operations as $op) {
            $out[$op] = match ($op) {
                'read' => $view && $visible,
                'create' => $manage,
                default => $manage && $manageable,
            };
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function campaignAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $view = $ctx->can('app:sale_sail:view');
        $manage = $ctx->can('app:sale_sail:manage');
        foreach ($operations as $op) {
            $out[$op] = $op === 'read' ? $view : $manage;
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function mailThreadAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $mailView = $ctx->can('app:sale_sail:view') || $ctx->can('app:sale_sail:mail.use')
            || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $mailUse = $ctx->can('app:sale_sail:mail.use') || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $visible = self::threadVisible($ctx, $object);
        $manageable = self::threadManageable($ctx, $object);
        foreach ($operations as $op) {
            $out[$op] = $op === 'read' ? ($mailView && $visible) : ($mailUse && $manageable);
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function mailMessageAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        $mailView = $ctx->can('app:sale_sail:view') || $ctx->can('app:sale_sail:mail.use')
            || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $mailUse = $ctx->can('app:sale_sail:mail.use') || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $visible = self::messageVisible($ctx, $object);
        $manageable = self::messageManageable($ctx, $object);
        $outbound = (string) ($object['direction'] ?? '') === 'outbound';
        $status = (string) ($object['status'] ?? '');
        foreach ($operations as $op) {
            $out[$op] = match ($op) {
                'read' => $mailView && $visible,
                'manage' => $mailUse && $manageable,
                'update', 'send' => $mailUse && $manageable && $outbound && $status === 'draft',
                'retry' => $mailUse && $manageable && $outbound && $status === 'failed',
                default => $mailUse && $manageable,
            };
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function mailAttachmentAccessMap($ctx, array $object, array $operations): array
    {
        $mailView = $ctx->can('app:sale_sail:view') || $ctx->can('app:sale_sail:mail.use')
            || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $allowed = $mailView && self::messageVisible($ctx, $object);
        return array_fill_keys($operations, $allowed);
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function mailSettingsAccessMap($ctx, array $object, array $operations): array
    {
        $mailView = $ctx->can('app:sale_sail:view') || $ctx->can('app:sale_sail:mail.use')
            || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $mailUse = $ctx->can('app:sale_sail:mail.use') || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage');
        $mailManage = $ctx->can('core:admin.tenant') || $ctx->can('app:sale_sail:mail.manage');
        $out = [];
        foreach ($operations as $op) {
            $out[$op] = match ($op) {
                'read' => $mailView,
                'manage' => $mailManage,
                default => $mailUse,
            };
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function reportAccessMap($ctx, array $object, array $operations): array
    {
        $allowed = $ctx->can('app:sale_sail:reports.view') && $ctx->can('app:sale_sail:view');
        return array_fill_keys($operations, $allowed);
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function queueAccessMap($ctx, array $object, array $operations): array
    {
        $out = [];
        foreach ($operations as $op) {
            $out[$op] = $op === 'read' ? $ctx->can('app:sale_sail:view') : $ctx->can('app:sale_sail:manage');
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function agentAccessMap($ctx, array $object, array $operations): array
    {
        $agent = $ctx->can('app:sale_sail:mail.agent') || $ctx->can('core:mail.agent');
        $inbound = self::inboundAllowed($ctx);
        $out = [];
        foreach ($operations as $op) {
            $out[$op] = in_array($op, ['inbound', 'inbound_policy'], true)
                ? ($inbound || $ctx->can('app:sale_sail:mail.manage'))
                : $agent;
        }
        return $out;
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function inboundAccessMap($ctx, array $object, array $operations): array
    {
        return array_fill_keys($operations, self::inboundAllowed($ctx));
    }

    /** @param array<string,mixed> $object @param string[] $operations @return array<string,bool> */
    private static function workspaceAccessMap($ctx, array $object, array $operations): array
    {
        $view = $ctx->can('app:sale_sail:view');
        $manage = $ctx->can('app:sale_sail:manage');
        $mailUse = $ctx->can('app:sale_sail:mail.use') || $manage || $ctx->can('app:sale_sail:mail.manage');
        $out = [];
        foreach ($operations as $op) {
            $out[$op] = match ($op) {
                'read' => $view,
                'create', 'manage', 'update', 'delete' => $manage,
                'transfer' => $ctx->can('app:sale_sail:transfer'),
                'reports_read' => $ctx->can('app:sale_sail:reports.view'),
                'view_all' => $ctx->can('app:sale_sail:viewAll'),
                'assign' => $ctx->can('app:sale_sail:assign'),
                'approve' => $ctx->can('app:sale_sail:offers.approve'),
                'mail_use' => $mailUse,
                'mail_manage' => $ctx->can('core:admin.tenant') || $ctx->can('app:sale_sail:mail.manage'),
                'inbound' => self::inboundAllowed($ctx),
                default => $view,
            };
        }
        return $out;
    }

    private static function inboundAllowed($ctx): bool
    {
        return $ctx->can('app:sale_sail:inbound.receive') || $ctx->can('app:sale_sail:mail.agent') || $ctx->can('core:mail.agent');
    }
}
