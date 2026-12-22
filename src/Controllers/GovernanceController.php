<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DataLifecycleService;
use TinyTickets\Services\GovernanceComplianceService;
use TinyTickets\Services\GovernanceLedgerService;

/** Governance app control-plane endpoints: lifecycle/archive, holds, compliance assessments and service dossiers. */
final class GovernanceController
{
    public function __construct(
        private readonly DataLifecycleService $lifecycle,
        private readonly GovernanceComplianceService $compliance,
        private readonly GovernanceLedgerService $ledger,
        private readonly AuthService $auth,
    ) {
    }

    public function lifecycle(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->overview($this->auth->requireContext())]);
    }

    public function updatePolicy(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->lifecycle->updatePolicy(
            $this->auth->requireContext(),
            (string) ($params['objectType'] ?? ''),
            $request->json()
        )]);
    }

    public function runLifecycle(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->run($this->auth->requireContext(), $request->json())]);
    }

    public function restoreDrawer(Request $request, array $params): Response
    {
        $body = $request->json();
        $dryRun = filter_var($body['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Response::json(['data' => $this->lifecycle->restoreDrawer($this->auth->requireContext(), (string) ($params['id'] ?? ''), $dryRun)]);
    }

    public function restoreStage2(Request $request, array $params): Response
    {
        $body = $request->json();
        $dryRun = filter_var($body['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Response::json(['data' => $this->lifecycle->restoreStage2($this->auth->requireContext(), (string) ($params['id'] ?? ''), $dryRun)]);
    }

    public function restoreStage1(Request $request, array $params): Response
    {
        $body = $request->json();
        $dryRun = filter_var($body['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Response::json(['data' => $this->lifecycle->restoreStage1Entry(
            $this->auth->requireContext(),
            (string) ($params['objectType'] ?? ''),
            (string) ($params['id'] ?? ''),
            $dryRun
        )]);
    }

    public function approvals(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $this->lifecycle->requireView($ctx);
        return Response::json(['data' => ['approvals' => $this->lifecycle->approvals($ctx->tenant->id, $request->queryString('status'))]]);
    }

    public function requestApproval(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->requestApproval($this->auth->requireContext(), $request->json())], 201);
    }

    public function decideApproval(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->lifecycle->decideApproval($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function createHold(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->createHold($this->auth->requireContext(), $request->json())], 201);
    }

    public function releaseHold(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->lifecycle->releaseHold($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function compliance(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->overview($this->auth->requireContext())]);
    }

    public function updateComplianceSettings(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->updateSettings($this->auth->requireContext(), $request->json())]);
    }

    public function complianceTemplates(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $this->compliance->requireView($ctx);
        return Response::json(['data' => [
            'frameworks' => $this->compliance->frameworks($ctx->tenant->id),
            'templates' => $this->compliance->templates($ctx, $request->query),
            'settings' => $this->compliance->settings($ctx->tenant->id),
        ]]);
    }

    public function complianceMappings(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $this->compliance->requireView($ctx);
        return Response::json(['data' => ['mappings' => $this->compliance->mappings(
            $ctx->tenant->id,
            $request->queryString('frameworkId'),
            $request->queryString('ref')
        )]]);
    }

    public function createComplianceTemplate(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->createTemplate($this->auth->requireContext(), $request->json())], 201);
    }

    public function createComplianceTemplateVersion(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->createTemplateVersion($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function complianceTemplateVersions(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $this->compliance->requireView($ctx);
        return Response::json(['data' => ['versions' => $this->compliance->templateVersions($ctx, (string) ($params['id'] ?? ''))]]);
    }

    public function assessments(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->listAssessments($this->auth->requireContext(), $request->query)]);
    }

    public function createAssessment(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->createAssessment($this->auth->requireContext(), $request->json())], 201);
    }

    public function showAssessment(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->showAssessment($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function saveAssessmentAnswers(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->saveAnswers($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function submitAssessment(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->submitAssessment($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function reviewAssessment(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->reviewAssessment($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function withdrawAssessment(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->withdrawAssessment($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function extendAssessment(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->extendAssessment($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function assignAssessment(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->assignAssessment($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function uploadAssessmentEvidence(Request $request, array $params): Response
    {
        $file = $request->file('file');
        if ($file === null) {
            throw HttpException::validation(['file' => 'Choose an evidence file to upload.']);
        }
        return Response::json(['data' => $this->compliance->uploadEvidence(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            $file,
            ['title' => $request->formValue('title')]
        )], 201);
    }

    public function obligations(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->listObligations($this->auth->requireContext(), $request->query)]);
    }

    public function createObligation(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->createObligation($this->auth->requireContext(), $request->json())], 201);
    }

    public function updateObligation(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->updateObligation($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteObligation(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->deleteObligation($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function obligationClocks(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->obligationClockPlan($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->query)]);
    }

    public function acknowledgeObligation(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->acknowledgeObligation($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function managementReviewPack(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->managementReviewPack($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function managementReviewPackPdf(Request $request, array $params): Response
    {
        $result = $this->compliance->managementReviewPackPdf($this->auth->requireContext(), (string) ($params['id'] ?? ''));
        $bytes = (string) $result['bytes'];
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $result['filename']) ?: 'management-review-pack.pdf';
        return new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $bytes);
    }

    public function migrateAssessment2022(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->migrateAssessmentTo2022($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function findings(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->listFindings($this->auth->requireContext(), $request->query)]);
    }

    public function createFinding(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->createFinding($this->auth->requireContext(), $request->json())], 201);
    }

    public function updateFinding(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->updateFinding($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function createFindingImprovement(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->createImprovementFromFinding($this->auth->requireContext(), (string) ($params['id'] ?? ''))], 201);
    }

    public function createFindingTask(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->createTaskFromFinding($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function schedules(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->listSchedules($this->auth->requireContext())]);
    }

    public function createSchedule(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->createSchedule($this->auth->requireContext(), $request->json())], 201);
    }

    public function updateSchedule(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->updateSchedule($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function runSchedules(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->runSchedules($this->auth->requireContext(), $request->json())]);
    }

    public function schedulePresets(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => ['presets' => $this->compliance->schedulePresets($ctx->tenant->id)]]);
    }

    public function applySchedulePreset(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->applySchedulePreset(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            $request->json()
        )], 201);
    }

    public function serviceDossiers(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->serviceDossiers($this->auth->requireContext())]);
    }

    public function serviceDossier(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->serviceDossier($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function evidenceManifest(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->compliance->evidenceManifest($this->auth->requireContext(), (string) ($params['id'] ?? ''))]);
    }

    public function evidenceManifestBundle(Request $request, array $params): Response
    {
        $payload = $this->compliance->evidenceManifest($this->auth->requireContext(), (string) ($params['id'] ?? ''));
        $bytes = (string) json_encode($payload['bundle'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $filename = 'governance-evidence-' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string) ($params['id'] ?? 'manifest')) . '.json';
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $bytes);
    }

    public function auditLog(Request $request): Response
    {
        return Response::json(['data' => $this->compliance->auditLog($this->auth->requireContext(), $request->query)]);
    }

    public function audit(Request $request): Response
    {
        return Response::json(['data' => $this->ledger->overview($this->auth->requireContext(), $request->query)]);
    }

    public function auditExport(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $format = strtolower(trim((string) $request->queryString('format', 'json')));
        if ($format === '') {
            $format = 'json';
        }
        if (!in_array($format, ['json', 'csv'], true)) {
            throw HttpException::validation(['format' => 'Choose JSON or CSV export format.']);
        }
        $export = $format === 'csv'
            ? $this->ledger->exportCsv($ctx, $request->query)
            : $this->ledger->exportBundle($ctx, $request->query);
        $bytes = (string) $export['content'];
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $export['filename']) ?: 'governance-audit-export';
        return new Response(200, [
            'Content-Type' => (string) ($export['contentType'] ?? ($format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8')),
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], $bytes);
    }
}
