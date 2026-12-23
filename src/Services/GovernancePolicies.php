<?php

declare(strict_types=1);

namespace TinyTickets\Services;

/**
 * Core authorization policy descriptors for Governance lifecycle, compliance,
 * privacy and audit/evidence operations. Role separation and object-linked
 * ownership rules live here; workflow/state transitions and evidence integrity
 * remain in the domain services.
 */
final class GovernancePolicies
{
    private const RISK_TEMPLATE_TYPES = ['risk_assessment', 'control_self_assessment', 'third_party'];

    private const LIFECYCLE_VIEW_PERMISSIONS = [
        'core:governance.view',
        'core:governance.manage',
        'core:governance.audit',
    ];

    private const COMPLIANCE_VIEW_PERMISSIONS = [
        'core:governance.view',
        'core:governance.manage',
        'core:governance.review',
        'core:governance.approve',
        'core:governance.risk.manage',
        'core:governance.audit',
    ];

    private const COMPLIANCE_RISK_EDITOR_PERMISSIONS = [
        'core:governance.manage',
        'core:governance.review',
        'core:governance.risk.manage',
    ];

    private const PRIVACY_MANAGE_PERMISSIONS = ['core:governance.privacy.manage'];

    /** @return array<string, mixed> */
    public static function lifecycleObject(string $tenantId, string $id = 'lifecycle'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function lifecyclePolicyObject(string $tenantId, string $objectType): array
    {
        return ['id' => $objectType, 'tenantId' => $tenantId, 'objectType' => $objectType];
    }

    /** @return array<string, mixed> */
    public static function lifecycleStageObject(string $tenantId, string $objectType, string $entryId): array
    {
        return ['id' => $entryId, 'tenantId' => $tenantId, 'objectType' => $objectType];
    }

    /** @return array<string, mixed> */
    public static function lifecycleHoldObject(array $hold): array
    {
        return [
            'id' => (string) ($hold['id'] ?? ''),
            'tenantId' => (string) ($hold['tenantId'] ?? ''),
            'objectType' => (string) ($hold['objectType'] ?? 'all'),
            'releasedAt' => $hold['releasedAt'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function lifecycleApprovalObject(array $approval): array
    {
        return [
            'id' => (string) ($approval['id'] ?? ''),
            'tenantId' => (string) ($approval['tenantId'] ?? ''),
            'status' => (string) ($approval['status'] ?? 'pending'),
            'requestedBy' => (string) ($approval['requestedBy'] ?? ''),
            'objectType' => (string) ($approval['objectType'] ?? ''),
            'stage' => (string) ($approval['stage'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    public static function assessmentObject(array $assessment, ?string $currentSubjectOwnerId = null): array
    {
        return [
            'id' => (string) ($assessment['id'] ?? ''),
            'tenantId' => (string) ($assessment['tenantId'] ?? ''),
            'status' => (string) ($assessment['status'] ?? 'draft'),
            'templateType' => (string) ($assessment['templateType'] ?? ''),
            'assignedToId' => $assessment['assignedToId'] ?? null,
            'ownerId' => $assessment['owner']['id'] ?? null,
            'subjectOwnerId' => $assessment['subject']['ownerId'] ?? null,
            'currentSubjectOwnerId' => $currentSubjectOwnerId,
            'requiresBoardApproval' => (bool) ($assessment['requiresBoardApproval'] ?? false),
            'submittedById' => $assessment['submittedById'] ?? null,
            'createdById' => $assessment['createdById'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function assessmentCreateObject(?string $templateType): array
    {
        return ['id' => 'new_assessment', 'templateType' => (string) ($templateType ?? '')];
    }

    /** @return array<string, mixed> */
    public static function findingObject(array $finding, bool $assessmentAccessible = false): array
    {
        return [
            'id' => (string) ($finding['id'] ?? ''),
            'tenantId' => (string) ($finding['tenantId'] ?? ''),
            'ownerId' => $finding['ownerId'] ?? null,
            'createdById' => $finding['createdById'] ?? null,
            'subjectOwnerId' => $finding['subject']['ownerId'] ?? null,
            'assessmentId' => $finding['assessmentId'] ?? null,
            'assessmentAccessible' => $assessmentAccessible,
        ];
    }

    /** @return array<string, mixed> */
    public static function findingCreateObject(string $assessmentId, bool $assessmentExists, bool $assessmentAccessible): array
    {
        return [
            'id' => 'new_finding',
            'assessmentId' => $assessmentId,
            'assessmentExists' => $assessmentExists,
            'assessmentAccessible' => $assessmentAccessible,
        ];
    }

    /** @return array<string, mixed> */
    public static function obligationObject(array $obligation): array
    {
        return [
            'id' => (string) ($obligation['id'] ?? ''),
            'tenantId' => (string) ($obligation['tenantId'] ?? ''),
            'evidenceOwnerId' => $obligation['evidenceOwnerId'] ?? null,
            'active' => (bool) ($obligation['active'] ?? true),
        ];
    }

    /** @return array<string, mixed> */
    public static function scheduleObject(array $schedule): array
    {
        return [
            'id' => (string) ($schedule['id'] ?? ''),
            'tenantId' => (string) ($schedule['tenantId'] ?? ''),
            'active' => (bool) ($schedule['active'] ?? true),
        ];
    }

    /** @return array<string, mixed> */
    public static function serviceDossierObject(string $tenantId, string $serviceId, ?string $ownerId): array
    {
        return ['id' => $serviceId, 'tenantId' => $tenantId, 'ownerId' => $ownerId];
    }

    /** @return array<string, mixed> */
    public static function evidenceObject(string $tenantId, string $manifestId, bool $assessmentAccessible = false): array
    {
        return [
            'id' => $manifestId,
            'tenantId' => $tenantId,
            'assessmentAccessible' => $assessmentAccessible,
        ];
    }

    /** @return array<string, mixed> */
    public static function auditLedgerObject(string $tenantId, string $id = 'ledger'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId];
    }

    /** @return array<string, mixed> */
    public static function privacyRequestObject(array $request): array
    {
        return [
            'id' => (string) ($request['id'] ?? ''),
            'tenantId' => (string) ($request['tenantId'] ?? ''),
            'type' => (string) ($request['type'] ?? ''),
            'status' => (string) ($request['status'] ?? 'submitted'),
            'verified' => ($request['verifiedAt'] ?? null) !== null,
            'restrictionAppliedAt' => $request['restrictionAppliedAt'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function privacyScopeObject(string $tenantId, string $id = 'privacy'): array
    {
        return ['id' => $id, 'tenantId' => $tenantId];
    }

    public static function isAssessmentRespondent($ctx, array $object): bool
    {
        $userId = (string) ($ctx->user->id ?? '');
        if ($userId === '') {
            return false;
        }
        foreach (['assignedToId', 'ownerId', 'currentSubjectOwnerId'] as $field) {
            if ((string) ($object[$field] ?? '') === $userId) {
                return true;
            }
        }
        return false;
    }

    public static function isSubjectOwner($ctx, array $object): bool
    {
        $userId = (string) ($ctx->user->id ?? '');
        if ($userId === '') {
            return false;
        }
        return (string) ($object['ownerId'] ?? '') === $userId
            || (string) ($object['currentSubjectOwnerId'] ?? '') === $userId;
    }

    public static function isOwnerField($ctx, array $object, string $field): bool
    {
        $userId = (string) ($ctx->user->id ?? '');
        return $userId !== '' && (string) ($object[$field] ?? '') === $userId;
    }

    public static function canViewCompliance($ctx): bool
    {
        return $ctx->canAny(self::COMPLIANCE_VIEW_PERMISSIONS);
    }

    public static function canManageCompliance($ctx): bool
    {
        return $ctx->can('core:governance.manage');
    }

    public static function canManageRiskCompliance($ctx): bool
    {
        return $ctx->canAny(['core:governance.manage', 'core:governance.risk.manage']);
    }

    public static function canRespondCompliance($ctx): bool
    {
        return $ctx->canAny(['core:governance.manage', 'core:governance.respond', 'core:governance.respond.assigned']);
    }

    public static function canReviewCompliance($ctx): bool
    {
        return $ctx->canAny(['core:governance.manage', 'core:governance.review']);
    }

    public static function canApproveCompliance($ctx): bool
    {
        return $ctx->can('core:governance.approve');
    }

    public static function canAuditCompliance($ctx): bool
    {
        return $ctx->canAny(self::COMPLIANCE_VIEW_PERMISSIONS);
    }

    public static function canViewLifecycle($ctx): bool
    {
        return $ctx->canAny(self::LIFECYCLE_VIEW_PERMISSIONS);
    }

    public static function canManageLifecycle($ctx): bool
    {
        return $ctx->can('core:governance.manage');
    }

    public static function canApproveLifecycle($ctx): bool
    {
        return $ctx->canAny(['core:governance.manage', 'core:governance.approve']);
    }

    public static function canManagePrivacy($ctx): bool
    {
        return $ctx->canAny(self::PRIVACY_MANAGE_PERMISSIONS);
    }

    /** @return array<string, mixed> */
    public static function policy(): array
    {
        $cap = static fn (array $permissions, bool $skipTokenCheck = false): array => [
            'permissions' => array_values(array_unique($permissions)),
            'capabilityOnly' => true,
            'skipTokenCheck' => $skipTokenCheck,
        ];
        $free = ['permissions' => [], 'capabilityOnly' => true, 'skipTokenCheck' => true];
        $lifecycleView = $cap(self::LIFECYCLE_VIEW_PERMISSIONS);
        $lifecycleManage = $cap(['core:governance.manage']);
        $lifecycleApprove = $cap(['core:governance.manage', 'core:governance.approve']);
        $complianceView = $cap(self::COMPLIANCE_VIEW_PERMISSIONS);
        $complianceManage = $cap(['core:governance.manage']);
        $complianceManageRisk = $cap(['core:governance.manage', 'core:governance.risk.manage']);
        $complianceRespond = $cap(['core:governance.manage', 'core:governance.respond', 'core:governance.respond.assigned']);
        $complianceReview = $cap(['core:governance.manage', 'core:governance.review']);
        $complianceApprove = $cap(['core:governance.approve']);
        $riskEditors = $cap(self::COMPLIANCE_RISK_EDITOR_PERMISSIONS, true);
        $privacyManage = $cap(self::PRIVACY_MANAGE_PERMISSIONS);

        $lifecycleApprovalDecide = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return null;
            }
            if (($obj['status'] ?? 'pending') !== 'pending') {
                return false;
            }
            if ((string) ($obj['requestedBy'] ?? '') !== '' && (string) ($obj['requestedBy'] ?? '') === (string) ($ctx->user->id ?? '')) {
                return false;
            }
            return null;
        };

        $assessmentRead = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canViewCompliance($ctx)) {
                return null;
            }
            return self::isAssessmentRespondent($ctx, $obj) ? true : false;
        };
        $assessmentEditable = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canManageCompliance($ctx)) {
                return null;
            }
            if (self::canManageRiskCompliance($ctx) && in_array((string) ($obj['templateType'] ?? ''), self::RISK_TEMPLATE_TYPES, true)) {
                return null;
            }
            return self::isAssessmentRespondent($ctx, $obj) ? true : false;
        };
        $assessmentCreate = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canManageCompliance($ctx)) {
                return null;
            }
            if (self::canManageRiskCompliance($ctx) && in_array((string) ($obj['templateType'] ?? ''), self::RISK_TEMPLATE_TYPES, true)) {
                return null;
            }
            return false;
        };
        $assessmentWithdraw = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canManageCompliance($ctx)) {
                return null;
            }
            return self::isAssessmentRespondent($ctx, $obj) ? true : false;
        };
        $assessmentApprove = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return null;
            }
            if (!empty($obj['requiresBoardApproval']) && !self::canApproveCompliance($ctx)) {
                return false;
            }
            return null;
        };
        $assessmentManageFindings = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canManageCompliance($ctx) || self::canReviewCompliance($ctx)) {
                return null;
            }
            return self::isAssessmentRespondent($ctx, $obj) ? true : false;
        };

