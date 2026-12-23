<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\GovernanceController;
use TinyTickets\Controllers\GovernancePrivacyController;
use TinyTickets\Controllers\PrivacyController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\GovernanceComplianceService;
use TinyTickets\Services\GovernancePolicies;

/** Built-in Governance app: cross-app records lifecycle, policies and archive operations. */
final class GovernanceModule implements ModuleInterface, DataAdminContributorInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'governance';
    }

    public function authorizationPolicy(): array
    {
        return GovernancePolicies::policy();
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new GovernanceController($app->dataLifecycleService, $app->governanceComplianceService, $app->governanceLedgerService, $app->auth);
        $privacy = new GovernancePrivacyController($app->privacyRequests, $app->auth);
        $publicPrivacy = new PrivacyController($app->privacy, $app->privacyRequests);
        $router->post('/api/privacy/unsubscribe', fn (Request $r, array $p = []) => $publicPrivacy->unsubscribe($r));
        $router->get('/api/privacy/request-options', fn (Request $r, array $p = []) => $publicPrivacy->requestOptions($r));
        $router->post('/api/privacy/requests', fn (Request $r, array $p = []) => $publicPrivacy->submitRequest($r));
        $router->get('/api/privacy/requests/status', fn (Request $r, array $p = []) => $publicPrivacy->requestStatus($r));
        $router->post('/api/privacy/requests/verify', fn (Request $r, array $p = []) => $publicPrivacy->verifyRequest($r));
        $router->get('/api/privacy/requests/export', fn (Request $r, array $p = []) => $publicPrivacy->downloadRequestExport($r));
        $router->get('/api/governance/privacy/requests', fn (Request $r, array $p = []) => $privacy->listRequests($r));
        $router->get('/api/governance/privacy/requests/{id}', fn (Request $r, array $p) => $privacy->showRequest($r, $p));
        $router->patch('/api/governance/privacy/requests/{id}', fn (Request $r, array $p) => $privacy->updateRequest($r, $p));
        $router->post('/api/governance/privacy/requests/{id}/verify', fn (Request $r, array $p) => $privacy->verifyStaff($r, $p));
        $router->post('/api/governance/privacy/requests/{id}/export', fn (Request $r, array $p) => $privacy->prepareExport($r, $p));
        $router->get('/api/governance/privacy/requests/{id}/export', fn (Request $r, array $p) => $privacy->downloadStaffExport($r, $p));
        $router->post('/api/governance/privacy/requests/{id}/erasure/preview', fn (Request $r, array $p) => $privacy->erasurePreview($r, $p));
        $router->post('/api/governance/privacy/requests/{id}/erasure/execute', fn (Request $r, array $p) => $privacy->erasureExecute($r, $p));
        $router->get('/api/governance/privacy/requests/{id}/links', fn (Request $r, array $p) => $privacy->linkPreview($r, $p));
        $router->get('/api/governance/lifecycle', fn (Request $r, array $p = []) => $controller->lifecycle($r));
        $router->patch('/api/governance/lifecycle/policies/{objectType}', fn (Request $r, array $p) => $controller->updatePolicy($r, $p));
        $router->post('/api/governance/lifecycle/run', fn (Request $r, array $p = []) => $controller->runLifecycle($r));
        $router->post('/api/governance/lifecycle/drawers/{id}/restore', fn (Request $r, array $p) => $controller->restoreDrawer($r, $p));
        $router->post('/api/governance/lifecycle/stage1/{objectType}/{id}/restore', fn (Request $r, array $p) => $controller->restoreStage1($r, $p));
        $router->post('/api/governance/lifecycle/stage2/{id}/restore', fn (Request $r, array $p) => $controller->restoreStage2($r, $p));
        $router->get('/api/governance/lifecycle/approvals', fn (Request $r, array $p = []) => $controller->approvals($r));
        $router->post('/api/governance/lifecycle/approvals', fn (Request $r, array $p = []) => $controller->requestApproval($r));
        $router->post('/api/governance/lifecycle/approvals/{id}/decision', fn (Request $r, array $p) => $controller->decideApproval($r, $p));
        $router->post('/api/governance/lifecycle/holds', fn (Request $r, array $p = []) => $controller->createHold($r));
        $router->post('/api/governance/lifecycle/holds/{id}/release', fn (Request $r, array $p) => $controller->releaseHold($r, $p));

        $router->get('/api/governance/compliance', fn (Request $r, array $p = []) => $controller->compliance($r));
        $router->patch('/api/governance/compliance/settings', fn (Request $r, array $p = []) => $controller->updateComplianceSettings($r));
        $router->get('/api/governance/compliance/templates', fn (Request $r, array $p = []) => $controller->complianceTemplates($r));
        $router->get('/api/governance/compliance/mappings', fn (Request $r, array $p = []) => $controller->complianceMappings($r));
        $router->post('/api/governance/compliance/templates', fn (Request $r, array $p = []) => $controller->createComplianceTemplate($r));
        $router->get('/api/governance/compliance/templates/{id}/versions', fn (Request $r, array $p) => $controller->complianceTemplateVersions($r, $p));
        $router->post('/api/governance/compliance/templates/{id}/versions', fn (Request $r, array $p) => $controller->createComplianceTemplateVersion($r, $p));
        $router->get('/api/governance/compliance/assessments', fn (Request $r, array $p = []) => $controller->assessments($r));
        $router->post('/api/governance/compliance/assessments', fn (Request $r, array $p = []) => $controller->createAssessment($r));
        $router->get('/api/governance/compliance/assessments/{id}', fn (Request $r, array $p) => $controller->showAssessment($r, $p));
        $router->patch('/api/governance/compliance/assessments/{id}/answers', fn (Request $r, array $p) => $controller->saveAssessmentAnswers($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/submit', fn (Request $r, array $p) => $controller->submitAssessment($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/review', fn (Request $r, array $p) => $controller->reviewAssessment($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/withdraw', fn (Request $r, array $p) => $controller->withdrawAssessment($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/extend', fn (Request $r, array $p) => $controller->extendAssessment($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/assign', fn (Request $r, array $p) => $controller->assignAssessment($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/evidence', fn (Request $r, array $p) => $controller->uploadAssessmentEvidence($r, $p));
        $router->get('/api/governance/compliance/obligations', fn (Request $r, array $p = []) => $controller->obligations($r));
        $router->post('/api/governance/compliance/obligations', fn (Request $r, array $p = []) => $controller->createObligation($r));
        $router->get('/api/governance/compliance/obligations/{id}/clocks', fn (Request $r, array $p) => $controller->obligationClocks($r, $p));
        $router->post('/api/governance/compliance/obligations/{id}/acknowledge', fn (Request $r, array $p) => $controller->acknowledgeObligation($r, $p));
        $router->patch('/api/governance/compliance/obligations/{id}', fn (Request $r, array $p) => $controller->updateObligation($r, $p));
        $router->delete('/api/governance/compliance/obligations/{id}', fn (Request $r, array $p) => $controller->deleteObligation($r, $p));
        $router->post('/api/governance/compliance/assessments/{id}/migrate-2022', fn (Request $r, array $p) => $controller->migrateAssessment2022($r, $p));
        $router->get('/api/governance/compliance/findings', fn (Request $r, array $p = []) => $controller->findings($r));
        $router->post('/api/governance/compliance/findings', fn (Request $r, array $p = []) => $controller->createFinding($r));
        $router->patch('/api/governance/compliance/findings/{id}', fn (Request $r, array $p) => $controller->updateFinding($r, $p));
        $router->post('/api/governance/compliance/findings/{id}/improvement-action', fn (Request $r, array $p) => $controller->createFindingImprovement($r, $p));
        $router->post('/api/governance/compliance/findings/{id}/task', fn (Request $r, array $p) => $controller->createFindingTask($r, $p));
        $router->get('/api/governance/compliance/schedules', fn (Request $r, array $p = []) => $controller->schedules($r));
        $router->post('/api/governance/compliance/schedules', fn (Request $r, array $p = []) => $controller->createSchedule($r));
        $router->patch('/api/governance/compliance/schedules/{id}', fn (Request $r, array $p) => $controller->updateSchedule($r, $p));
        $router->get('/api/governance/compliance/schedules/presets', fn (Request $r, array $p = []) => $controller->schedulePresets($r));
        $router->post('/api/governance/compliance/schedules/presets/{id}/apply', fn (Request $r, array $p) => $controller->applySchedulePreset($r, $p));
        $router->post('/api/governance/compliance/schedules/run', fn (Request $r, array $p = []) => $controller->runSchedules($r));
        $router->get('/api/governance/compliance/services', fn (Request $r, array $p = []) => $controller->serviceDossiers($r));
        $router->get('/api/governance/compliance/services/{id}/management-review-pack', fn (Request $r, array $p) => $controller->managementReviewPack($r, $p));
        $router->get('/api/governance/compliance/services/{id}/management-review-pack/pdf', fn (Request $r, array $p) => $controller->managementReviewPackPdf($r, $p));
        $router->get('/api/governance/compliance/services/{id}', fn (Request $r, array $p) => $controller->serviceDossier($r, $p));
        $router->get('/api/governance/compliance/evidence/{id}', fn (Request $r, array $p) => $controller->evidenceManifest($r, $p));
        $router->get('/api/governance/compliance/evidence/{id}/bundle', fn (Request $r, array $p) => $controller->evidenceManifestBundle($r, $p));
        $router->get('/api/governance/compliance/audit', fn (Request $r, array $p = []) => $controller->auditLog($r));
        $router->get('/api/governance/audit', fn (Request $r, array $p = []) => $controller->audit($r));
        $router->get('/api/governance/audit/export', fn (Request $r, array $p = []) => $controller->auditExport($r));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $compliance = $app->governanceComplianceService;
        $meta['governance'] = [
            'permissions' => [
                'canView' => $app->dataLifecycleService->canView($ctx),
                'canManage' => $app->dataLifecycleService->canManage($ctx),
                'canApprove' => $app->dataLifecycleService->canApprove($ctx),
            ],
            'compliancePermissions' => [
                'canView' => $compliance->canView($ctx),
                'canManage' => $compliance->canManage($ctx),
                'canManageRisk' => $compliance->canManageRisk($ctx),
                'canRespond' => $compliance->canRespond($ctx),
                'canReview' => $compliance->canReview($ctx),
                'canApprove' => $compliance->canApprove($ctx),
                'canAudit' => $compliance->canAudit($ctx),
            ],
            'privacyPermissions' => [
                'canManage' => $app->privacyRequests->canManage($ctx),
            ],
            'auditPermissions' => [
                'canView' => $app->governanceLedgerService->canView($ctx),
                'canExport' => $app->governanceLedgerService->canView($ctx),
            ],
            'access' => [
                'lifecycle' => $app->dataLifecycleService->accessPayload($ctx),
                'compliance' => $compliance->accessPayload($ctx),
                'privacy' => $app->privacyRequests->accessPayload($ctx),
                'audit' => $app->governanceLedgerService->accessPayload($ctx),
            ],
        ];
        $meta['governancePrivacyProviders'] = $app->privacyRequests->providers();
        $tenantId = $ctx->tenant->id;
        $activeFrameworks = array_values(array_filter($compliance->frameworks($tenantId), static fn (array $f): bool => (bool) ($f['active'] ?? false)));
        $meta['governanceFrameworks'] = array_map(static fn (array $f): array => [
            'id' => (string) $f['id'], 'label' => (string) $f['label'], 'version' => (string) $f['version'],
            'optional' => (bool) ($f['optional'] ?? false), 'active' => (bool) ($f['active'] ?? false),
            'baselineNote' => (string) ($f['baselineNote'] ?? ''),
        ], $compliance->frameworks($tenantId));
        $meta['governanceOptionalFrameworks'] = array_values(array_map(static fn (array $f): array => [
            'id' => (string) $f['id'], 'label' => (string) $f['label'] . ' (' . (string) $f['version'] . ')',
        ], array_filter($compliance->frameworks($tenantId), static fn (array $f): bool => (bool) ($f['optional'] ?? false))));
        $meta['governanceTemplates'] = array_values(array_map(static fn (array $t): array => [
            'id' => (string) $t['id'], 'label' => (string) $t['title'] . ' - ' . (string) $t['frameworkLabel'] . ' v' . (int) $t['version'],
            'frameworkId' => (string) $t['frameworkId'], 'frameworkActive' => (bool) ($t['frameworkActive'] ?? false),
            'defaultIntervalMonths' => (int) ($t['defaultIntervalMonths'] ?? 12),
        ], array_filter($compliance->templates($ctx), static fn (array $t): bool => (bool) ($t['frameworkActive'] ?? false))));
        $meta['governanceSchedulePresets'] = array_values(array_map(static fn (array $preset): array => [
            'id' => (string) $preset['id'],
            'label' => (string) $preset['label'],
            'description' => (string) $preset['description'],
            'templateIds' => $preset['templateIds'] ?? [],
            'scopeTypes' => $preset['scopeTypes'] ?? [],
            'interval' => (string) $preset['interval'],
            'dueInDays' => (int) $preset['dueInDays'],
        ], $compliance->schedulePresets($tenantId)));
        $optionRows = static function (string $listKey) use ($app, $tenantId): array {
            $rows = [];
            foreach ($app->dataListService->optionsFor($tenantId, $listKey) as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $rows[] = ['id' => $id, 'label' => (string) ($row['label'] ?? $id)];
            }
            return $rows;
        };
        $meta['governanceSubjectTypes'] = $optionRows(GovernanceComplianceService::OPTION_SUBJECT_TYPES);
        $meta['governanceIntervals'] = $optionRows(GovernanceComplianceService::OPTION_INTERVALS);
        $meta['governanceFindingSeverities'] = [
            ['id' => 'low', 'label' => 'Low'], ['id' => 'medium', 'label' => 'Medium'],
            ['id' => 'high', 'label' => 'High'], ['id' => 'critical', 'label' => 'Critical'],
        ];
        $meta['governanceTreatmentOptions'] = [
            ['id' => 'mitigate', 'label' => 'Mitigate'], ['id' => 'transfer', 'label' => 'Transfer'],
            ['id' => 'avoid', 'label' => 'Avoid'], ['id' => 'accept', 'label' => 'Accept'],
            ['id' => 'other', 'label' => 'Other'],
        ];
        $meta['governanceFindingStatuses'] = [
            ['id' => 'open', 'label' => 'Open'], ['id' => 'in_treatment', 'label' => 'In treatment'],
            ['id' => 'pending_board_approval', 'label' => 'Pending board approval'],
            ['id' => 'accepted', 'label' => 'Accepted'], ['id' => 'closed', 'label' => 'Closed'],
        ];
        $meta['governanceReviewActions'] = [
            ['id' => 'start_review', 'label' => 'Start review'],
            ['id' => 'request_changes', 'label' => 'Request changes'],
            ['id' => 'approve', 'label' => 'Approve'],
            ['id' => 'reject', 'label' => 'Reject'],
        ];
        $meta['governanceControlStatuses'] = $optionRows(GovernanceComplianceService::OPTION_CONTROL_STATUSES);
        $meta['governanceObligationRecurrences'] = $optionRows(GovernanceComplianceService::OPTION_OBLIGATION_RECURRENCES);
        $meta['governanceClockAnchors'] = $optionRows(GovernanceComplianceService::OPTION_CLOCK_ANCHORS);
        $meta['governanceClockStages'] = $optionRows(GovernanceComplianceService::OPTION_CLOCK_STAGES);
        $meta['governanceObligationEvidenceStatuses'] = $optionRows(GovernanceComplianceService::OPTION_EVIDENCE_STATUSES);
        $meta['governanceFollowUpStatuses'] = $optionRows(GovernanceComplianceService::OPTION_FOLLOW_UP_STATUSES);
        $meta['governanceTemplateTypes'] = $optionRows(GovernanceComplianceService::OPTION_TEMPLATE_TYPES);
        $meta['governanceQuestionTypes'] = $optionRows(GovernanceComplianceService::OPTION_QUESTION_TYPES);
        $governanceStaff = $compliance->canManage($ctx) || $compliance->canReview($ctx) || $compliance->canManageRisk($ctx);
        $scopedResponder = !$governanceStaff && $compliance->hasScopedRespondentWork($ctx);
        if ($governanceStaff) {
            $subjectOptions = [];
            $pushSubject = static function (array &$rows, string $id, string $label, string $subjectType, ?string $ownerId = null): void {
                if ($id === '') {
                    return;
                }
                $rows[] = ['id' => $id, 'label' => $label, 'subjectType' => $subjectType, 'ownerId' => $ownerId];
            };
            foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
                $label = $asset->ciNumber . ' - ' . $asset->name . ($asset->isDecommissioned() ? ' (decommissioned)' : '');
                $pushSubject($subjectOptions, $asset->id, $label, 'asset', $asset->ownerId);
                if ($asset->type === 'service') {
                    $pushSubject($subjectOptions, $asset->id, $label, 'service', $asset->ownerId);
                } elseif ($asset->type === 'application') {
                    $pushSubject($subjectOptions, $asset->id, $label, 'application', $asset->ownerId);
                }
            }
            foreach ($app->customerOrganisationsRepo->forTenant($tenantId) as $organisation) {
                $label = $organisation->name . ($organisation->code !== '' ? ' - ' . $organisation->code : '');
                $pushSubject($subjectOptions, $organisation->id, $label, 'customer', $organisation->accountManagerId);
            }
            foreach ($app->contractsRepo->forTenant($tenantId) as $contract) {
                $label = $contract->reference !== '' ? $contract->reference . ' - ' . $contract->name : $contract->name;
                $pushSubject($subjectOptions, $contract->id, $label, 'contract', $contract->ownerId);
            }
            foreach ($app->projectsRepo->forTenant($tenantId) as $project) {
                $label = $project->key . ' - ' . $project->name;
                $pushSubject($subjectOptions, $project->id, $label, 'project', $project->leadId);
            }
            foreach ($app->dataListService->optionsFor($tenantId, 'asset_vendors') as $vendor) {
                $pushSubject($subjectOptions, (string) ($vendor['id'] ?? ''), (string) ($vendor['label'] ?? $vendor['id'] ?? ''), 'supplier');
            }
            usort($subjectOptions, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']) ?: strcmp($a['subjectType'], $b['subjectType']));
            $meta['governanceSubjectOptions'] = $subjectOptions;

            $assessmentOptions = [];
            foreach (($compliance->listAssessments($ctx, ['limit' => 500])['items'] ?? []) as $assessmentRow) {
                if (!is_array($assessmentRow) || ($assessmentRow['id'] ?? '') === '') {
                    continue;
                }
                $assessmentOptions[] = [
                    'id' => (string) $assessmentRow['id'],
                    'reference' => (string) ($assessmentRow['reference'] ?? ''),
                    'title' => (string) ($assessmentRow['title'] ?? ''),
                    'status' => (string) ($assessmentRow['status'] ?? ''),
                    'subjectType' => (string) ($assessmentRow['subject']['type'] ?? ''),
                    'subjectId' => (string) ($assessmentRow['subject']['id'] ?? ''),
                    'subjectName' => (string) ($assessmentRow['subject']['name'] ?? ''),
                ];
            }
            usort($assessmentOptions, static fn (array $a, array $b): int => strnatcasecmp($a['reference'] . ' - ' . $a['title'], $b['reference'] . ' - ' . $b['title']));
            $meta['governanceAssessmentOptions'] = $assessmentOptions;

            $holdRecordOptions = [];
            $seenHoldRecords = [];
            $objectDescriptors = $app->dataLifecycleService->objectTypes();
            foreach ([$app->dataLifecycleService->stage1Entries($tenantId), $app->dataLifecycleService->stage2Entries($tenantId)] as $lifecycleRows) {
                foreach ($lifecycleRows as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $objectType = (string) ($entry['objectType'] ?? '');
                    $objectId = (string) ($entry['objectId'] ?? $entry['id'] ?? '');
                    if ($objectType === '' || $objectId === '') {
                        continue;
                    }
                    $dedupe = $objectType . ':' . $objectId;
                    if (isset($seenHoldRecords[$dedupe])) {
                        continue;
                    }
                    $seenHoldRecords[$dedupe] = true;
                    $typeLabel = (string) ($objectDescriptors[$objectType]['label'] ?? $objectType);
                    $label = $typeLabel . ' - ' . (string) ($entry['label'] ?? $entry['objectId'] ?? $entry['id'] ?? '');
                    $holdRecordOptions[] = ['id' => $objectId, 'label' => $label, 'objectType' => $objectType];
                }
            }
            usort($holdRecordOptions, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
            $meta['governanceHoldRecordOptions'] = $holdRecordOptions;
        }

        if ($governanceStaff || $scopedResponder) {
            $serviceOptions = [];
            foreach ($app->assetsRepo->forTenant($tenantId) as $asset) {
                if (in_array($asset->type, ['service', 'application'], true)) {
                    $serviceOptions[] = ['id' => $asset->id, 'label' => $asset->ciNumber . ' - ' . $asset->name];
                }
            }
            usort($serviceOptions, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
            $meta['governanceServiceOptions'] = $serviceOptions;
        }
        if ($compliance->canView($ctx) || $compliance->canManageRisk($ctx) || $compliance->canRespond($ctx)) {
            $evidenceLinks = [];
            $govDrawer = $app->drawersRepo->findDrawerByKey($tenantId, 'GOV');
            if ($govDrawer !== null) {
                foreach ($app->drawersRepo->nodesForDrawer($tenantId, $govDrawer->id) as $node) {
                    if ($node->type === 'page' && !$node->archived) {
                        $evidenceLinks[] = [
                            'id' => $node->id,
                            'label' => $node->title,
                            'link' => '#/drawer/drawers/' . rawurlencode($govDrawer->id),
                        ];
                    }
                }
            }
            $meta['governanceEvidenceLinks'] = $evidenceLinks;
        }
        // Only governance staff and users with actual scoped respondent work get the assignable user list; ordinary requesters receive no tenant user directory.
        if ($governanceStaff || $scopedResponder) {
            $respondents = [];
            foreach ($app->usersRepo->forTenant($tenantId) as $user) {
                if ($user->active) {
                    $respondents[] = ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
                }
            }
            usort($respondents, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $meta['governanceRespondentUsers'] = $respondents;
        }
        $meta['governanceStage1NextActions'] = $app->dataLifecycleService->stage1Actions();
        $meta['governanceStage2NextActions'] = $app->dataLifecycleService->stage2Actions();
        $objectTypeOptions = [];
        foreach ($app->dataLifecycleService->objectTypes() as $objectType => $descriptor) {
            $objectTypeOptions[] = ['id' => (string) $objectType, 'label' => (string) ($descriptor['label'] ?? $objectType)];
        }
        $meta['governanceLifecycleObjectTypes'] = $objectTypeOptions;
        $meta['governanceHoldObjectTypes'] = array_merge([['id' => 'all', 'label' => 'All record types']], $objectTypeOptions);
        $meta['governanceExpireModes'] = $app->dataLifecycleService->expireModes();
        $meta['governanceLifecycleApprovalActions'] = $app->dataLifecycleService->approvalActions();
        $meta['governanceLifecycleEarlyActions'] = array_values(array_filter(
            $app->dataLifecycleService->approvalActions(),
            static fn (array $row): bool => ($row['id'] ?? '') !== 'hold_release'
        ));
        return $meta;
    }

    public function contributeDataAdmin(App $app): array
    {
        $cfg = $app->itsm->get('governance', []);
        $cfg = is_array($cfg) ? $cfg : [];
        $base = static function (mixed $rows): array {
            $out = [];
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $out[] = [
                        'id' => (string) $row['id'],
                        'label' => (string) ($row['label'] ?? $row['id']),
                        'description' => (string) ($row['description'] ?? ''),
                    ];
                } elseif (is_string($row) && $row !== '') {
                    $out[] = ['id' => $row, 'label' => ucfirst(str_replace('_', ' ', $row)), 'description' => ''];
                }
            }
            return $out;
        };
        $all = ['create', 'update', 'deactivate'];
        $readonly = [];
        return [
            'optionLists' => [
                GovernanceComplianceService::OPTION_SUBJECT_TYPES => [
                    'label' => 'Governance subject types',
                    'description' => 'Subject types offered for assessments, schedules and findings. Tenant-specific types use the subject-name fallback because they have no canonical record lookup.',
                    'base' => $base($cfg['subjectTypes'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_TEMPLATE_TYPES => [
                    'label' => 'Governance template types',
                    'description' => 'Assessment template categories used when authoring and filtering governance templates.',
                    'base' => $base($cfg['templateTypes'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_CONTROL_STATUSES => [
                    'label' => 'Governance control statuses',
                    'description' => 'Implementation status choices used by control-status questions and assessments.',
                    'base' => $base($cfg['controlStatusOptions'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_OBLIGATION_RECURRENCES => [
                    'label' => 'Governance obligation recurrences',
                    'description' => 'Recurrence choices for the tenant obligation register.',
                    'base' => $base($cfg['obligationRecurrences'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_CLOCK_ANCHORS => [
                    'label' => 'Governance clock anchors',
                    'description' => 'Trigger anchors used by breach and notification clocks.',
                    'base' => $base($cfg['clockAnchors'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_CLOCK_STAGES => [
                    'label' => 'Governance clock stages',
                    'description' => 'Stage choices for breach and notification clocks.',
                    'base' => $base($cfg['clockStages'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_EVIDENCE_STATUSES => [
                    'label' => 'Governance obligation evidence statuses',
                    'description' => 'Evidence lifecycle statuses for obligation evidence acknowledgement.',
                    'base' => $base($cfg['obligationEvidenceStatuses'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_FOLLOW_UP_STATUSES => [
                    'label' => 'Governance follow-up statuses',
                    'description' => 'Status choices for rich follow-up question widgets.',
                    'base' => $base($cfg['followUpStatuses'] ?? []),
                    'actions' => $all,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_QUESTION_TYPES => [
                    'label' => 'Governance question types',
                    'description' => 'Code-backed question types supported by the assessment renderer and validator; shown here for reference and metadata.',
                    'base' => $base($cfg['questionTypes'] ?? []),
                    'actions' => $readonly,
                    'group' => 'Governance',
                ],
                GovernanceComplianceService::OPTION_INTERVALS => [
                    'label' => 'Governance schedule intervals',
                    'description' => 'Schedule interval vocabulary backed by core scheduling logic (monthly, quarterly, yearly, one-off, event-triggered, custom days).',
                    'base' => $base($cfg['intervals'] ?? []),
                    'actions' => $readonly,
                    'group' => 'Governance',
                ],
            ],
        ];
    }
}
