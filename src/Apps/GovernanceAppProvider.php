<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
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
final class GovernanceAppProvider extends AbstractAppRuntimeProvider
{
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
        return [new \TinyTickets\Modules\GovernanceModule()];
    }

    public function registerServices(App $app): void
    {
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
                permissions: ['read' => 'core:governance.view', 'manage' => 'core:governance.manage'],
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

}
