<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Services\TeamHierarchyService;

/**
 * Governance context provider: governance staff/responder/board/auditor/
 * privacy flags, active assessment/finding/obligation/dossier/audit/privacy
 * fields and team ownership relations.
 */
final class GovernanceContextProvider implements ContextProviderInterface
{
    public function __construct(private readonly ?TeamHierarchyService $teams = null)
    {
    }

    public function id(): string { return 'app:governance:context.governance'; }
    public function appId(): string { return 'governance'; }

    public function attributes(): array
    {
        return [
            'app:governance:attr.actor.team_ids',
            'app:governance:attr.actor.member_teams',
            'app:governance:attr.actor.manager_teams',
            'app:governance:attr.actor.governance_roles',
            'app:governance:attr.actor.is_governance_staff',
            'app:governance:attr.actor.is_responder',
            'app:governance:attr.actor.is_reviewer',
            'app:governance:attr.actor.is_board',
            'app:governance:attr.actor.is_auditor',
            'app:governance:attr.actor.is_privacy_officer',
            'app:governance:attr.workspace.type',
            'app:governance:attr.workspace.id',
            'app:governance:attr.assessment.id',
            'app:governance:attr.assessment.status',
            'app:governance:attr.assessment.template_type',
            'app:governance:attr.assessment.requires_board_approval',
            'app:governance:attr.assessment.editable',
            'app:governance:attr.finding.id',
            'app:governance:attr.finding.status',
            'app:governance:attr.finding.severity',
            'app:governance:attr.finding.board_review',
            'app:governance:attr.obligation.id',
            'app:governance:attr.obligation.evidence_owner_id',
            'app:governance:attr.obligation.active',
            'app:governance:attr.dossier.id',
            'app:governance:attr.dossier.owner_id',
            'app:governance:attr.dossier.exists',
            'app:governance:attr.audit.available',
            'app:governance:attr.privacy.id',
            'app:governance:attr.privacy.active',
        ];
    }

