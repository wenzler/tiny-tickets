<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Services\Context\GovernanceContextProvider;
use TinyTickets\Services\GovernancePolicies;
use TinyTickets\Governance\Audit\AppCredentialAuditSource;
use TinyTickets\Governance\Audit\AppGrantAuditSource;
use TinyTickets\Governance\Audit\ComplianceAuditSource;
use TinyTickets\Governance\Audit\DataManagementAuditSource;
use TinyTickets\Governance\Audit\LifecycleAuditSource;
use TinyTickets\Governance\Audit\PrivacyAuditSource;
use TinyTickets\Governance\Evidence\ArchiveEvidenceProvider;
use TinyTickets\Governance\Evidence\ComplianceEvidenceProvider;
use TinyTickets\Governance\Evidence\PrivacyExportEvidenceProvider;
use TinyTickets\Privacy\ArchivePrivacyProvider;
use TinyTickets\Services\GovernanceComplianceService;
use TinyTickets\Services\GovernanceLedgerService;

/** Governance app runtime ownership (records, lifecycle, privacy and compliance). */
final class GovernanceAppProvider extends AbstractAppRuntimeProvider implements \TinyTickets\Contracts\AppModelContributorInterface, AppMetaContributorInterface, DataAdminContributorInterface
{
    private ?App $app = null;
    private ?GovernanceContextProvider $contextProvider = null;

    public function appId(): string
    {
        return 'governance';
    }

    public function storageFilePrefixes(): array
    {
        return ['governance_', 'privacy_'];
    }

    public function documents(): array
    {
        $files = [
            'governance_lifecycle_policies.json', 'governance_lifecycle_ledger.json',
            'governance_lifecycle_stage2.json', 'governance_lifecycle_reviews.json',
            'governance_lifecycle_approvals.json', 'governance_archive_holds.json',
            'governance_assessments.json', 'governance_assessment_templates.json',
            'governance_obligations.json', 'governance_schedules.json', 'governance_findings.json',
            'governance_settings.json', 'governance_audit.json',
            'privacy_requests.json', 'privacy_restrictions.json',
        ];
        $documents = [];
        foreach ($files as $file) {
            $documents[$file] = $this->doc($file);
        }
        return $documents;
    }