        $findingRead = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canViewCompliance($ctx)) {
                return null;
            }
            if (self::isOwnerField($ctx, $obj, 'ownerId') || self::isOwnerField($ctx, $obj, 'createdById')) {
                return null;
            }
            if (!empty($obj['assessmentAccessible'])) {
                return true;
            }
            return self::canRespondCompliance($ctx) && self::isOwnerField($ctx, $obj, 'subjectOwnerId') ? true : false;
        };
        $findingCreate = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canManageCompliance($ctx) || self::canReviewCompliance($ctx) || self::canManageRiskCompliance($ctx)) {
                return null;
            }
            if ((string) ($obj['assessmentId'] ?? '') !== '') {
                if (empty($obj['assessmentExists'])) {
                    return true;
                }
                return !empty($obj['assessmentAccessible']) ? true : false;
            }
            return false;
        };
        $obligationRead = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canViewCompliance($ctx)) {
                return null;
            }
            if (self::canRespondCompliance($ctx) && self::isOwnerField($ctx, $obj, 'evidenceOwnerId')) {
                return null;
            }
            return false;
        };
        $evidenceRead = static function ($ctx, $obj) {
            if (!is_array($obj)) {
                return false;
            }
            if (self::canAuditCompliance($ctx)) {
                return null;
            }
            return !empty($obj['assessmentAccessible']) ? true : false;
        };
        $findingOwnership = [[
            'operations' => ['read', 'update'],
            'matches' => static fn ($ctx, $obj): bool => is_array($obj)
                && (self::isOwnerField($ctx, $obj, 'ownerId') || self::isOwnerField($ctx, $obj, 'createdById')),
        ]];
        $obligationReadOwnership = [[
            'operations' => ['read'],
            'matches' => static fn ($ctx, $obj): bool => is_array($obj)
                && self::canRespondCompliance($ctx)
                && self::isOwnerField($ctx, $obj, 'evidenceOwnerId'),
        ]];
        $obligationAckOwnership = [[
            'operations' => ['acknowledge'],
            'matches' => static fn ($ctx, $obj): bool => is_array($obj)
                && self::isOwnerField($ctx, $obj, 'evidenceOwnerId'),
        ]];
        $dossierOwnership = [[
            'operations' => ['read', 'review_pack'],
            'matches' => static fn ($ctx, $obj): bool => is_array($obj)
                && self::isOwnerField($ctx, $obj, 'ownerId'),
        ]];

        $objectTypes = [
            'governance_lifecycle' => [
                'label' => 'Governance data lifecycle',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $lifecycleView,
                    'manage' => $lifecycleManage,
                    'approve' => $lifecycleApprove,
                    'preview' => $lifecycleManage,
                    'run' => $lifecycleManage,
                    'restore' => $lifecycleManage,
                    'create_hold' => $lifecycleManage,
                    'release_hold' => $lifecycleManage,
                    'request_approval' => $lifecycleManage,
                    'decide_approval' => $lifecycleApprove,
                ],
            ],
            'governance_lifecycle_policy' => [
                'label' => 'Governance lifecycle policy',
                'allowMasterOverride' => true,
                'operations' => ['read' => $lifecycleView, 'update' => $lifecycleManage],
            ],
            'governance_lifecycle_preview' => [
                'label' => 'Governance lifecycle preview',
                'allowMasterOverride' => true,
                'operations' => ['read' => $lifecycleView, 'run' => $lifecycleManage],
            ],
            'governance_lifecycle_run' => [
                'label' => 'Governance lifecycle run',
                'allowMasterOverride' => true,
                'operations' => ['read' => $lifecycleView, 'run' => $lifecycleManage],
            ],
            'governance_lifecycle_approval' => [
                'label' => 'Governance lifecycle approval',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $lifecycleView,
                    'request' => $lifecycleManage,
                    'decide' => $lifecycleApprove,
                ],
                'constraints' => [
                    ['operations' => ['decide'], 'check' => $lifecycleApprovalDecide],
                ],
            ],
            'governance_lifecycle_hold' => [
                'label' => 'Governance legal or retention hold',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $lifecycleView,
                    'create' => $lifecycleManage,
                    'release' => $lifecycleManage,
                ],
            ],
            'governance_lifecycle_stage1' => [
                'label' => 'Governance stage-1 archive entry',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $lifecycleView,
                    'restore' => $lifecycleManage,
                    'expire' => $lifecycleManage,
                    'anonymise' => $lifecycleManage,
                    'review' => $lifecycleManage,
                ],
            ],
            'governance_lifecycle_stage2' => [
                'label' => 'Governance stage-2 archive entry',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $lifecycleView,
                    'restore' => $lifecycleManage,
                    'expire' => $lifecycleManage,
                    'anonymise' => $lifecycleManage,
                    'review' => $lifecycleManage,
                ],
            ],
            'governance_compliance' => [
                'label' => 'Governance compliance workspace',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'manage' => $complianceManage,
                    'manage_risk' => $complianceManageRisk,
                    'respond' => $complianceRespond,
                    'review' => $complianceReview,
                    'approve' => $complianceApprove,
                    'audit' => $complianceView,
                    'create_assessment' => $complianceManageRisk,
                    'create_finding' => $riskEditors,
                    'create_improvement' => $riskEditors,
                    'create_task' => $riskEditors,
                    'create_obligation' => $complianceManageRisk,
                    'create_template' => $complianceManage,
                    'create_template_version' => $complianceManage,
                    'create_schedule' => $complianceManage,
                    'apply_schedule_preset' => $complianceManage,
                    'run_schedules' => $complianceManage,
                    'update_settings' => $complianceManage,
                    'create_framework' => $complianceManage,
                ],
            ],
            'governance_compliance_framework' => [
                'label' => 'Governance compliance framework',
                'allowMasterOverride' => true,
                'operations' => ['read' => $complianceView],
            ],
            'governance_compliance_template' => [
                'label' => 'Governance assessment template',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'create' => $complianceManage,
                    'version' => $complianceManage,
                ],
            ],
            'governance_compliance_assessment' => [
                'label' => 'Governance compliance assessment',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap(array_merge(self::COMPLIANCE_VIEW_PERMISSIONS, ['core:governance.respond', 'core:governance.respond.assigned'])),
                    'create' => $complianceManageRisk,
                    'update' => $cap(['core:governance.manage', 'core:governance.risk.manage', 'core:governance.respond', 'core:governance.respond.assigned'], true),
                    'submit' => $cap(['core:governance.manage', 'core:governance.risk.manage', 'core:governance.respond', 'core:governance.respond.assigned'], true),
                    'upload_evidence' => $cap(['core:governance.manage', 'core:governance.risk.manage', 'core:governance.respond', 'core:governance.respond.assigned'], true),
                    'withdraw' => $cap(['core:governance.manage', 'core:governance.respond', 'core:governance.respond.assigned'], true),
                    'review' => $complianceReview,
                    'approve' => $cap(['core:governance.manage', 'core:governance.review', 'core:governance.approve']),
                    'extend' => $complianceReview,
                    'assign' => $complianceReview,
                    'migrate' => $complianceManage,
                    'manage_findings' => $cap(['core:governance.manage', 'core:governance.review', 'core:governance.respond', 'core:governance.respond.assigned'], true),
                ],
                'constraints' => [
                    ['operations' => ['read'], 'check' => $assessmentRead],
                    ['operations' => ['create'], 'check' => $assessmentCreate],
                    ['operations' => ['update', 'submit', 'upload_evidence'], 'check' => $assessmentEditable],
                    ['operations' => ['withdraw'], 'check' => $assessmentWithdraw],
                    ['operations' => ['approve'], 'check' => $assessmentApprove],
                    ['operations' => ['manage_findings'], 'check' => $assessmentManageFindings],
                ],
            ],
            'governance_compliance_finding' => [
                'label' => 'Governance compliance finding',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $cap(array_merge(self::COMPLIANCE_VIEW_PERMISSIONS, ['core:governance.respond', 'core:governance.respond.assigned'])),
                    'create' => $riskEditors,
                    'update' => $riskEditors,
                    'accept' => $complianceApprove,
                    'create_improvement' => $riskEditors,
                    'create_task' => $riskEditors,
                ],
                'ownership' => $findingOwnership,
                'constraints' => [
                    ['operations' => ['read'], 'check' => $findingRead],
                    ['operations' => ['create'], 'check' => $findingCreate],
                ],
            ],
            'governance_compliance_obligation' => [
                'label' => 'Governance compliance obligation',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'clocks' => $complianceView,
                    'create' => $complianceManageRisk,
                    'update' => $complianceManageRisk,
                    'delete' => $complianceManageRisk,
                    'acknowledge' => $cap(['core:governance.manage', 'core:governance.risk.manage'], true),
                ],
                'ownership' => array_merge($obligationReadOwnership, $obligationAckOwnership),
                'constraints' => [
                    ['operations' => ['read'], 'check' => $obligationRead],
                ],
            ],
            'governance_compliance_schedule' => [
                'label' => 'Governance assessment schedule',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'create' => $complianceManage,
                    'update' => $complianceManage,
                    'apply_preset' => $complianceManage,
                    'run' => $complianceManage,
                ],
            ],
            'governance_compliance_clock' => [
                'label' => 'Governance obligation notification clock',
                'allowMasterOverride' => true,
                'operations' => ['read' => $complianceView],
            ],
            'governance_compliance_settings' => [
                'label' => 'Governance compliance settings',
                'allowMasterOverride' => true,
                'operations' => ['read' => $complianceView, 'update' => $complianceManage],
            ],
            'governance_compliance_audit' => [
                'label' => 'Governance compliance audit log',
                'allowMasterOverride' => true,
                'operations' => ['read' => $complianceView],
            ],
            'governance_service_dossier' => [
                'label' => 'Governance service compliance dossier',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'review_pack' => $complianceView,
                    'manage' => $complianceManage,
                ],
                'ownership' => $dossierOwnership,
            ],
            'governance_evidence' => [
                'label' => 'Governance evidence manifest',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'verify' => $complianceView,
                    'export' => $complianceView,
                ],
                'constraints' => [
                    ['operations' => ['read', 'verify', 'export'], 'check' => $evidenceRead],
                ],
            ],
            'governance_audit_source' => [
                'label' => 'Governance audit source',
                'allowMasterOverride' => true,
                'operations' => ['read' => $complianceView],
            ],
            'governance_audit_ledger' => [
                'label' => 'Governance audit and evidence ledger',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $complianceView,
                    'export' => $complianceView,
                ],
            ],
            'governance_privacy_request' => [
                'label' => 'Governance privacy request',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $privacyManage,
                    'manage' => $privacyManage,
                    'update' => $privacyManage,
                    'verify' => $privacyManage,
                    'export_prepare' => $privacyManage,
                    'export_download' => $privacyManage,
                    'export_release' => $privacyManage,
                    'erasure_preview' => $privacyManage,
                    'erasure_execute' => $privacyManage,
                    'links' => $privacyManage,
                    'rectification_apply' => $privacyManage,
                    'restriction_apply' => $privacyManage,
                    'restriction_lift' => $privacyManage,
                    'consent_withdraw' => $privacyManage,
                    'note' => $privacyManage,
                    'extend' => $privacyManage,
                    'clock_stop' => $privacyManage,
                    'clock_resume' => $privacyManage,
                ],
            ],
            'governance_privacy_restriction' => [
                'label' => 'Governance privacy processing restriction',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $privacyManage,
                    'apply' => $privacyManage,
                    'lift' => $privacyManage,
                ],
            ],
            'governance_privacy_route' => [
                'label' => 'Governance privacy intake route',
                'allowMasterOverride' => true,
                'operations' => [
                    'public_intake' => $free,
                    'status' => $free,
                    'verify' => $free,
                    'download' => $free,
                    'manage' => $privacyManage,
                ],
            ],
            'governance_privacy_provider' => [
                'label' => 'Governance privacy subject provider',
                'allowMasterOverride' => true,
                'operations' => [
                    'read' => $privacyManage,
                    'lookup' => $privacyManage,
                    'export' => $privacyManage,
                    'erase' => $privacyManage,
                    'rectify' => $privacyManage,
                    'restrict' => $privacyManage,
                    'manage' => $privacyManage,
                ],
            ],
        ];

        $aliases = [
            'lifecycle_policy' => 'governance_lifecycle_policy',
            'lifecycle_preview' => 'governance_lifecycle_preview',
            'lifecycle_run' => 'governance_lifecycle_run',
            'lifecycle_approval' => 'governance_lifecycle_approval',
            'lifecycle_hold' => 'governance_lifecycle_hold',
            'lifecycle_stage1' => 'governance_lifecycle_stage1',
            'lifecycle_stage2' => 'governance_lifecycle_stage2',
            'governance_framework' => 'governance_compliance_framework',
            'governance_template' => 'governance_compliance_template',
            'governance_assessment' => 'governance_compliance_assessment',
            'governance_finding' => 'governance_compliance_finding',
            'governance_obligation' => 'governance_compliance_obligation',
            'governance_schedule' => 'governance_compliance_schedule',
            'governance_clock' => 'governance_compliance_clock',
            'governance_settings' => 'governance_compliance_settings',
            'governance_evidence_manifest' => 'governance_evidence',
            'governance_dossier' => 'governance_service_dossier',
            'governance_review_pack' => 'governance_service_dossier',
            'governance_privacy_requests' => 'governance_privacy_request',
            'governance_privacy_restrictions' => 'governance_privacy_restriction',
            'governance_privacy_routes' => 'governance_privacy_route',
            'governance_privacy_providers' => 'governance_privacy_provider',
            'governance_compliance_review_pack' => 'governance_service_dossier',
            'governance_audit' => 'governance_audit_ledger',
        ];
        foreach ($aliases as $alias => $primary) {
            $objectTypes[$alias] = $objectTypes[$primary];
        }

        return ['appId' => 'governance', 'objectTypes' => $objectTypes];
    }
}