    public function relations(): array
    {
        return [
            'app:governance:rel.manager_teams',
            'app:governance:rel.member_teams',
            'app:governance:rel.governance_owner_teams',
            'app:governance:rel.governance_shared_teams',
        ];
    }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $raw = is_array($request->object) ? $request->object : [];
        $input = is_array($request->input) ? $request->input : [];
        $query = is_array($request->query) ? $request->query : [];
        $context = is_array($request->context) ? $request->context : [];
        $sources = [$raw, $input, $query, $context];
        $string = static function (array $keys) use ($sources, $request): string {
            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    $value = $source[$key] ?? null;
                    if (is_scalar($value) && trim((string) $value) !== '') {
                        return trim((string) $value);
                    }
                }
            }
            if ($request->objectId !== null && trim($request->objectId) !== '' && in_array('id', $keys, true)) {
                return trim($request->objectId);
            }
            foreach ($keys as $key) {
                if ($key === 'id' && $request->objectId !== null && trim($request->objectId) !== '') {
                    return trim($request->objectId);
                }
            }
            return '';
        };
        $boolean = static function (array $keys, ?bool $default = null) use ($sources): ?bool {
            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    if (array_key_exists($key, $source)) {
                        $value = $source[$key];
                        if (is_bool($value)) {
                            return $value;
                        }
                        if (is_scalar($value)) {
                            return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
                        }
                    }
                }
            }
            return $default;
        };

        $tc = $this->teams?->contextFor($ctx, $request->activeTeamId);
        $teamIds = array_values(array_map('strval', $tc?->teamIds ?? []));
        $memberTeams = array_values(array_map('strval', $tc?->memberTeamIds ?? []));
        $managerTeams = array_values(array_map('strval', $tc?->managedTeamIds ?? []));

        $governanceRoles = [];
        foreach (($ctx->user?->roles ?? []) as $role) {
            if (is_string($role) && str_starts_with($role, 'app:governance:')) {
                $governanceRoles[] = $role;
            }
        }
        $isStaff = $ctx->canAny(['app:governance:view', 'app:governance:manage', 'app:governance:review', 'app:governance:approve', 'app:governance:risk.manage', 'app:governance:audit']);
        $isResponder = $ctx->canAny(['app:governance:respond', 'app:governance:respond.assigned']);
        $isReviewer = $ctx->can('app:governance:review');
        $isBoard = $ctx->can('app:governance:approve');
        $isAuditor = $ctx->can('app:governance:audit');
        $isPrivacy = $ctx->can('app:governance:privacy.manage');

        $objectType = (string) ($request->objectType ?? '');
        $assessmentId = $string(['assessmentId', 'assessment_id']);
        if ($assessmentId === '' && in_array($objectType, ['app:governance:assessment', 'assessment'], true)) {
            $assessmentId = (string) ($request->objectId ?? '');
        }
        if ($assessmentId === '' && ($request->workspaceType ?? '') === 'assessment') {
            $assessmentId = (string) ($request->workspaceId ?? '');
        }
        $assessmentStatus = $string(['assessmentStatus', 'status']);
        $templateType = $string(['templateType', 'template_type', 'type']);
        $requiresBoard = $boolean(['requiresBoardApproval', 'requires_board_approval'], false) ?? false;
        $editableDefault = $assessmentId !== '' && !in_array($assessmentStatus, ['approved', 'rejected', 'expired', 'withdrawn', 'submitted', 'in_review'], true);
        $assessmentEditable = $boolean(['assessmentEditable', 'editable', 'canEdit'], $editableDefault) ?? false;

        $findingId = $string(['findingId', 'finding_id']);
        if ($findingId === '' && $objectType === 'app:governance:finding') {
            $findingId = (string) ($request->objectId ?? '');
        }
        $findingStatus = $string(['findingStatus', 'status']);
        $severity = $string(['severity', 'findingSeverity']);
        $boardReview = $boolean(['boardReview', 'board_review'], in_array($findingStatus, ['pending_board_approval', 'accepted'], true) || $requiresBoard) ?? false;

        $obligationId = $string(['obligationId', 'obligation_id']);
        if ($obligationId === '' && $objectType === 'app:governance:obligation') {
            $obligationId = (string) ($request->objectId ?? '');
        }
        $evidenceOwnerId = $string(['evidenceOwnerId', 'evidence_owner_id']);
        $obligationActive = $boolean(['obligationActive', 'active'], $obligationId !== '') ?? ($obligationId !== '');

        $dossierId = $string(['dossierId', 'dossier_id', 'serviceId', 'service_id']);
        if ($dossierId === '' && $objectType === 'app:governance:service_dossier') {
            $dossierId = (string) ($request->objectId ?? '');
        }
        if ($dossierId === '' && in_array($request->workspaceType, ['service', 'dossier', 'service_dossier'], true)) {
            $dossierId = (string) ($request->workspaceId ?? '');
        }
        $dossierOwnerId = $string(['dossierOwnerId', 'ownerId', 'owner_id']);
        $dossierExists = $boolean(['dossierExists', 'exists'], $dossierId !== '') ?? ($dossierId !== '');

        $privacyId = $string(['privacyRequestId', 'requestId', 'privacy_id', 'id']);
        if ($privacyId === '' && $objectType === 'app:governance:privacy_request') {
            $privacyId = (string) ($request->objectId ?? '');
        }
        $privacyStatus = $string(['privacyStatus', 'status']);
        $privacyActive = $boolean(['privacyActive', 'active'], $privacyId !== '' && !in_array($privacyStatus, ['completed', 'rejected', 'withdrawn'], true)) ?? false;

        $attributes = [
            'app:governance:attr.actor.team_ids' => $teamIds,
            'app:governance:attr.actor.member_teams' => $memberTeams,
            'app:governance:attr.actor.manager_teams' => $managerTeams,
            'app:governance:attr.actor.governance_roles' => $governanceRoles,
            'app:governance:attr.actor.is_governance_staff' => $isStaff,
            'app:governance:attr.actor.is_responder' => $isResponder,
            'app:governance:attr.actor.is_reviewer' => $isReviewer,
            'app:governance:attr.actor.is_board' => $isBoard,
            'app:governance:attr.actor.is_auditor' => $isAuditor,
            'app:governance:attr.actor.is_privacy_officer' => $isPrivacy,
            'app:governance:attr.assessment.requires_board_approval' => $requiresBoard,
            'app:governance:attr.assessment.editable' => $assessmentEditable,
            'app:governance:attr.finding.board_review' => $boardReview,
            'app:governance:attr.obligation.active' => $obligationActive,
            'app:governance:attr.dossier.exists' => $dossierExists,
            'app:governance:attr.audit.available' => $isStaff || $isAuditor || in_array($objectType, ['app:governance:audit_ledger', 'governance_audit_ledger'], true),
            'app:governance:attr.privacy.active' => $privacyActive,
        ];
        if ($assessmentId !== '') $attributes['app:governance:attr.assessment.id'] = $assessmentId;
        if ($assessmentStatus !== '') $attributes['app:governance:attr.assessment.status'] = $assessmentStatus;
        if ($templateType !== '') $attributes['app:governance:attr.assessment.template_type'] = $templateType;
        if ($findingId !== '') $attributes['app:governance:attr.finding.id'] = $findingId;
        if ($findingStatus !== '') $attributes['app:governance:attr.finding.status'] = $findingStatus;
        if ($severity !== '') $attributes['app:governance:attr.finding.severity'] = $severity;
        if ($obligationId !== '') $attributes['app:governance:attr.obligation.id'] = $obligationId;
        if ($evidenceOwnerId !== '') $attributes['app:governance:attr.obligation.evidence_owner_id'] = $evidenceOwnerId;
        if ($dossierId !== '') $attributes['app:governance:attr.dossier.id'] = $dossierId;
        if ($dossierOwnerId !== '') $attributes['app:governance:attr.dossier.owner_id'] = $dossierOwnerId;
        if ($privacyId !== '') $attributes['app:governance:attr.privacy.id'] = $privacyId;

        $workspaceType = $request->workspaceType ?? ($request->context['workspaceType'] ?? null);
        $workspaceId = $request->workspaceId ?? ($request->context['workspaceId'] ?? null);
        if (is_string($workspaceType) && trim($workspaceType) !== '') {
            $attributes['app:governance:attr.workspace.type'] = trim($workspaceType);
        }
        if (is_string($workspaceId) && trim($workspaceId) !== '') {
            $attributes['app:governance:attr.workspace.id'] = trim($workspaceId);
        }

        $ownerTeams = [];
        $sharedTeams = [];
        foreach ([['ownerTeamId', 'teamId'], ['teamIds', 'ownerTeamIds']] as $keys) {
            foreach ($sources as $source) {
                foreach ($keys as $key) {
                    if (!isset($source[$key])) continue;
                    $value = $source[$key];
                    foreach ((is_array($value) ? $value : [$value]) as $candidate) {
                        if (is_scalar($candidate) && trim((string) $candidate) !== '') $ownerTeams[] = trim((string) $candidate);
                    }
                }
            }
        }
        foreach ($sources as $source) {
            foreach (($source['sharedWith'] ?? []) as $entry) {
                if (is_array($entry) && isset($entry['teamId']) && is_scalar($entry['teamId']) && trim((string) $entry['teamId']) !== '') {
                    $sharedTeams[] = trim((string) $entry['teamId']);
                } elseif (is_scalar($entry) && trim((string) $entry) !== '') {
                    $sharedTeams[] = trim((string) $entry);
                }
            }
        }

        return [
            'attributes' => $attributes,
            'relations' => [
                'app:governance:rel.manager_teams' => $managerTeams,
                'app:governance:rel.member_teams' => $memberTeams,
                'app:governance:rel.governance_owner_teams' => array_values(array_unique($ownerTeams)),
                'app:governance:rel.governance_shared_teams' => array_values(array_unique($sharedTeams)),
            ],
        ];
    }
}