    public function archiveTypePrefixes(): array
    {
        return ['governance_', 'privacy_'];
    }
    public function modules(): array
    {
        return [];
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function appModel(): array
    {
        return GovernanceAppModel::definition(
            fn (string $objectId, string $operation, string $kind): mixed => $this->methodBinding($objectId, $operation, $kind),
            fn (string $id): mixed => $this->explicitBinding($id)
        );
    }


    public function registerServices(App $app): void
    {
        $this->app = $app;
        $app->governanceComplianceService = new GovernanceComplianceService(
            $app->store,
            $app->itsm,
            $app->assetsRepo,
            $app->usersRepo,
            $app->workspacePlugins,
            $app->appContracts->require('doc_drawer.governance_evidence', \TinyTickets\Contracts\DrawerEvidenceContractInterface::class),
            $app->serviceProfileService,
            $app->tenantsRepo,
            $app->notifications,
            $app->improvementActionService,
            $app->taskService,
            $app->approvalService,
            $app->approvalPolicyService,
            $app->customerOrganisationsRepo,
            $app->contractsRepo,
            $app->projectsRepo,
            $app->dataListService,
            $app->authorization,
            $app->appSettings
        );
        $app->workflowParents->setGovernanceCompliance($app->governanceComplianceService);
        $app->approvalService->setGovernanceCompliance($app->governanceComplianceService);
    }

    public function privacyProviders(App $app): array
    {
        return [new ArchivePrivacyProvider($app->dataLifecycleService)];
    }

    public function registerGovernance(App $app): void
    {
        $this->app = $app;
        $this->contextProvider = new GovernanceContextProvider($app->teamHierarchy);
        $app->governanceAuditSources->register(new LifecycleAuditSource($app->dataLifecycleService));
        $app->governanceAuditSources->register(new ComplianceAuditSource($app->governanceComplianceService));
        $app->governanceAuditSources->register(new PrivacyAuditSource($app->privacyRequests));
        $app->governanceAuditSources->register(new DataManagementAuditSource($app->dataAuditService));
        $app->governanceAuditSources->register(new AppGrantAuditSource($app->appGrants));
        $app->governanceAuditSources->register(new AppCredentialAuditSource($app->appGrants));
        $app->governanceEvidenceProviders->register(new ComplianceEvidenceProvider($app->governanceComplianceService));
        $app->governanceEvidenceProviders->register(new PrivacyExportEvidenceProvider($app->privacyRequests));
        $app->governanceEvidenceProviders->register(new ArchiveEvidenceProvider($app->dataLifecycleService));
        $app->governanceLedgerService = new GovernanceLedgerService(
            $app->dataLifecycleService,
            $app->archiveHoldService,
            $app->archiveObjectProviders,
            $app->governanceComplianceService,
            $app->privacyRequests,
            $app->governanceAuditSources,
            $app->governanceEvidenceProviders,
            $app->authorization
        );
    }

    public function appSettings(App $app): array
    {
        $optionalIds = [];
        $governance = $app->itsm->get('governance', []);
        foreach ((is_array($governance['frameworks'] ?? null) ? $governance['frameworks'] : []) as $row) {
            if (is_array($row) && ($row['optional'] ?? false) === true && isset($row['id'])) {
                $optionalIds[] = (string) $row['id'];
            }
        }
        $compliance = $app->governanceComplianceService;
        return [
            new \TinyTickets\Settings\AppSettingsDefinition(
                id: 'governance_settings',
                appId: 'governance',
                file: 'governance_settings.json',
                fields: [
                    'enabledOptionalFrameworks' => [
                        'type' => 'string_list',
                        'default' => [],
                        'storage_key' => 'enabledOptionalFrameworks',
                    ],
                ],
                permissions: ['read' => 'app:governance:view', 'manage' => 'app:governance:manage'],
                defaultDocumentLabel: 'governance settings',
                customValidator: static function (array $doc, array $input, \TinyTickets\Dto\AuthContextDTO $ctx, array $current) use ($optionalIds): array {
                    $requested = $doc['enabledOptionalFrameworks'] ?? [];
                    foreach ((is_array($requested) ? $requested : []) as $id) {
                        if (!in_array((string) $id, $optionalIds, true)) {
                            return ['enabledOptionalFrameworks' => 'Unknown optional framework: ' . (string) $id];
                        }
                    }
                    return [];
                },
                exportPolicy: 'include',
                audit: true,
                writeTimestamps: true,
                metadata: ['schema' => 'governance-settings-v1'],
                authorize: static function (\TinyTickets\Dto\AuthContextDTO $ctx, string $operation, \TinyTickets\Services\AppSettingsService $settings) use ($compliance): bool {
                    return $operation === 'read' ? $compliance->canView($ctx) : $compliance->canManage($ctx);
                },
            ),
        ];
    }


    private function methodBinding(string $objectId, string $operation, string $kind): mixed
    {
        if ($this->app === null) {
            return 'governance.method.' . $kind;
        }
        return function (array $params, Request $request, EvaluationContext $context, PolicyDecisionResult $decision) use ($objectId, $operation, $kind): Response {
            unset($decision);
            $model = $this->app->appModels->get('governance');
            $object = $model?->objects[$objectId] ?? null;
            $method = $object?->methods[$operation] ?? null;
            if ($object !== null && $method !== null && $method->query !== null) {
                $this->app->appModelQueryCompiler->compileQuery($object, $method, $context, $request->query);
            }
            $ctx = $this->app->auth->requireContext();
            return $this->dispatchMethodKind($kind, $ctx, $request, $params);
        };
    }

    private function explicitBinding(string $id): mixed
    {
        if ($this->app === null) {
            return 'governance.route.' . $id;
        }
        return function (array $params, Request $request, ?AuthContextDTO $ctx, $definition, $model) use ($id): Response {
            unset($ctx, $definition, $model);
            return $this->dispatchRouteId($id, $request);
        };
    }

    private function dispatchRouteId(string $id, Request $request): Response
    {
        $controller = new \TinyTickets\Controllers\PrivacyController($this->app->privacy, $this->app->privacyRequests);
        return match ($id) {
            'privacy_unsubscribe' => $controller->unsubscribe($request),
            'privacy_request_options' => $controller->requestOptions($request),
            'privacy_request_submit' => $controller->submitRequest($request),
            'privacy_request_status' => $controller->requestStatus($request),
            'privacy_request_verify' => $controller->verifyRequest($request),
            'privacy_request_export' => $controller->downloadRequestExport($request),
            default => throw new \RuntimeException('Unknown Governance public route: ' . $id),
        };
    }

    private function dispatchMethodKind(string $kind, AuthContextDTO $ctx, Request $request, array $params): Response
    {
        $app = $this->app;
        $id = (string) ($params['id'] ?? '');
        $objectType = (string) ($params['objectType'] ?? '');
        $input = $request->json();
        $data = static fn (mixed $value, int $status = 200): Response => Response::json(['data' => $value], $status);
        $bool = static fn (string $key): bool => filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
        return match ($kind) {
            'privacy.list' => $data($app->privacyRequests->listRequests($ctx, $request->query)),
            'privacy.read' => $data($app->privacyRequests->showRequest($ctx, $id)),
            'privacy.update' => $data($app->privacyRequests->update($ctx, $id, $input)),
            'privacy.verify' => $data($app->privacyRequests->manualVerify($ctx, $id, $input)),
            'privacy.prepare_export' => $data($app->privacyRequests->prepareExport($ctx, $id, $input)),
            'download.privacy_export' => (static function () use ($app, $ctx, $id): Response {
                $result = $app->privacyRequests->downloadExportStaff($ctx, $id);
                return new Response(200, [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
                ], $result['content']);
            })(),
            'privacy.erasure_preview' => $data($app->privacyRequests->erasurePreview($ctx, $id)),
            'privacy.erasure_execute' => $data($app->privacyRequests->executeErasure($ctx, $id, $input)),
            'privacy.links' => $data($app->privacyRequests->linkPreview($ctx, $id)),
            'lifecycle.read' => $data($app->dataLifecycleService->overview($ctx)),
            'lifecycle.run' => $data($app->dataLifecycleService->run($ctx, $input)),
            'lifecycle.restore_drawer' => $data($app->dataLifecycleService->restoreDrawer($ctx, $id, $bool('dryRun'))),
            'lifecycle.restore_stage1' => $data($app->dataLifecycleService->restoreStage1Entry($ctx, $objectType, $id, $bool('dryRun'))),
            'lifecycle.restore_stage2' => $data($app->dataLifecycleService->restoreStage2($ctx, $id, $bool('dryRun'))),
            'lifecycle_policy.update' => $data($app->dataLifecycleService->updatePolicy($ctx, $objectType, $input)),
            'lifecycle_approval.list' => (static function () use ($app, $ctx, $request, $data): Response {
                $app->dataLifecycleService->requireView($ctx);
                return $data(['approvals' => $app->dataLifecycleService->approvals($ctx->tenant->id, $request->queryString('status'))]);
            })(),
            'lifecycle_approval.create' => $data($app->dataLifecycleService->requestApproval($ctx, $input), 201),
            'lifecycle_approval.decide' => $data($app->dataLifecycleService->decideApproval($ctx, $id, $input)),
            'lifecycle_hold.create' => $data($app->dataLifecycleService->createHold($ctx, $input), 201),
            'lifecycle_hold.release' => $data($app->dataLifecycleService->releaseHold($ctx, $id, $input)),
            'compliance.read' => $data($app->governanceComplianceService->overview($ctx)),
            'compliance.update_settings' => $data($app->governanceComplianceService->updateSettings($ctx, $input)),
            'framework.mappings' => (static function () use ($app, $ctx, $request, $data): Response {
                $app->governanceComplianceService->requireView($ctx);
                return $data(['mappings' => $app->governanceComplianceService->mappings($ctx->tenant->id, $request->queryString('frameworkId'), $request->queryString('ref'))]);
            })(),
            'template.list' => (static function () use ($app, $ctx, $request, $data): Response {
                $app->governanceComplianceService->requireView($ctx);
                return $data([
                    'frameworks' => $app->governanceComplianceService->frameworks($ctx->tenant->id),
                    'templates' => $app->governanceComplianceService->templates($ctx, $request->query),
                    'settings' => $app->governanceComplianceService->settings($ctx->tenant->id),
                ]);
            })(),
            'template.create' => $data($app->governanceComplianceService->createTemplate($ctx, $input), 201),
            'template.versions' => (static function () use ($app, $ctx, $id, $data): Response {
                $app->governanceComplianceService->requireView($ctx);
                return $data(['versions' => $app->governanceComplianceService->templateVersions($ctx, $id)]);
            })(),
            'template.create_version' => $data($app->governanceComplianceService->createTemplateVersion($ctx, $id, $input), 201),
            'assessment.list' => $data($app->governanceComplianceService->listAssessments($ctx, $request->query)),
            'assessment.create' => $data($app->governanceComplianceService->createAssessment($ctx, $input), 201),
            'assessment.read' => $data($app->governanceComplianceService->showAssessment($ctx, $id)),
            'assessment.save_answers' => $data($app->governanceComplianceService->saveAnswers($ctx, $id, $input)),
            'assessment.submit' => $data($app->governanceComplianceService->submitAssessment($ctx, $id)),
            'assessment.review' => $data($app->governanceComplianceService->reviewAssessment($ctx, $id, $input)),
            'assessment.withdraw' => $data($app->governanceComplianceService->withdrawAssessment($ctx, $id, $input)),
            'assessment.extend' => $data($app->governanceComplianceService->extendAssessment($ctx, $id, $input)),
            'assessment.assign' => $data($app->governanceComplianceService->assignAssessment($ctx, $id, $input)),
            'assessment.upload_evidence' => (static function () use ($app, $ctx, $id, $request, $data): Response {
                $file = $request->file('file');
                if ($file === null) {
                    throw HttpException::validation(['file' => 'Choose an evidence file to upload.']);
                }
                return $data($app->governanceComplianceService->uploadEvidence($ctx, $id, $file, ['title' => $request->formValue('title')]), 201);
            })(),
            'assessment.migrate_2022' => $data($app->governanceComplianceService->migrateAssessmentTo2022($ctx, $id, $input), 201),
            'obligation.list' => $data($app->governanceComplianceService->listObligations($ctx, $request->query)),
            'obligation.create' => $data($app->governanceComplianceService->createObligation($ctx, $input), 201),
            'obligation.clocks' => $data($app->governanceComplianceService->obligationClockPlan($ctx, $id, $request->query)),
            'obligation.acknowledge' => $data($app->governanceComplianceService->acknowledgeObligation($ctx, $id, $input)),
            'obligation.update' => $data($app->governanceComplianceService->updateObligation($ctx, $id, $input)),
            'obligation.delete' => $data($app->governanceComplianceService->deleteObligation($ctx, $id)),
            'finding.list' => $data($app->governanceComplianceService->listFindings($ctx, $request->query)),
            'finding.create' => $data($app->governanceComplianceService->createFinding($ctx, $input), 201),
            'finding.update' => $data($app->governanceComplianceService->updateFinding($ctx, $id, $input)),
            'finding.create_improvement' => $data($app->governanceComplianceService->createImprovementFromFinding($ctx, $id), 201),
            'finding.create_task' => $data($app->governanceComplianceService->createTaskFromFinding($ctx, $id, $input), 201),
            'schedule.list' => $data($app->governanceComplianceService->listSchedules($ctx)),
            'schedule.create' => $data($app->governanceComplianceService->createSchedule($ctx, $input), 201),
            'schedule.update' => $data($app->governanceComplianceService->updateSchedule($ctx, $id, $input)),
            'schedule.presets' => $data(['presets' => $app->governanceComplianceService->schedulePresets($ctx->tenant->id)]),
            'schedule.apply_preset' => $data($app->governanceComplianceService->applySchedulePreset($ctx, $id, $input), 201),
            'schedule.run' => $data($app->governanceComplianceService->runSchedules($ctx, $input)),
            'dossier.list' => $data($app->governanceComplianceService->serviceDossiers($ctx)),
            'dossier.read' => $data($app->governanceComplianceService->serviceDossier($ctx, $id)),
            'dossier.review_pack' => $data($app->governanceComplianceService->managementReviewPack($ctx, $id)),
            'download.review_pack_pdf' => (static function () use ($app, $ctx, $id): Response {
                $result = $app->governanceComplianceService->managementReviewPackPdf($ctx, $id);
                $bytes = (string) $result['bytes'];
                $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $result['filename']) ?: 'management-review-pack.pdf';
                return new Response(200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Length' => (string) strlen($bytes),
                    'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-store',
                ], $bytes);
            })(),
            'evidence.read' => $data($app->governanceComplianceService->evidenceManifest($ctx, $id)),
            'download.evidence_bundle' => (static function () use ($app, $ctx, $id, $params): Response {
                $payload = $app->governanceComplianceService->evidenceManifest($ctx, $id);
                $bytes = (string) json_encode($payload['bundle'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $filename = 'governance-evidence-' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($params['id'] ?? 'manifest')) . '.json';
                return new Response(200, [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Content-Length' => (string) strlen($bytes),
                    'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-store',
                ], $bytes);
            })(),
            'audit.compliance' => $data($app->governanceComplianceService->auditLog($ctx, $request->query)),
            'audit.ledger' => $data($app->governanceLedgerService->overview($ctx, $request->query)),
            'download.audit_export' => (static function () use ($app, $ctx, $request): Response {
                $format = strtolower(trim((string) $request->queryString('format', 'json')));
                if ($format === '') {
                    $format = 'json';
                }
                if (!in_array($format, ['json', 'csv'], true)) {
                    throw HttpException::validation(['format' => 'Choose JSON or CSV export format.']);
                }
                $export = $format === 'csv'
                    ? $app->governanceLedgerService->exportCsv($ctx, $request->query)
                    : $app->governanceLedgerService->exportBundle($ctx, $request->query);
                $bytes = (string) $export['content'];
                $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $export['filename']) ?: 'governance-audit-export';
                return new Response(200, [
                    'Content-Type' => (string) ($export['contentType'] ?? ($format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8')),
                    'Content-Length' => (string) strlen($bytes),
                    'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-store',
                ], $bytes);
            })(),
            default => throw new \RuntimeException('Unknown Governance AppModel handler: ' . $kind),
        };
    }

    public function exportTransferBlueprint(App $app, string $tenantId): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'governanceLifecyclePolicies' => $app->dataLifecycleService->exportPoliciesForTenant($tenantId),
            'governanceAssessmentTemplates' => $app->governanceComplianceService->exportTemplatesForTenant($tenantId),
            'governanceObligations' => $app->governanceComplianceService->exportObligationsForTenant($tenantId),
            'governanceSettings' => $app->governanceComplianceService->exportSettingsForTenant($tenantId),
        ], []);
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'privacyRequests' => $app->privacyRequests->exportForTenant($tenantId),
            'privacyRestrictions' => $app->privacy->exportRestrictionsForTenant($tenantId),
        ], []);
    }


    public function importTransferBlueprint(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $userMap = &$maps['user'];
        $assetMap = &$maps['asset'];
        if (is_array($sections['governanceLifecyclePolicies'] ?? null)) {
            $counts['governanceLifecyclePolicies'] = $app->dataLifecycleService->importPolicies($realTarget, $sections['governanceLifecyclePolicies'], $dry);
        }
        if (is_array($sections['governanceAssessmentTemplates'] ?? null)) {
            $counts['governanceAssessmentTemplates'] = $app->governanceComplianceService->importTemplates($realTarget, $sections['governanceAssessmentTemplates'], $dry);
        }
        if (is_array($sections['governanceSettings'] ?? null)) {
            $counts['governanceSettings'] = $app->governanceComplianceService->importSettings($realTarget, $sections['governanceSettings'], $dry);
        }
        if (is_array($sections['governanceObligations'] ?? null)) {
            $obligationRows = [];
            foreach ($sections['governanceObligations'] as $rawObligation) {
                if (!is_array($rawObligation)) {
                    continue;
                }
                $rawObligation['evidenceOwnerId'] = $this->mapId($rawObligation['evidenceOwnerId'] ?? null, $userMap);
                $rawObligation['serviceIds'] = $this->mapList($rawObligation['serviceIds'] ?? [], $assetMap);
                $obligationRows[] = $rawObligation;
            }
            $counts['governanceObligations'] = $app->governanceComplianceService->importObligations($realTarget, $obligationRows, $dry);
        }
    }

    public function importTransferTransactions(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        if (!($ctx->full && $ctx->includeTransactions)) {
            return;
        }
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $counts['privacyRequests'] = $app->privacyRequests->importForTenant(
            is_array($sections['privacyRequests'] ?? null) ? array_values(array_filter($sections['privacyRequests'], 'is_array')) : [],
            $realTarget,
            $maps['user'],
            $dry
        );
        $counts['privacyRestrictions'] = $app->privacy->importRestrictionsForTenant(
            is_array($sections['privacyRestrictions'] ?? null) ? array_values(array_filter($sections['privacyRestrictions'], 'is_array')) : [],
            $realTarget,
            $dry
        );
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
