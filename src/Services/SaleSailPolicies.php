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
            'teamId' => $lead->teamId,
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
            'teamId' => $opportunity->teamId,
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
    /** @param string[] $ownerIds @param string[] $teamIds */
    public static function ownershipObject(string $id, string $tenantId, bool $linked, array $ownerIds, array $teamIds = [], array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'tenantId' => $tenantId,
            'linked' => $linked,
            'ownerIds' => array_values($ownerIds),
            'teamIds' => array_values(array_filter($teamIds, static fn ($id): bool => is_string($id) && $id !== '')),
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
            'teamId' => $thread->teamId,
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

    public static function teamScopedManager($ctx, mixed $teamId, string $permission = 'app:sale_sail:manage'): bool
    {
        if (!is_string($teamId) || $teamId === '' || $ctx->user === null) {
            return false;
        }
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType !== 'team' || $assignment->scopeId !== $teamId) {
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

    public static function teamAllowsRead($ctx, mixed $teamId): bool
    {
        if (!is_string($teamId) || $teamId === '') {
            return false;
        }
        if (self::canViewAllTenant($ctx)) {
            return true;
        }
        return $ctx->isTeamMember($teamId) || self::teamScopedManager($ctx, $teamId);
    }

    public static function teamAllowsManage($ctx, mixed $teamId, string $permission = 'app:sale_sail:manage'): bool
    {
        if (!is_string($teamId) || $teamId === '') {
            return false;
        }
        if (self::canViewAllTenant($ctx) && ($ctx->can($permission) || $ctx->can('app:sale_sail:manage'))) {
            return true;
        }
        return self::teamScopedManager($ctx, $teamId, $permission);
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
        return self::teamAllowsRead($ctx, $object['teamId'] ?? null);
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
        return self::teamAllowsManage($ctx, $object['teamId'] ?? null);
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
        foreach (($object['teamIds'] ?? []) as $teamId) {
            if (self::teamAllowsRead($ctx, $teamId)) {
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
        foreach (($object['teamIds'] ?? []) as $teamId) {
            if (self::teamAllowsRead($ctx, $teamId)) {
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
        foreach (($object['teamIds'] ?? []) as $teamId) {
            if (self::teamAllowsManage($ctx, $teamId)) {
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
        $teamId = $object['teamId'] ?? $object['leadTeamId'] ?? $object['opportunityTeamId'] ?? null;
        $mode = (string) ($object['sharingMode'] ?? 'owner_only');
        if ($mode === 'tenant_view_all') {
            return true;
        }
        // Managers and team-scoped managers keep explicit oversight in every mode.
        if (self::teamAllowsManage($ctx, $teamId, 'app:sale_sail:mail.manage')
            || self::teamAllowsManage($ctx, $teamId, 'app:sale_sail:manage')) {
            return true;
        }
        if ($ownerId === null || $ownerId === $ctx->user->id) {
            return true;
        }
        if ($mode === 'team_shared') {
            return self::teamAllowsRead($ctx, $teamId);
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
        $teamId = $object['teamId'] ?? $object['leadTeamId'] ?? $object['opportunityTeamId'] ?? null;
        return self::teamAllowsManage($ctx, $teamId, 'app:sale_sail:manage')
            || self::teamAllowsManage($ctx, $teamId, 'app:sale_sail:mail.manage');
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
            $teamId = $thread['teamId'] ?? $thread['leadTeamId'] ?? $thread['opportunityTeamId'] ?? null;
            return self::teamAllowsManage($ctx, $teamId, 'app:sale_sail:manage')
                || self::teamAllowsManage($ctx, $teamId, 'app:sale_sail:mail.manage');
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
        if ($leadId !== null && !empty($object['leadExists']) && self::recordVisible($ctx, ['ownerId' => $object['leadOwnerId'] ?? null, 'teamId' => $object['leadTeamId'] ?? null])) {
            return true;
        }
        if ($opportunityId !== null && !empty($object['opportunityExists']) && self::recordVisible($ctx, ['ownerId' => $object['opportunityOwnerId'] ?? null, 'teamId' => $object['opportunityTeamId'] ?? null])) {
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
        if (!empty($object['leadExists']) && self::recordManageable($ctx, ['ownerId' => $object['leadOwnerId'] ?? null, 'teamId' => $object['leadTeamId'] ?? null])) {
            return true;
        }
        if (!empty($object['opportunityExists']) && self::recordManageable($ctx, ['ownerId' => $object['opportunityOwnerId'] ?? null, 'teamId' => $object['opportunityTeamId'] ?? null])) {
            return true;
        }
        return false;
    }

    /** @return array<string, mixed> */
    public static function policy(): array
    {
        $cap = static fn (array $permissions): array => [
            'permissions' => array_values(array_unique($permissions)),
            'capabilityOnly' => true,
        ];
        $denyUnless = static fn (callable $check): callable => static function ($ctx, $obj) use ($check) {
            if (!is_array($obj)) {
                return false;
            }
            return $check($ctx, $obj) ? null : false;
        };
        $recordRead = $denyUnless(static fn ($ctx, array $obj): bool => self::recordVisible($ctx, $obj));
        $recordManage = $denyUnless(static fn ($ctx, array $obj): bool => self::recordManageable($ctx, $obj));
        $ownershipRead = $denyUnless(static fn ($ctx, array $obj): bool => self::ownershipVisible($ctx, $obj));
        $ownershipManage = $denyUnless(static fn ($ctx, array $obj): bool => self::ownershipVisible($ctx, $obj));
        $offerRead = $denyUnless(static fn ($ctx, array $obj): bool => self::offerVisible($ctx, $obj));
        $offerManage = $denyUnless(static fn ($ctx, array $obj): bool => self::offerManageable($ctx, $obj));
        $threadRead = $denyUnless(static fn ($ctx, array $obj): bool => self::threadVisible($ctx, $obj));
        $threadManage = $denyUnless(static fn ($ctx, array $obj): bool => self::threadManageable($ctx, $obj));
        $messageRead = $denyUnless(static fn ($ctx, array $obj): bool => self::messageVisible($ctx, $obj));
        $messageManage = $denyUnless(static fn ($ctx, array $obj): bool => self::messageManageable($ctx, $obj));
        $activityRead = $denyUnless(static fn ($ctx, array $obj): bool => self::activityVisible($ctx, $obj));
        $activityManage = $denyUnless(static fn ($ctx, array $obj): bool => self::activityManageable($ctx, $obj));
        $view = ['app:sale_sail:view'];
        $manage = ['app:sale_sail:manage'];
        $mailView = ['app:sale_sail:view', 'app:sale_sail:mail.use', 'app:sale_sail:manage', 'app:sale_sail:mail.manage'];
        $mailUse = ['app:sale_sail:mail.use', 'app:sale_sail:manage', 'app:sale_sail:mail.manage'];
        $mailManage = ['core:admin.tenant', 'app:sale_sail:mail.manage'];
        $agent = ['app:sale_sail:mail.agent', 'core:mail.agent'];
        $inbound = ['app:sale_sail:inbound.receive', 'app:sale_sail:mail.agent', 'core:mail.agent'];

        $leadOps = [];
        foreach (self::LEAD_OPERATIONS as $operation) {
            $leadOps[$operation] = match ($operation) {
                'read' => $cap($view),
                'checklist' => $cap($manage),
                'update', 'delete' => $cap($manage),
                'claim', 'assign', 'transfer' => $cap($manage),
                default => $cap($manage),
            };
        }
        $recordOps = [];
        foreach (self::RECORD_OPERATIONS as $operation) {
            $recordOps[$operation] = $operation === 'read' ? $cap($view) : $cap($manage);
        }
        $offerOps = [];
        foreach (self::OFFER_OPERATIONS as $operation) {
            $offerOps[$operation] = match ($operation) {
                'read' => $cap($view),
                'create' => $cap($manage),
                'approve', 'request_changes' => $cap($manage),
                default => $cap($manage),
            };
        }
        $activityOps = [];
        foreach (self::ACTIVITY_OPERATIONS as $operation) {
            $activityOps[$operation] = $operation === 'read' ? $cap($view) : $cap($manage);
        }
        $threadOps = [];
        foreach (self::MAIL_THREAD_OPERATIONS as $operation) {
            $threadOps[$operation] = match ($operation) {
                'read' => $cap($mailView),
                default => $cap($mailUse),
            };
        }
        $messageOps = [];
        foreach (self::MAIL_MESSAGE_OPERATIONS as $operation) {
            $messageOps[$operation] = $operation === 'read' ? $cap($mailView) : $cap($mailUse);
        }
        $attachmentOps = [];
        foreach (self::MAIL_ATTACHMENT_OPERATIONS as $operation) {
            $attachmentOps[$operation] = $cap($mailView);
        }
        $settingsOps = [];
        foreach (self::MAIL_SETTINGS_OPERATIONS as $operation) {
            $settingsOps[$operation] = match ($operation) {
                'read' => $cap($mailView),
                'manage' => $cap($mailManage),
                default => $cap($mailUse),
            };
        }
        $agentOps = [];
        foreach (self::AGENT_OPERATIONS as $operation) {
            $agentOps[$operation] = in_array($operation, ['inbound'], true)
                ? $cap(array_merge($inbound, ['app:sale_sail:mail.manage']))
                : (in_array($operation, ['inbound_policy'], true)
                    ? $cap(array_merge($inbound, ['app:sale_sail:mail.manage']))
                    : $cap($agent));
        }

        $constraintsForLead = [
            ['operations' => ['read'], 'check' => $recordRead],
            ['operations' => ['checklist', 'update', 'manage', 'delete'], 'check' => $recordManage],
            ['operations' => ['claim'], 'check' => static function ($ctx, $obj) {
                return is_array($obj) && array_key_exists('ownerId', $obj) && ($obj['ownerId'] ?? null) === null ? null : false;
            }],
            ['operations' => ['assign'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj)) {
                    return false;
                }
                if ($ctx->can('app:sale_sail:assign')) {
                    return null;
                }
                return ($obj['ownerId'] ?? null) !== null && ($obj['ownerId'] ?? null) === $ctx->user->id ? null : false;
            }],
            ['operations' => ['transfer'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !$ctx->can('app:sale_sail:transfer')) {
                    return false;
                }
                return self::recordManageable($ctx, $obj) ? null : false;
            }],
        ];
        $constraintsOffer = [
            ['operations' => ['read'], 'check' => $offerRead],
            ['operations' => ['manage'], 'check' => $offerManage],
            ['operations' => ['update'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !self::offerManageable($ctx, $obj)) {
                    return false;
                }
                return in_array((string) ($obj['status'] ?? ''), ['draft', 'changes_requested'], true) ? null : false;
            }],
            ['operations' => ['delete'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !self::offerManageable($ctx, $obj)) {
                    return false;
                }
                $status = (string) ($obj['status'] ?? '');
                if ($status === 'pending_approval') {
                    return false;
                }
                return (!$ctx->can('app:sale_sail:offers.approve') && !in_array($status, ['draft', 'changes_requested'], true)) ? false : null;
            }],
            ['operations' => ['submit'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !self::offerManageable($ctx, $obj)) {
                    return false;
                }
                return in_array((string) ($obj['status'] ?? ''), ['draft', 'changes_requested'], true) ? null : false;
            }],
            ['operations' => ['approve', 'request_changes'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !$ctx->can('app:sale_sail:offers.approve')) {
                    return false;
                }
                if (!self::offerVisible($ctx, $obj)) {
                    return false;
                }
                return (string) ($obj['status'] ?? '') === 'pending_approval' ? null : false;
            }],
            ['operations' => ['send'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !(self::offerManageable($ctx, $obj) || $ctx->can('app:sale_sail:offers.approve'))) {
                    return false;
                }
                return (string) ($obj['status'] ?? '') === 'prepared' ? null : false;
            }],
            ['operations' => ['mark_accepted'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !(self::offerManageable($ctx, $obj) || $ctx->can('app:sale_sail:offers.approve'))) {
                    return false;
                }
                return (string) ($obj['status'] ?? '') === 'sent' ? null : false;
            }],
            ['operations' => ['mark_declined'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !(self::offerManageable($ctx, $obj) || $ctx->can('app:sale_sail:offers.approve'))) {
                    return false;
                }
                return in_array((string) ($obj['status'] ?? ''), ['prepared', 'sent'], true) ? null : false;
            }],
            ['operations' => ['supersede'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj)) {
                    return false;
                }
                $manageable = self::offerManageable($ctx, $obj);
                $approver = $ctx->can('app:sale_sail:offers.approve');
                $status = (string) ($obj['status'] ?? '');
                if ($approver && in_array($status, ['draft', 'prepared', 'sent', 'accepted', 'declined'], true)) {
                    return null;
                }
                if ($manageable && in_array($status, ['prepared', 'sent', 'accepted', 'declined'], true)) {
                    return null;
                }
                return false;
            }],
        ];
        $constraintsThread = [
            ['operations' => ['read'], 'check' => $threadRead],
            ['operations' => ['compose', 'manage'], 'check' => $threadManage],
        ];
        $constraintsMessage = [
            ['operations' => ['read'], 'check' => $messageRead],
            ['operations' => ['manage'], 'check' => $messageManage],
            ['operations' => ['update', 'send'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !self::messageManageable($ctx, $obj)) {
                    return false;
                }
                return (string) ($obj['direction'] ?? '') === 'outbound' && (string) ($obj['status'] ?? '') === 'draft' ? null : false;
            }],
            ['operations' => ['retry'], 'check' => static function ($ctx, $obj) {
                if (!is_array($obj) || !self::messageManageable($ctx, $obj)) {
                    return false;
                }
                return (string) ($obj['direction'] ?? '') === 'outbound' && (string) ($obj['status'] ?? '') === 'failed' ? null : false;
            }],
        ];
        $constraintsActivity = [
            ['operations' => ['read'], 'check' => $activityRead],
            ['operations' => ['update', 'complete', 'delete', 'manage'], 'check' => $activityManage],
        ];
        $noOwnership = static fn ($ctx, $obj) => is_array($obj) ? null : false;

        $objectTypes = [
            'sale_sail_lead' => [
                'label' => 'Sale Sail lead',
                'allowMasterOverride' => true,
                'operations' => $leadOps,
                'constraints' => $constraintsForLead,
            ],
            'sale_sail_opportunity' => [
                'label' => 'Sale Sail opportunity',
                'allowMasterOverride' => true,
                'operations' => $leadOps,
                'constraints' => $constraintsForLead,
            ],
            'sale_sail_offer' => [
                'label' => 'Sale Sail price offer',
                'allowMasterOverride' => true,
                'operations' => $offerOps,
                'constraints' => $constraintsOffer,
            ],
            'sale_sail_company' => [
                'label' => 'Sale Sail company',
                'allowMasterOverride' => true,
                'operations' => $recordOps,
                'constraints' => [
                    ['operations' => ['read', 'update', 'delete', 'manage'], 'check' => $ownershipRead],
                ],
            ],
            'sale_sail_contact' => [
                'label' => 'Sale Sail contact',
                'allowMasterOverride' => true,
                'operations' => $recordOps,
                'constraints' => [
                    ['operations' => ['read', 'update', 'delete', 'manage'], 'check' => $ownershipRead],
                ],
            ],
            'sale_sail_activity' => [
                'label' => 'Sale Sail activity',
                'allowMasterOverride' => true,
                'operations' => $activityOps,
                'constraints' => $constraintsActivity,
            ],
            'sale_sail_campaign' => [
                'label' => 'Sale Sail campaign',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap($view),
                    'create' => $cap($manage),
                    'manage' => $cap($manage),
                    'update' => $cap($manage),
                    'delete' => $cap($manage),
                ],
            ],
            'sale_sail_mail_thread' => [
                'label' => 'Sale Sail mail thread',
                'allowMasterOverride' => true,
                'operations' => $threadOps,
                'constraints' => $constraintsThread,
            ],
            'sale_sail_mail_message' => [
                'label' => 'Sale Sail mail message',
                'allowMasterOverride' => true,
                'operations' => $messageOps,
                'constraints' => $constraintsMessage,
            ],
            'sale_sail_mail_attachment' => [
                'label' => 'Sale Sail mail attachment',
                'allowMasterOverride' => true,
                'operations' => $attachmentOps,
                'constraints' => [
                    ['operations' => ['read', 'download'], 'check' => $messageRead],
                ],
            ],
            'sale_sail_mail_settings' => [
                'label' => 'Sale Sail mail settings',
                'allowMasterOverride' => true,
                'operations' => $settingsOps,
            ],
            'sale_sail_report' => [
                'label' => 'Sale Sail report',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap(['app:sale_sail:reports.view']),
                    'export' => $cap(['app:sale_sail:reports.view']),
                ],
                'constraints' => [
                    ['operations' => ['read', 'export'], 'check' => static fn ($ctx, $obj) => $ctx->can('app:sale_sail:view') ? null : false],
                ],
            ],
            'sale_sail_cold_calling_queue' => [
                'label' => 'Sale Sail cold-calling queue',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap($view),
                    'manage' => $cap($manage),
                ],
            ],
            'sale_sail_onboarding_task' => [
                'label' => 'Sale Sail onboarding task',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap($view),
                    'manage' => $cap($manage),
                ],
            ],
            'sale_sail_mail_agent' => [
                'label' => 'Sale Sail mail agent gateway',
                'allowMasterOverride' => true,
                'operations' => $agentOps,
            ],
            'sale_sail_inbound' => [
                'label' => 'Sale Sail inbound message',
                'allowMasterOverride' => true,
                'operations' => [
                    'receive' => $cap($inbound),
                ],
            ],
            'sale_sail' => [
                'label' => 'Sale Sail workspace',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap($view),
                    'create' => $cap($manage),
                    'manage' => $cap($manage),
                    'update' => $cap($manage),
                    'delete' => $cap($manage),
                    'transfer' => $cap(['app:sale_sail:transfer']),
                    'reports_read' => $cap(['app:sale_sail:reports.view']),
                    'view_all' => $cap(['app:sale_sail:viewAll']),
                    'assign' => $cap(['app:sale_sail:assign']),
                    'approve' => $cap(['app:sale_sail:offers.approve']),
                    'mail_use' => $cap($mailUse),
                    'mail_manage' => $cap($mailManage),
                    'inbound' => $cap($inbound),
                ],
            ],
        ];
        // Compatibility aliases keep unprefixed domain names usable by new
        // policy consumers and tests without overriding existing core types.
        $aliases = [
            'lead' => 'sale_sail_lead',
            'opportunity' => 'sale_sail_opportunity',
            'offer' => 'sale_sail_offer',
            'company' => 'sale_sail_company',
            'contact' => 'sale_sail_contact',
            'activity' => 'sale_sail_activity',
            'campaign' => 'sale_sail_campaign',
            'mail_thread' => 'sale_sail_mail_thread',
            'mail_message' => 'sale_sail_mail_message',
            'mail_attachment' => 'sale_sail_mail_attachment',
            'cold_calling_queue' => 'sale_sail_cold_calling_queue',
            'onboarding_task' => 'sale_sail_onboarding_task',
        ];
        foreach ($aliases as $alias => $primary) {
            $objectTypes[$alias] = $objectTypes[$primary];
        }
        $roleGrants = [
            self::ROLE_REP => [
                'read', 'create', 'manage', 'update', 'delete', 'claim', 'assign', 'checklist',
            ],
            self::ROLE_MANAGER => array_values(array_unique(array_merge(
                self::LEAD_OPERATIONS,
                self::OFFER_OPERATIONS,
                self::RECORD_OPERATIONS,
                self::ACTIVITY_OPERATIONS,
                self::CAMPAIGN_OPERATIONS,
                self::COMPANY_OPERATIONS,
                self::CONTACT_OPERATIONS,
                self::MAIL_THREAD_OPERATIONS,
                self::MAIL_MESSAGE_OPERATIONS,
                self::MAIL_ATTACHMENT_OPERATIONS,
                self::MAIL_SETTINGS_OPERATIONS,
                self::REPORT_OPERATIONS,
                self::QUEUE_OPERATIONS,
                self::ONBOARDING_OPERATIONS,
            ))),
            self::ROLE_INBOUND => ['receive', 'inbound'],
            self::ROLE_MAIL_AGENT => self::AGENT_OPERATIONS,
        ];
        foreach ($objectTypes as $id => &$definition) {
            $ops = array_keys($definition['operations']);
            $grant = [];
            foreach ($roleGrants as $role => $roleOps) {
                if ($id === 'sale_sail_mail_agent') {
                    $allowed = $role === self::ROLE_MAIL_AGENT ? array_values(array_intersect($roleOps, $ops)) : [];
                } elseif ($id === 'sale_sail_inbound') {
                    $allowed = $role === self::ROLE_INBOUND ? ['receive'] : [];
                } elseif ($role === self::ROLE_MANAGER) {
                    $allowed = array_values(array_intersect($roleOps, $ops));
                } elseif ($role === self::ROLE_REP) {
                    if (in_array($id, ['sale_sail_report'], true)) {
                        $allowed = [];
                    } elseif ($id === 'sale_sail_mail_settings') {
                        $allowed = array_values(array_intersect(['read', 'send'], $ops));
                    } else {
                        $allowed = array_values(array_intersect($roleOps, $ops));
                    }
                } else {
                    $allowed = [];
                }
                if ($allowed !== []) {
                    $grant[$role] = $allowed;
                }
            }
            $definition['roleGrants'] = $grant;
        }
        unset($definition);

        return ['appId' => 'sale_sail', 'objectTypes' => $objectTypes];
    }
}
