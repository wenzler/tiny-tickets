<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Domain\DomainEventSanitizer;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterLeaseDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterPlanDTO;
use TinyTickets\Dto\SkywriterPlanStepDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Durable, provider-neutral Skywriter plan orchestration. Plans are bounded
 * tenant records with dependency-aware steps, shared approval/lease/epoch
 * fencing, idempotent operation reuse, compensation/rollback and durable
 * resume through the core JobService. Core executes no shell/SSH/BPMN work:
 * each mutating step is a typed Skywriter provider operation.
 */
final class SkywriterPlanService
{
    public const JOB_TYPE = 'skywriter_plan_advance';

    private ?JobService $jobs = null;

    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterService $skywriter,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly UserNotificationService $userNotifications,
        private readonly TenantRepositoryInterface $tenants,
        private readonly bool $readOnly = false,
        private readonly ?ApprovalService $approvals = null,
    ) {
    }

    public function setJobService(JobService $jobs): void
    {
        $this->jobs = $jobs;
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        $plans = $this->config()['plans'] ?? [];
        return is_array($plans) ? $plans : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Skywriter plans cannot be changed.', 'read_only');
        }
    }

    private function assertControlPlaneReady(AuthContextDTO $ctx): void
    {
        $this->skywriter->assertControlPlaneAvailable($ctx);
    }

    private function assertCanPlan(AuthContextDTO $ctx, string $operation, ?SkywriterPlanDTO $plan = null, string $fallbackId = 'plans'): void
    {
        $object = $plan !== null
            ? SkywriterPolicies::planObject($plan->toArray())
            : ['id' => $fallbackId, 'tenantId' => $ctx->tenant->id];
        if (!$this->authorization->can($ctx, 'skywriter_plan', $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' Skywriter plans.');
        }
    }

    private function findPlanOrFail(AuthContextDTO $ctx, string $id): SkywriterPlanDTO
    {
        $plan = $this->repo->findPlan($ctx->tenant->id, trim($id));
        if ($plan === null) {
            throw HttpException::notFound('Skywriter plan not found.', 'skywriter_plan_not_found');
        }
        return $plan;
    }

    /** @return array{type:string,id:string,reference:string,title:string,createdById:?string} */
    public function approvalParent(AuthContextDTO $ctx, string $planId): array
    {
        $plan = $this->findPlanOrFail($ctx, $planId);
        return [
            'type' => 'skywriter_plan',
            'id' => $plan->id,
            'reference' => $plan->type . ' ' . $plan->id,
            'title' => 'Skywriter plan ' . $plan->type . ($plan->resourceId !== '' ? ' on ' . $plan->resourceType . ' ' . $plan->resourceId : ''),
            'createdById' => $plan->requestedBy !== '' ? $plan->requestedBy : null,
        ];
    }

    /** @return array<string, mixed> */
    public function listPlans(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanPlan($ctx, 'read');
        $status = trim((string) ($filters['status'] ?? ''));
        $type = trim((string) ($filters['type'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->plansForTenant($ctx->tenant->id) as $plan) {
            if ($status !== '' && $plan->status !== $status) continue;
            if ($type !== '' && $plan->type !== $type) continue;
            if ($siteId !== '' && $plan->siteId !== $siteId) continue;
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [$plan->id, $plan->type, $plan->status, $plan->siteId, $plan->resourceType, $plan->resourceId, $plan->requestedByName]));
                if (!str_contains($haystack, $search)) continue;
            }
            $items[] = $this->planView($ctx, $plan);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['status' => $status, 'type' => $type, 'siteId' => $siteId, 'search' => $search],
            'permissions' => [
                'canCreate' => $this->authorization->can($ctx, 'skywriter_plan', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id]),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function showPlan(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $this->assertCanPlan($ctx, 'read', $plan, $plan->id);
        return $this->planView($ctx, $plan);
    }

    /** @return array<string, mixed> */
    public function previewPlan(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertCanPlan($ctx, 'create');
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_PLANS);
        $normalized = $this->validatePlanInput($ctx, $input);
        return $this->previewView($ctx, $normalized, $input);
    }

    /** @return array<string, mixed> */
    public function createPlan(AuthContextDTO $ctx, array $input, bool $skipAuthorization = false): array
    {
        $this->requireEnabled($ctx);
        if (!$skipAuthorization) $this->assertCanPlan($ctx, 'create');
        $this->skywriter->requireProviderFeature($ctx, SkywriterProviderContract::FEATURE_PLANS);
        $dryRun = $this->boolInput($input['dryRun'] ?? false);
        $normalized = $this->validatePlanInput($ctx, $input);
        if ($dryRun) {
            return $this->previewView($ctx, $normalized, $input);
        }
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $tenantId = $ctx->tenant->id;
        $maxPlans = max(1, min(1000, (int) ($this->settings()['maxPlansPerTenant'] ?? 100)));
        if (count($this->repo->plansForTenant($tenantId)) >= $maxPlans) {
            throw HttpException::conflict('This tenant has reached the maximum number of Skywriter plans.', 'plan_limit_exceeded', ['maxPlans' => $maxPlans]);
        }
        $window = $normalized['maintenanceWindow'];
        $windowCheck = $this->maintenanceWindowStatus($window);
        if ($windowCheck['blocked']) {
            throw HttpException::conflict($windowCheck['message'], (string) $windowCheck['code'], ['maintenanceWindow' => $window]);
        }
        $now = Dates::now();
        $plan = new SkywriterPlanDTO(
            id: Ids::new('swplan'),
            tenantId: $tenantId,
            type: $normalized['type'],
            siteId: $normalized['siteId'],
            resourceType: $normalized['resourceType'],
            resourceId: $normalized['resourceId'],
            status: 'planned',
            desiredGeneration: $normalized['desiredGeneration'],
            dryRun: false,
            requestedBy: $ctx->actorId() ?? '',
            requestedByName: $ctx->actorName(),
            input: $normalized['input'],
            rollbackOnFailure: $normalized['rollbackOnFailure'],
            maintenanceWindow: $window,
            steps: $normalized['steps'],
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->savePlan($plan);
        $this->publish($ctx, 'plan.requested', $this->planEventPayload($plan), 'plan-requested-' . $plan->id);
        $gate = $this->planGate($plan->type);
        if ($gate['requireApproval'] === true) {
            $plan->status = 'awaiting_approval';
            $plan->updatedAt = Dates::now();
            if ($this->approvals !== null) {
                $chains = $this->config()['approvalChains'] ?? [];
                $chain = is_array($chains['plan'] ?? null) ? $chains['plan'] : (is_array($chains['default'] ?? null) ? $chains['default'] : []);
                $steps = is_array($chain['steps'] ?? null) && $chain['steps'] !== []
                    ? $chain['steps']
                    : [['name' => 'Skywriter approver', 'approverType' => 'role', 'approverId' => 'app:skywriter:approver']];
                $created = $this->approvals->create($ctx, [
                    'parentType' => 'skywriter_plan',
                    'parentId' => $plan->id,
                    'chainName' => trim((string) ($chain['chainName'] ?? 'Skywriter plan approval')) ?: 'Skywriter plan approval',
                    'title' => trim((string) ($chain['title'] ?? ('Skywriter ' . str_replace('_', ' ', $plan->type) . ' plan approval')))
                        ?: ('Skywriter ' . str_replace('_', ' ', $plan->type) . ' plan approval'),
                    'mode' => trim((string) ($chain['mode'] ?? 'single')) ?: 'single',
                    'steps' => $steps,
                ], true);
                $plan->approvalId = (string) ($created['approval']['id'] ?? '');
            }
            $this->repo->savePlan($plan);
            $this->publish($ctx, 'plan.approval_requested', $this->planEventPayload($plan) + ['approvalId' => $plan->approvalId], 'plan-approval-requested-' . $plan->id . '-' . $plan->approvalId);
            $view = $this->planView($ctx, $plan);
            $view['requiresApproval'] = true;
            return $view;
        }
        $this->publish($ctx, 'plan.planned', $this->planEventPayload($plan), 'plan-planned-' . $plan->id);
        $leaseToken = '';
        $view = $this->advancePlanInternal($ctx, $plan, $leaseToken);
        if ($leaseToken !== '') {
            $view['leaseToken'] = $leaseToken;
        }
        return $view;
    }

    /** @return array<string, mixed> */
    public function decidePlanApproval(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $canManage = $this->authorization->can($ctx, 'skywriter_plan', 'manage', SkywriterPolicies::planObject($plan->toArray()));
        $canApprove = $ctx->tokenAllows('app:skywriter:approve') && $ctx->can('app:skywriter:approve')
            && $this->authorization->can($ctx, 'skywriter_plan', 'approve', SkywriterPolicies::planObject($plan->toArray()));
        if (!$canManage && !$canApprove) {
            throw HttpException::forbidden('You do not have permission to manage or approve Skywriter plans.');
        }
        if ($plan->approvalId === '') {
            throw HttpException::conflict('This Skywriter plan has no approval request.', 'approval_not_found');
        }
        if ($this->approvals === null) {
            throw new HttpException(503, 'approval_service_unavailable', 'The shared approval service is not available.');
        }
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw HttpException::validation(['action' => 'Select approve or reject.']);
        }
        $note = trim((string) ($input['note'] ?? $input['decisionNote'] ?? ''));
        if ($action === 'reject' && mb_strlen($note) < 3) {
            throw HttpException::validation(['note' => 'Enter a short reason for rejecting this approval.']);
        }
        $detail = $this->approvals->decide($ctx, $plan->approvalId, ['action' => $action, 'note' => $note]);
        $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
        $status = (string) ($approval['status'] ?? 'pending');
        $now = Dates::now();
        $leaseToken = '';
        if ($status === 'approved') {
            if ($plan->status === 'awaiting_approval') {
                $plan->status = 'planned';
            }
            $plan->error = '';
            $plan->updatedAt = $now;
            $this->publish($ctx, 'plan.approved', $this->planEventPayload($plan), 'plan-approved-' . $plan->id);
            $this->repo->savePlan($plan);
            $view = $this->advancePlanInternal($ctx, $plan, $leaseToken);
        } elseif ($status === 'rejected') {
            $plan->status = 'cancelled';
            $plan->error = 'Approval rejected.';
            $plan->completedAt = $now;
            $plan->updatedAt = $now;
            foreach ($plan->steps as $step) {
                if (in_array($step->status, ['pending', 'ready'], true)) {
                    $step->status = 'cancelled';
                    $step->completedAt = $now;
                    $step->updatedAt = $now;
                }
            }
            $this->repo->savePlan($plan);
            $this->publish($ctx, 'plan.cancelled', $this->planEventPayload($plan), 'plan-rejected-' . $plan->id);
            $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
            $view = $this->planView($ctx, $plan);
        } else {
            $plan->updatedAt = $now;
            $this->repo->savePlan($plan);
            $view = $this->planView($ctx, $plan);
        }
        if ($leaseToken !== '') {
            $view['leaseToken'] = $leaseToken;
        }
        return ['plan' => $view, 'approval' => $approval];
    }

    /** @return array<string, mixed> */
    public function pausePlan(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $this->assertCanPlan($ctx, 'pause', $plan, $plan->id);
        if (!in_array($plan->status, ['planned', 'awaiting_approval', 'leased', 'running'], true)) {
            throw HttpException::conflict('Only planned, leased or running Skywriter plans can be paused.', 'invalid_plan_status', ['status' => $plan->status]);
        }
        $plan->pausedFromStatus = $plan->status;
        $plan->status = 'paused';
        $plan->updatedAt = Dates::now();
        $this->repo->savePlan($plan);
        $this->publish($ctx, 'plan.paused', $this->planEventPayload($plan), 'plan-paused-' . $plan->id . '-' . $plan->updatedAt);
        $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
        return $this->planView($ctx, $plan);
    }

    /** @return array<string, mixed> */
    public function resumePlan(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $this->assertCanPlan($ctx, 'resume', $plan, $plan->id);
        if ($plan->status !== 'paused') {
            throw HttpException::conflict('Only paused Skywriter plans can be resumed.', 'invalid_plan_status', ['status' => $plan->status]);
        }
        $restore = $plan->pausedFromStatus ?? 'planned';
        $plan->pausedFromStatus = null;
        $plan->status = in_array($restore, ['planned', 'awaiting_approval', 'leased', 'running'], true) ? $restore : 'planned';
        $plan->updatedAt = Dates::now();
        $this->repo->savePlan($plan);
        $this->publish($ctx, 'plan.resumed', $this->planEventPayload($plan), 'plan-resumed-' . $plan->id . '-' . $plan->updatedAt);
        $leaseToken = '';
        $view = $this->advancePlanInternal($ctx, $plan, $leaseToken);
        if ($leaseToken !== '') {
            $view['leaseToken'] = $leaseToken;
        }
        return $view;
    }

    /** @return array<string, mixed> */
    public function cancelPlan(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $this->assertCanPlan($ctx, 'cancel', $plan, $plan->id);
        if (in_array($plan->status, ['succeeded', 'failed', 'cancelled', 'rolling_back', 'rolled_back'], true)) {
            throw HttpException::conflict('This Skywriter plan cannot be cancelled in its current state.', 'invalid_plan_status', ['status' => $plan->status]);
        }
        $now = Dates::now();
        $cancelledSteps = [];
        foreach ($plan->steps as $step) {
            if (in_array($step->status, ['pending', 'ready'], true)) {
                $step->status = 'cancelled';
                $step->completedAt = $now;
                $step->updatedAt = $now;
                $cancelledSteps[] = $step->key;
            } elseif ($step->status === 'running' && $step->operationId !== '') {
                try {
                    $this->skywriter->cancelPlanStepOperation($ctx, $step->operationId);
                } catch (\Throwable) {
                    // Explicitly leave the step cancelled; provider reconciliation observes the desired state.
                }
                $step->status = 'cancelled';
                $step->completedAt = $now;
                $step->updatedAt = $now;
                $step->result = ($step->result ?: []) + ['cancelledByPlan' => true];
                $cancelledSteps[] = $step->key;
                $this->publish($ctx, 'plan.step_cancelled', $this->stepEventPayload($plan, $step), 'plan-step-cancelled-' . $plan->id . '-' . $step->id);
            }
        }
        if ($plan->approvalId !== '' && $this->approvals !== null) {
            try {
                $this->approvals->cancel($ctx, $plan->approvalId, ['note' => 'Plan cancelled.']);
            } catch (\Throwable) {
                // Approval may already be decided or cancelled.
            }
        }
        $plan->status = 'cancelled';
        $plan->completedAt = $now;
        $plan->updatedAt = $now;
        $plan->error = '';
        $plan->result = [
            'desiredState' => 'cancelled',
            'completedStepKeys' => $this->stepKeysWithStatus($plan, ['succeeded']),
            'cancelledStepKeys' => $cancelledSteps,
        ];
        $this->repo->savePlan($plan);
        $this->releasePlanLease($ctx, $plan, 'plan_cancelled');
        $this->publish($ctx, 'plan.cancelled', $this->planEventPayload($plan), 'plan-cancelled-' . $plan->id . '-' . $now);
        $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
        return $this->planView($ctx, $plan);
    }

    /** @return array<string, mixed> */
    public function retryPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $this->assertCanPlan($ctx, 'retry', $plan, $plan->id);
        if ($plan->status !== 'failed') {
            throw HttpException::conflict('Only failed Skywriter plans can be retried.', 'invalid_plan_status', ['status' => $plan->status]);
        }
        $failed = null;
        foreach ($plan->steps as $step) {
            if ($step->compensationForStepId === '' && $step->status === 'failed') {
                $failed = $step;
                break;
            }
        }
        if ($failed === null) {
            throw HttpException::conflict('This Skywriter plan has no retryable failed step.', 'plan_no_failed_step');
        }
        if (!$failed->retryable) {
            throw HttpException::conflict('The failed Skywriter plan step is not retryable.', 'plan_step_not_retryable', ['stepKey' => $failed->key]);
        }
        if ($failed->attempts >= $failed->maxAttempts) {
            throw HttpException::conflict('The failed Skywriter plan step has reached its retry limit.', 'plan_step_retry_limit', ['stepKey' => $failed->key, 'attempts' => $failed->attempts, 'maxAttempts' => $failed->maxAttempts]);
        }
        $now = Dates::now();
        $failed->status = 'ready';
        $failed->error = '';
        $failed->completedAt = null;
        $failed->updatedAt = $now;
        $failed->result = [];
        $failed->checkpoint = ($failed->checkpoint ?: []) + ['lastRetryAt' => $now, 'retryRequestedBy' => $ctx->actorId() ?? '', 'retryNote' => trim((string) ($input['note'] ?? ''))];
        $plan->status = 'planned';
        $plan->error = '';
        $plan->completedAt = null;
        $plan->updatedAt = $now;
        $plan->result = [];
        $this->repo->savePlan($plan);
        $this->publish($ctx, 'plan.retried', $this->planEventPayload($plan) + ['stepKey' => $failed->key], 'plan-retried-' . $plan->id . '-' . $failed->id . '-a' . $failed->attempts);
        $leaseToken = '';
        $view = $this->advancePlanInternal($ctx, $plan, $leaseToken);
        if ($leaseToken !== '') {
            $view['leaseToken'] = $leaseToken;
        }
        return $view;
    }

    /** @return array<string, mixed> */
    public function rollbackPlan(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertControlPlaneReady($ctx);
        $plan = $this->findPlanOrFail($ctx, $id);
        $this->assertCanPlan($ctx, 'rollback', $plan, $plan->id);
        if (in_array($plan->status, ['draft', 'planned', 'awaiting_approval', 'leased', 'rolling_back', 'rolled_back'], true)) {
            throw HttpException::conflict('This Skywriter plan cannot be rolled back in its current state.', 'invalid_plan_status', ['status' => $plan->status]);
        }
        $this->planGate($plan->type, 'rollback');
        $compensationSteps = array_values(array_filter($plan->steps, static fn (SkywriterPlanStepDTO $step): bool => $step->compensationForStepId !== ''));
        if ($compensationSteps === []) {
            throw HttpException::conflict('This Skywriter plan has no compensation steps configured.', 'plan_no_compensation_steps');
        }
        $reason = trim((string) ($input['reason'] ?? '')) ?: 'Manual rollback requested.';
        $this->startRollbackInternal($ctx, $plan, $reason, false);
        return $this->planView($ctx, $plan);
    }

    /** @return array<string, mixed> */
    public function advanceFromJob(string $tenantId, string $planId): array
    {
        $plan = $this->repo->findPlan($tenantId, $planId);
        if ($plan === null) {
            return ['planId' => $planId, 'status' => 'not_found', 'advanced' => false];
        }
        if (in_array($plan->status, ['paused', 'succeeded', 'failed', 'cancelled', 'rolled_back', 'awaiting_approval'], true)) {
            return ['planId' => $plan->id, 'status' => $plan->status, 'advanced' => false];
        }
        $ctx = $this->systemContext($tenantId);
        try {
            $leaseToken = '';
            $view = $this->advancePlanInternal($ctx, $plan, $leaseToken);
            return ['planId' => $plan->id, 'status' => (string) ($view['status'] ?? $plan->status), 'advanced' => true];
        } catch (\Throwable $e) {
            $fresh = $this->repo->findPlan($tenantId, $planId) ?? $plan;
            $fresh->status = 'failed';
            $fresh->error = $this->safeError($e instanceof HttpException ? $e->getMessage() : 'Skywriter plan advance failed.');
            $fresh->completedAt = Dates::now();
            $fresh->updatedAt = Dates::now();
            $this->repo->savePlan($fresh);
            $this->releasePlanLease($ctx, $fresh, 'plan_advance_failed');
            $this->publish($ctx, 'plan.failed', $this->planEventPayload($fresh), 'plan-failed-' . $fresh->id . '-' . $fresh->updatedAt);
            return ['planId' => $fresh->id, 'status' => $fresh->status, 'advanced' => false, 'error' => $fresh->error];
        }
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function ingestProviderPlanCallback(AuthContextDTO $ctx, array $payload): array
    {
        $planId = trim((string) ($payload['planId'] ?? ''));
        if ($planId === '') {
            throw HttpException::validation(['planId' => 'Enter the Skywriter plan identifier.']);
        }
        $plan = $this->findPlanOrFail($ctx, $planId);
        $step = null;
        $stepKey = trim((string) ($payload['stepKey'] ?? ''));
        $stepId = trim((string) ($payload['stepId'] ?? ''));
        if ($stepKey !== '') $step = $plan->findStep($stepKey);
        if ($step === null && $stepId !== '') $step = $plan->findStep($stepId);
        if ($step === null) {
            throw HttpException::validation(['stepKey' => 'Choose an existing Skywriter plan step.']);
        }
        if ($plan->leaseId !== '') {
            $lease = $this->repo->findLease($plan->tenantId, $plan->leaseId);
            $payloadLeaseId = trim((string) ($payload['leaseId'] ?? ''));
            if ($lease === null || $payloadLeaseId !== $lease->id) {
                throw HttpException::conflict('The provider callback lease does not match the active plan lease.', 'lease_mismatch', ['leaseId' => $payloadLeaseId]);
            }
            $leaseToken = trim((string) ($payload['leaseToken'] ?? ''));
            if ($leaseToken === '' || !hash_equals($lease->tokenHash, hash('sha256', $leaseToken))) {
                throw HttpException::forbidden('The provider callback lease token is invalid.', 'lease_token_invalid', ['leaseId' => $lease->id]);
            }
            $payloadEpoch = array_key_exists('epoch', $payload) ? (int) $payload['epoch'] : 0;
            if ($payloadEpoch !== $lease->epoch || $lease->epoch !== $plan->epoch) {
                throw HttpException::conflict('The provider callback epoch is stale or does not match the active plan lease.', 'stale_epoch', [
                    'leaseEpoch' => $lease->epoch, 'planEpoch' => $plan->epoch, 'payloadEpoch' => $payloadEpoch,
                ]);
            }
            if ($lease->status !== 'active' || ($lease->expiresAt !== '' && strtotime($lease->expiresAt) <= time())) {
                throw HttpException::conflict('The Skywriter plan lease is not active.', 'lease_expired', ['leaseId' => $lease->id]);
            }
        }
        if (array_key_exists('desiredGeneration', $payload)) {
            $received = max(0, (int) $payload['desiredGeneration']);
            if ($received > 0 && $received < $plan->desiredGeneration) {
                throw HttpException::conflict('The provider callback desired generation is older than the recorded plan state.', 'stale_generation', [
                    'latestDesiredGeneration' => $plan->desiredGeneration, 'receivedDesiredGeneration' => $received,
                ]);
            }
        }
        $rawStatus = strtolower(trim((string) ($payload['status'] ?? '')));
        $map = ['requested' => 'running', 'approved' => 'running', 'leased' => 'running', 'queued' => 'running', 'pending' => 'pending', 'ready' => 'ready'];
        $target = $map[$rawStatus] ?? $rawStatus;
        if (!in_array($target, SkywriterPlanStepDTO::STATUSES, true)) {
            throw HttpException::validation(['status' => 'Select a valid Skywriter plan step status.']);
        }
        $this->assertStepTransition($step, $target);
        $now = Dates::now();
        $step->status = $target;
        if ($target === 'running') {
            $step->startedAt = $step->startedAt ?: $now;
        }
        if (in_array($target, ['succeeded', 'failed', 'skipped', 'compensated', 'cancelled'], true)) {
            $step->completedAt = $now;
        }
        if (is_array($payload['result'] ?? null)) {
            $step->result = DomainEventSanitizer::sanitizePayload($payload['result']);
        }
        $error = trim((string) ($payload['error'] ?? ''));
        if ($error !== '') {
            $step->error = $this->safeError($error);
        }
        $step->checkpoint = ['providerCallback' => $target, 'receivedAt' => $now];
        $step->updatedAt = $now;
        $plan->updatedAt = $now;
        $this->repo->savePlan($plan);
        $this->publish($ctx, $this->stepEventName($target), $this->stepEventPayload($plan, $step), 'plan-step-' . $target . '-' . $plan->id . '-' . $step->id . '-' . $now);
        if ($target === 'failed' && $step->compensationForStepId === '') {
            $this->handleForwardFailure($ctx, $plan, $step, $step->error !== '' ? $step->error : 'Plan step failed.');
        } elseif ($plan->status === 'rolling_back') {
            $this->advanceRollbackInternal($ctx, $plan, '');
        } elseif (!in_array($plan->status, ['paused', 'cancelled', 'failed', 'rolled_back', 'succeeded'], true)) {
            $token = '';
            $this->advancePlanInternal($ctx, $plan, $token);
        }
        $fresh = $this->repo->findPlan($plan->tenantId, $plan->id) ?? $plan;
        return [
            'accepted' => true,
            'planId' => $fresh->id,
            'stepId' => $step->id,
            'stepKey' => $step->key,
            'stepStatus' => $step->status,
            'planStatus' => $fresh->status,
        ];
    }

    /** @param array<string, mixed> $payload */
    public function validateOperationCallback(AuthContextDTO $ctx, SkywriterOperationDTO $operation, string $status, array $payload): void
    {
        $match = $this->findPlanForOperation($operation->tenantId, $operation->id);
        if ($match === null) {
            return;
        }
        [$plan, $step] = $match;
        $payloadPlanId = trim((string) ($payload['planId'] ?? ''));
        if ($payloadPlanId !== '' && $payloadPlanId !== $plan->id) {
            throw HttpException::conflict('The provider callback plan does not match the operation plan.', 'plan_mismatch', ['planId' => $payloadPlanId, 'expectedPlanId' => $plan->id]);
        }
        $payloadStepId = trim((string) ($payload['stepId'] ?? ''));
        if ($payloadStepId !== '' && !in_array($payloadStepId, [$step->id, $step->key], true)) {
            throw HttpException::conflict('The provider callback step does not match the operation plan step.', 'plan_step_mismatch', ['stepId' => $payloadStepId, 'expectedStepId' => $step->id]);
        }
        $payloadStepKey = trim((string) ($payload['stepKey'] ?? ''));
        if ($payloadStepKey !== '' && !in_array($payloadStepKey, [$step->key, $step->id], true)) {
            throw HttpException::conflict('The provider callback step does not match the operation plan step.', 'plan_step_mismatch', ['stepKey' => $payloadStepKey, 'expectedStepKey' => $step->key]);
        }
        if ($plan->leaseId !== '' && array_key_exists('leaseId', $payload)) {
            $payloadLeaseId = trim((string) ($payload['leaseId'] ?? ''));
            if ($payloadLeaseId !== '' && $payloadLeaseId !== $plan->leaseId) {
                throw HttpException::conflict('The provider callback lease does not match the active plan lease.', 'lease_mismatch', ['leaseId' => $payloadLeaseId, 'expectedLeaseId' => $plan->leaseId]);
            }
        }
        if ($plan->epoch > 0 && array_key_exists('epoch', $payload)) {
            $payloadEpoch = (int) $payload['epoch'];
            if ($payloadEpoch !== $plan->epoch) {
                throw HttpException::conflict('The provider callback epoch is stale or does not match the active plan lease.', 'stale_epoch', [
                    'planEpoch' => $plan->epoch, 'payloadEpoch' => $payloadEpoch,
                ]);
            }
        }
        if (array_key_exists('desiredGeneration', $payload)) {
            $received = max(0, (int) $payload['desiredGeneration']);
            if ($received > 0 && $received < $plan->desiredGeneration) {
                throw HttpException::conflict('The provider callback desired generation is older than the recorded plan state.', 'stale_generation', [
                    'latestDesiredGeneration' => $plan->desiredGeneration, 'receivedDesiredGeneration' => $received,
                ]);
            }
        }
        $target = $this->operationStatusToStepStatus($status, $step);
        $this->assertStepTransition($step, $target);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function applyOperationCallback(AuthContextDTO $ctx, SkywriterOperationDTO $operation, string $status, array $payload): array
    {
        $match = $this->findPlanForOperation($operation->tenantId, $operation->id);
        if ($match === null) {
            return [];
        }
        [$plan] = $match;
        $step = $plan->findStepByOperation($operation->id);
        if ($step === null) {
            return [];
        }
        $target = $this->operationStatusToStepStatus($status, $step);
        $now = Dates::now();
        $step->status = $target;
        if ($step->startedAt === null || $step->startedAt === '') {
            $step->startedAt = $operation->startedAt ?? $now;
        }
        if (in_array($target, ['succeeded', 'failed', 'compensated', 'cancelled', 'skipped'], true)) {
            $step->completedAt = $operation->completedAt ?? $now;
        }
        $step->result = [
            'operationId' => $operation->id,
            'operationStatus' => $operation->status,
            'providerStatus' => $operation->providerStatus,
            'observedGeneration' => $operation->observedGeneration,
            'result' => $operation->result,
        ];
        if ($operation->error !== '') {
            $step->error = $this->safeError($operation->error);
        }
        $step->checkpoint = [
            'operationStatus' => $operation->status,
            'attempt' => $step->attempts,
            'updatedAt' => $now,
        ];
        $step->updatedAt = $now;
        $plan->updatedAt = $now;
        $this->repo->savePlan($plan);
        $this->publish($ctx, $this->stepEventName($target), $this->stepEventPayload($plan, $step), 'plan-step-' . $target . '-' . $plan->id . '-' . $step->id . '-' . $now);
        if ($plan->status === 'paused') {
            return ['planId' => $plan->id, 'stepId' => $step->id, 'stepStatus' => $step->status, 'planStatus' => $plan->status];
        }
        if ($plan->status === 'rolling_back') {
            $this->advanceRollbackInternal($ctx, $plan, '');
        } elseif ($step->compensationForStepId === '' && $target === 'failed') {
            $this->handleForwardFailure($ctx, $plan, $step, $step->error !== '' ? $step->error : 'Plan step failed.');
        } elseif ($step->compensationForStepId === '' && $target === 'cancelled') {
            $this->cancelRemainingForProviderCancel($ctx, $plan, $step);
        } elseif ($step->compensationForStepId === '' && $target === 'succeeded') {
            $token = '';
            $this->advancePlanInternal($ctx, $plan, $token);
        } elseif ($step->compensationForStepId !== '' && in_array($target, ['compensated', 'succeeded'], true)) {
            $this->advanceRollbackInternal($ctx, $plan, '');
        } elseif ($step->compensationForStepId !== '' && $target === 'failed') {
            $this->failRollback($ctx, $plan, 'Compensation failed: ' . ($step->error !== '' ? $step->error : $step->key));
        }
        $fresh = $this->repo->findPlan($plan->tenantId, $plan->id) ?? $plan;
        return ['planId' => $fresh->id, 'stepId' => $step->id, 'stepStatus' => $step->status, 'planStatus' => $fresh->status];
    }

    /** @return array<string, mixed> */
    private function validatePlanInput(AuthContextDTO $ctx, array $input): array
    {
        $errors = [];
        $type = trim((string) ($input['type'] ?? ''));
        $typeIds = $this->configIds('planTypes');
        if ($type === '' || !in_array($type, $typeIds, true)) {
            $errors['type'] = 'Select a valid Skywriter plan type.';
        }
        $rawResourceType = trim((string) ($input['resourceType'] ?? ''));
        $resourceType = $rawResourceType !== '' ? $rawResourceType : 'site';
        if (!in_array($resourceType, $this->configIds('resourceTypes'), true)) {
            $errors['resourceType'] = 'Select a valid Skywriter resource type.';
        }
        $resourceId = trim((string) ($input['resourceId'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        if ($siteId === '' && $resourceType === 'site') {
            $siteId = $resourceId;
        }
        if ($resourceId === '' && $siteId !== '') {
            $resourceId = $siteId;
        }
        if (!isset($errors['resourceType'])) {
            $target = $this->validateTarget($ctx, $resourceType, $resourceId, $siteId, $errors, '');
            $resourceType = $target['resourceType'];
            $resourceId = $target['resourceId'];
            $siteId = $target['siteId'];
        } else {
            $target = ['siteId' => $siteId, 'resourceType' => $resourceType, 'resourceId' => $resourceId];
        }
        $window = $this->validateMaintenanceWindow($input['maintenanceWindow'] ?? [], $errors);
        $rawSteps = $input['steps'] ?? [];
        $maxSteps = max(1, min(200, (int) ($this->settings()['maxSteps'] ?? 50)));
        if (!is_array($rawSteps) || $rawSteps === [] || !array_is_list($rawSteps)) {
            $errors['steps'] = 'Provide between 1 and ' . $maxSteps . ' plan steps.';
            $steps = [];
        } elseif (count($rawSteps) > $maxSteps) {
            $errors['steps'] = 'A plan supports at most ' . $maxSteps . ' steps.';
            $steps = [];
        } else {
            $steps = $this->normalizeSteps($ctx, $rawSteps, $target, $errors, $maxSteps);
        }
        $this->validateDag($steps, $errors);
        $maxMetadata = max(256, min(65536, (int) ($this->settings()['maxMetadataBytes'] ?? 8192)));
        $rawInput = is_array($input['input'] ?? null) ? $input['input'] : [];
        $safeInput = DomainEventSanitizer::sanitizePayload($rawInput);
        if (strlen((string) json_encode($safeInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > $maxMetadata) {
            $errors['input'] = 'Plan metadata is too large.';
        }
        $requireWindow = ($this->settings()['requireMaintenanceWindow'] ?? false) === true;
        if ($requireWindow && $window === [] && !isset($errors['maintenanceWindow'])) {
            $errors['maintenanceWindow'] = 'A maintenance window is required for this Skywriter deployment.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $desiredGeneration = max(1, (int) ($input['desiredGeneration'] ?? 0));
        if ($desiredGeneration === 1 && isset($ctx->tenant->id) && $siteId !== '') {
            $site = $this->repo->findSite($siteId);
            if ($site !== null && $site->desiredGeneration > 0 && !isset($input['desiredGeneration'])) {
                $desiredGeneration = $site->desiredGeneration;
            }
        }
        return [
            'type' => $type,
            'siteId' => $target['siteId'],
            'resourceType' => $target['resourceType'],
            'resourceId' => $target['resourceId'],
            'desiredGeneration' => $desiredGeneration,
            'rollbackOnFailure' => $this->boolInput($input['rollbackOnFailure'] ?? false),
            'maintenanceWindow' => $window,
            'input' => $safeInput,
            'steps' => $steps,
        ];
    }

    /** @param array<string, mixed> $target @param array<string, string> $errors */
    private function normalizeSteps(AuthContextDTO $ctx, array $rawSteps, array $target, array &$errors, int $maxSteps): array
    {
        $settings = $this->settings();
        $kinds = $this->configIds('planStepKinds');
        $operationTypes = $this->operationTypeIds();
        $maxTimeout = max(1, min(604800, (int) ($settings['maxStepTimeoutSeconds'] ?? 86400)));
        $defaultTimeout = max(1, min($maxTimeout, (int) ($settings['defaultStepTimeoutSeconds'] ?? 300)));
        $maxAttemptsLimit = max(1, min(50, (int) ($settings['maxAttempts'] ?? 10)));
        $defaultMaxAttempts = max(1, min($maxAttemptsLimit, (int) ($settings['defaultMaxAttempts'] ?? 1)));
        $maxStepInput = max(256, min(65536, (int) ($settings['maxStepInputBytes'] ?? 8192)));
        $now = Dates::now();
        $steps = [];
        $keyMap = [];
        $idMap = [];
        foreach ($rawSteps as $index => $raw) {
            $label = 'steps[' . $index . ']';
            if (!is_array($raw)) {
                $errors[$label] = 'Each plan step must be an object.';
                continue;
            }
            $key = trim((string) ($raw['key'] ?? ''));
            if ($key === '') {
                $key = 'step-' . ($index + 1);
            }
            if (preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $key) !== 1) {
                $errors[$label . '.key'] = 'Step key must start with a lowercase letter and use at most 64 letters, digits, _ or -.';
            } elseif (isset($keyMap[$key])) {
                $errors[$label . '.key'] = 'Step keys must be unique within a plan.';
            }
            $keyMap[$key] = $label;
            $stepType = trim((string) ($raw['type'] ?? ''));
            if ($stepType === '' || !in_array($stepType, $kinds, true)) {
                $errors[$label . '.type'] = 'Select a valid Skywriter plan step type.';
            }
            $stepResourceType = trim((string) ($raw['resourceType'] ?? ''));
            $stepResourceId = trim((string) ($raw['resourceId'] ?? ''));
            $stepSiteId = trim((string) ($raw['siteId'] ?? ''));
            if ($stepResourceType === '') {
                $metaResourceType = $this->planStepKindMeta($stepType)['resourceType'] ?? '';
                $stepResourceType = $metaResourceType !== '' ? $metaResourceType : $target['resourceType'];
            }
            if ($stepResourceId === '') {
                $stepResourceId = $stepResourceType === $target['resourceType'] ? $target['resourceId'] : ($stepResourceType === 'site' ? $target['siteId'] : '');
            }
            if ($stepSiteId === '') {
                $stepSiteId = $target['siteId'];
            }
            if (!in_array($stepResourceType, $this->configIds('resourceTypes'), true)) {
                $errors[$label . '.resourceType'] = 'Select a valid Skywriter resource type.';
            } else {
                $stepTarget = $this->validateTarget($ctx, $stepResourceType, $stepResourceId, $stepSiteId, $errors, $label);
                $stepResourceType = $stepTarget['resourceType'];
                $stepResourceId = $stepTarget['resourceId'];
                $stepSiteId = $stepTarget['siteId'];
            }
            $operationType = trim((string) ($raw['operationType'] ?? ''));
            if ($operationType === '') {
                $operationType = $this->planStepKindMeta($stepType)['operationType'] ?? '';
            }
            if ($stepType === 'operation' && $operationType === '') {
                $operationType = 'operation.sync';
            }
            if ($operationType !== '' && !in_array($operationType, $operationTypes, true)) {
                $errors[$label . '.operationType'] = 'Select a valid Skywriter operation type.';
            }
            $timeout = (int) ($raw['timeoutSeconds'] ?? $defaultTimeout);
            if ($timeout < 1 || $timeout > $maxTimeout) {
                $errors[$label . '.timeoutSeconds'] = 'Step timeout must be between 1 and ' . $maxTimeout . ' seconds.';
                $timeout = $defaultTimeout;
            }
            $maxAttempts = (int) ($raw['maxAttempts'] ?? $defaultMaxAttempts);
            if ($maxAttempts < 1 || $maxAttempts > $maxAttemptsLimit) {
                $errors[$label . '.maxAttempts'] = 'Step attempts must be between 1 and ' . $maxAttemptsLimit . '.';
                $maxAttempts = $defaultMaxAttempts;
            }
            $dependsOnRaw = $raw['dependsOn'] ?? [];
            if (is_string($dependsOnRaw)) {
                $dependsOnRaw = array_values(array_filter(array_map('trim', explode(',', $dependsOnRaw)), static fn (string $v): bool => $v !== ''));
            }
            if (!is_array($dependsOnRaw)) {
                $errors[$label . '.dependsOn'] = 'Dependencies must be a list of step keys.';
                $dependsOnRaw = [];
            }
            $dependsOn = [];
            foreach ($dependsOnRaw as $dep) {
                if (is_scalar($dep) && trim((string) $dep) !== '') {
                    $dependsOn[] = trim((string) $dep);
                }
            }
            $stepInput = is_array($raw['input'] ?? null) ? DomainEventSanitizer::sanitizePayload($raw['input']) : [];
            if (strlen((string) json_encode($stepInput, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) > $maxStepInput) {
                $errors[$label . '.input'] = 'Step input is too large.';
            }
            $stepId = Ids::new('swstep');
            $idMap[$stepId] = $key;
            $steps[] = new SkywriterPlanStepDTO(
                id: $stepId,
                key: $key,
                type: $stepType,
                sequence: max(1, (int) ($raw['sequence'] ?? ($index + 1))),
                dependsOn: array_values(array_unique($dependsOn)),
                resourceType: $stepResourceType,
                resourceId: $stepResourceId,
                siteId: $stepSiteId,
                operationId: '',
                operationType: $operationType,
                status: 'pending',
                attempts: 0,
                maxAttempts: $maxAttempts,
                timeoutSeconds: $timeout,
                retryable: $this->boolInput($raw['retryable'] ?? false),
                compensationForStepId: trim((string) ($raw['compensationForStepId'] ?? $raw['compensationForKey'] ?? '')),
                input: $stepInput,
                result: [],
                error: '',
                checkpoint: [],
                createdAt: $now,
                updatedAt: $now,
            );
        }
        foreach ($steps as $step) {
            $resolvedDeps = [];
            foreach ($step->dependsOn as $dep) {
                if (isset($keyMap[$dep])) {
                    $resolvedDeps[] = $dep;
                } elseif (isset($idMap[$dep])) {
                    $resolvedDeps[] = $idMap[$dep];
                } else {
                    $errors['steps'] = 'Step "' . $step->key . '" depends on an unknown step: ' . $dep;
                }
            }
            $step->dependsOn = array_values(array_unique($resolvedDeps));
            if ($step->compensationForStepId !== '') {
                $ref = $step->compensationForStepId;
                if (isset($keyMap[$ref])) {
                    $targetKey = $ref;
                } elseif (isset($idMap[$ref])) {
                    $targetKey = $idMap[$ref];
                } else {
                    $errors['steps'] = 'Step "' . $step->key . '" compensates an unknown step: ' . $ref;
                    $targetKey = '';
                }
                if ($targetKey !== '') {
                    foreach ($steps as $candidate) {
                        if ($candidate->key === $targetKey) {
                            if ($candidate->key === $step->key) {
                                $errors['steps'] = 'Step "' . $step->key . '" cannot compensate itself.';
                            } elseif ($candidate->compensationForStepId !== '') {
                                $errors['steps'] = 'Step "' . $step->key . '" must compensate a forward step.';
                            }
                            $step->compensationForStepId = $candidate->id;
                            break;
                        }
                    }
                }
            }
        }
        return $steps;
    }

    /** @param SkywriterPlanStepDTO[] $steps @param array<string, string> $errors */
    private function validateDag(array $steps, array &$errors): void
    {
        if ($steps === []) return;
        $byKey = [];
        $byId = [];
        foreach ($steps as $step) {
            $byKey[$step->key] = $step;
            $byId[$step->id] = $step;
        }
        foreach ($steps as $step) {
            foreach ($step->dependsOn as $dep) {
                if ($dep === $step->key) {
                    $errors['steps'] = 'Step "' . $step->key . '" cannot depend on itself.';
                } elseif (!isset($byKey[$dep])) {
                    $errors['steps'] = 'Step "' . $step->key . '" has an unresolved dependency: ' . $dep;
                } elseif ($step->compensationForStepId === '' && $byKey[$dep]->compensationForStepId !== '') {
                    $errors['steps'] = 'Forward step "' . $step->key . '" cannot depend on a compensation step.';
                }
            }
        }
        $state = [];
        $visit = function (string $key) use (&$visit, &$state, $byKey, &$errors): void {
            if (($state[$key] ?? 0) === 1) {
                $errors['steps'] = 'Plan step dependencies contain a cycle involving "' . $key . '".';
                return;
            }
            if (($state[$key] ?? 0) === 2) return;
            $state[$key] = 1;
            foreach (($byKey[$key]->dependsOn ?? []) as $dep) {
                if (isset($byKey[$dep])) $visit($dep);
            }
            $state[$key] = 2;
        };
        foreach (array_keys($byKey) as $key) {
            $visit($key);
        }
        $forward = array_filter($steps, static fn (SkywriterPlanStepDTO $s): bool => $s->compensationForStepId === '');
        if ($forward === []) {
            $errors['steps'] = 'A plan needs at least one forward step.';
        }
    }

    /** @param array<string, string> $errors @return array{siteId:string,resourceType:string,resourceId:string} */
    private function validateTarget(AuthContextDTO $ctx, string $resourceType, string $resourceId, string $siteId, array &$errors, string $prefix): array
    {
        $field = static fn (string $name): string => $prefix === '' ? $name : $prefix . '.' . $name;
        if ($siteId === '' && $resourceType === 'site') $siteId = $resourceId;
        if ($resourceId === '' && $siteId !== '') $resourceId = $siteId;
        if ($resourceId === '') {
            $errors[$field('resourceId')] = 'Enter the target resource identifier.';
            return ['siteId' => $siteId, 'resourceType' => $resourceType, 'resourceId' => $resourceId];
        }
        $tenantId = $ctx->tenant->id;
        $row = null;
        switch ($resourceType) {
            case 'site':
                $row = $this->repo->findSite($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter site.';
                $siteId = $siteId !== '' ? $siteId : $resourceId;
                if ($siteId !== $resourceId) $errors[$field('siteId')] = 'The site resource must match the selected site.';
                break;
            case 'host':
                $row = $this->repo->findHost($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter host.';
                else {
                    if ($siteId !== '' && $siteId !== $row->siteId) $errors[$field('siteId')] = 'The host belongs to a different Skywriter site.';
                    $siteId = $row->siteId;
                }
                break;
            case 'cluster':
                $row = $this->repo->findCluster($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter cluster.';
                else {
                    if ($siteId !== '' && $siteId !== $row->siteId) $errors[$field('siteId')] = 'The cluster belongs to a different Skywriter site.';
                    $siteId = $row->siteId;
                }
                break;
            case 'storage_cluster':
                $row = $this->repo->findStorageCluster($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter storage cluster.';
                elseif ($siteId === '') $siteId = $row->siteId;
                elseif ($row->siteId !== '' && $siteId !== $row->siteId) $errors[$field('siteId')] = 'The storage cluster belongs to a different Skywriter site.';
                break;
            case 'storage_pool':
                $row = $this->repo->findStoragePool($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter storage pool.';
                break;
            case 'fabric_profile':
                $row = $this->repo->findFabricProfile($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter fabric profile.';
                break;
            case 'network':
                $row = $this->repo->findNetwork($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter network.';
                else {
                    if ($siteId !== '' && $row->siteId !== '' && $siteId !== $row->siteId) $errors[$field('siteId')] = 'The network belongs to a different Skywriter site.';
                    if ($siteId === '') $siteId = $row->siteId;
                }
                break;
            case 'subnet':
                $row = $this->repo->findSubnet($resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter subnet.';
                break;
            case 'volume':
                $row = $this->repo->findVolume($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter volume.';
                else { if ($siteId === '') $siteId = $row->siteId; elseif ($siteId !== $row->siteId) $errors[$field('siteId')] = 'The volume belongs to a different Skywriter site.'; }
                break;
            case 'snapshot':
                $row = $this->repo->findSnapshot($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter snapshot.';
                else {
                    $volume = $this->repo->findVolume($tenantId, $row->volumeId);
                    $snapshotSite = $volume?->siteId ?? '';
                    if ($siteId === '' && $snapshotSite !== '') $siteId = $snapshotSite;
                    elseif ($snapshotSite !== '' && $siteId !== $snapshotSite) $errors[$field('siteId')] = 'The snapshot belongs to a different Skywriter site.';
                }
                break;
            case 'quota':
                $row = $this->repo->findQuota($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter quota.';
                elseif ($siteId === '' && $row->siteId !== null) $siteId = $row->siteId;
                break;
            case 'ip_allocation':
                $row = $this->repo->findIpAllocation($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter IP allocation.';
                else {
                    $networkId = $row->networkId !== '' ? $row->networkId : ($this->repo->findSubnet($row->subnetId)?->networkId ?? '');
                    $network = $networkId !== '' ? $this->repo->findNetwork($networkId) : null;
                    $allocSite = $network?->siteId ?? '';
                    if ($siteId === '' && $allocSite !== '') $siteId = $allocSite;
                    elseif ($allocSite !== '' && $siteId !== $allocSite) $errors[$field('siteId')] = 'The IP allocation belongs to a different Skywriter site.';
                }
                break;
            case 'network_acl':
                $row = $this->repo->findNetworkAcl($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter network ACL.';
                else {
                    $network = $this->repo->findNetwork($row->networkId);
                    $aclSite = $network?->siteId ?? '';
                    if ($siteId === '' && $aclSite !== '') $siteId = $aclSite;
                    elseif ($aclSite !== '' && $siteId !== $aclSite) $errors[$field('siteId')] = 'The network ACL belongs to a different Skywriter site.';
                }
                break;
            case 'virtual_machine':
                $row = $this->repo->findVm($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter virtual machine.';
                else { if ($siteId === '') $siteId = $row->siteId; elseif ($siteId !== $row->siteId) $errors[$field('siteId')] = 'The virtual machine belongs to a different Skywriter site.'; }
                break;
            case 'template':
                $row = $this->repo->findTemplate($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter template.';
                elseif ($siteId === '' && $row->siteId !== '') $siteId = $row->siteId;
                break;
            case 'iso':
                $row = $this->repo->findIso($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter ISO.';
                break;
            case 'vm_spec':
                $row = $this->repo->findVmSpec($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter VM spec.';
                elseif ($siteId === '' && $row->siteId !== null) $siteId = (string) $row->siteId;
                break;
            case 'vm_pool':
                $row = $this->repo->findVmPool($tenantId, $resourceId);
                if ($row === null) $errors[$field('resourceId')] = 'Choose an existing Skywriter VM pool.';
                elseif ($siteId === '' && $row->siteId !== null) $siteId = (string) $row->siteId;
                break;
            default:
                $errors[$field('resourceType')] = 'Select a valid Skywriter resource type.';
                break;
        }
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) {
            $errors[$field('siteId')] = 'Choose an existing Skywriter site.';
        }
        return ['siteId' => $siteId, 'resourceType' => $resourceType, 'resourceId' => $resourceId];
    }

    /** @param array<string, string> $errors @return array<string, mixed> */
    private function validateMaintenanceWindow(mixed $raw, array &$errors): array
    {
        if ($raw === null || $raw === '' || $raw === []) return [];
        if (!is_array($raw)) {
            $errors['maintenanceWindow'] = 'Maintenance window must be an object.';
            return [];
        }
        $mode = trim((string) ($raw['mode'] ?? 'immediate'));
        $modes = $this->configIds('maintenanceWindowModes');
        if ($mode === '' || !in_array($mode, $modes, true)) {
            $errors['maintenanceWindow.mode'] = 'Select a valid maintenance window mode.';
        }
        $window = ['mode' => $mode];
        foreach (['startAt', 'endAt'] as $field) {
            $value = trim((string) ($raw[$field] ?? ''));
            if ($value === '') continue;
            $ts = strtotime($value);
            if ($ts === false || strlen($value) > 60) {
                $errors['maintenanceWindow.' . $field] = 'Enter a valid ISO date/time for the maintenance window.';
                continue;
            }
            $window[$field] = Dates::normalize($value);
        }
        if (in_array($mode, ['scheduled', 'recurring', 'blackout'], true) && (!isset($window['startAt']) || !isset($window['endAt']))) {
            if (!in_array($mode, ['blackout'], true)) {
                $errors['maintenanceWindow'] = 'Scheduled and recurring maintenance windows need startAt and endAt timestamps.';
            }
        }
        if (isset($window['startAt'], $window['endAt'])) {
            $diff = Dates::diffMs($window['startAt'], $window['endAt']);
            if ($diff <= 0) {
                $errors['maintenanceWindow.endAt'] = 'The maintenance window end must be after its start.';
            } elseif ($diff > 7 * 86400 * 1000) {
                $errors['maintenanceWindow.endAt'] = 'A maintenance window may span at most 7 days.';
            }
        }
        return $window;
    }

    /** @param array<string, mixed> $window @return array{blocked:bool,code:string,message:string,risk:?array<string,string>} */
    private function maintenanceWindowStatus(array $window): array
    {
        if ($window === []) {
            return ['blocked' => false, 'code' => '', 'message' => '', 'risk' => null];
        }
        $mode = (string) ($window['mode'] ?? 'immediate');
        if ($mode === 'blackout') {
            return [
                'blocked' => true,
                'code' => 'maintenance_window_blocked',
                'message' => 'The requested plan maintenance window is a blackout period.',
                'risk' => ['code' => 'maintenance_window_blocked', 'severity' => 'critical', 'message' => 'Blackout maintenance window blocks execution.'],
            ];
        }
        $enforce = ($this->settings()['enforceMaintenanceWindows'] ?? false) === true;
        if ($enforce && in_array($mode, ['scheduled', 'recurring'], true)) {
            $now = time();
            $start = isset($window['startAt']) ? strtotime((string) $window['startAt']) : false;
            $end = isset($window['endAt']) ? strtotime((string) $window['endAt']) : false;
            if ($start === false || $end === false || $now < $start || $now > $end) {
                return [
                    'blocked' => true,
                    'code' => 'maintenance_window_closed',
                    'message' => 'The requested plan is outside its configured maintenance window.',
                    'risk' => ['code' => 'maintenance_window_closed', 'severity' => 'critical', 'message' => 'Execution is outside the configured maintenance window.'],
                ];
            }
        } elseif (in_array($mode, ['scheduled', 'recurring'], true) && isset($window['startAt'], $window['endAt'])) {
            $now = time();
            $start = strtotime((string) $window['startAt']);
            $end = strtotime((string) $window['endAt']);
            if ($start !== false && $end !== false && ($now < $start || $now > $end)) {
                return [
                    'blocked' => false,
                    'code' => '',
                    'message' => '',
                    'risk' => ['code' => 'outside_maintenance_window', 'severity' => 'warning', 'message' => 'Execution starts outside the declared maintenance window.'],
                ];
            }
        }
        return ['blocked' => false, 'code' => '', 'message' => '', 'risk' => null];
    }

    /** @param array<string, mixed> $normalized @param array<string, mixed> $input @return array<string, mixed> */
    private function previewView(AuthContextDTO $ctx, array $normalized, array $input): array
    {
        $steps = $normalized['steps'];
        $forward = $this->orderedForwardSteps($steps);
        $compensations = array_values(array_filter($steps, static fn (SkywriterPlanStepDTO $s): bool => $s->compensationForStepId !== ''));
        $gate = $this->planGate($normalized['type']);
        $requiresApproval = $gate['requireApproval'] === true;
        $risks = [];
        $sideEffects = [];
        $orderedKeys = [];
        foreach ($forward as $step) {
            $orderedKeys[] = $step->key;
            $isOperation = !in_array($step->type, ['approval', 'wait'], true);
            if ($isOperation) {
                $display = $this->skywriter->resourceDisplay($ctx, $step->resourceType, $step->resourceId, $step->siteId);
                $sideEffects[] = [
                    'stepKey' => $step->key,
                    'stepType' => $step->type,
                    'operationType' => $step->operationType,
                    'operationTypeLabel' => $step->operationType !== '' ? $this->labelFor('operationTypes', $step->operationType) : '',
                    'resourceType' => $step->resourceType,
                    'resourceTypeLabel' => $display['resourceTypeLabel'],
                    'resourceId' => $step->resourceId,
                    'resourceName' => $display['resourceName'],
                    'siteId' => $step->siteId,
                    'siteName' => $display['siteName'],
                    'dryRun' => true,
                ];
            }
        }
        if ($sideEffects !== []) {
            $risks[] = ['code' => 'mutates_resources', 'severity' => 'warning', 'message' => count($sideEffects) . ' provider operation step(s) would mutate infrastructure when executed.'];
        }
        if ($requiresApproval) {
            $risks[] = ['code' => 'approval_required', 'severity' => 'warning', 'message' => 'Execution requires shared approval before any provider mutation.'];
        }
        if ($normalized['rollbackOnFailure'] && $compensations === []) {
            $risks[] = ['code' => 'compensation_not_configured', 'severity' => 'warning', 'message' => 'Rollback on failure is enabled but no compensation steps are configured.'];
        }
        $windowStatus = $this->maintenanceWindowStatus($normalized['maintenanceWindow']);
        if ($windowStatus['risk'] !== null) {
            $risks[] = $windowStatus['risk'];
        }
        $risks[] = ['code' => 'dry_run_no_side_effects', 'severity' => 'info', 'message' => 'Preview only: no plan, approval, lease, job or provider operation was created.'];
        $stepViews = [];
        foreach ($steps as $step) {
            $row = $step->toArray();
            $row['typeLabel'] = $this->labelFor('planStepKinds', $step->type);
            $row['statusLabel'] = $this->labelFor('planStepStates', $step->status);
            $row['phase'] = $step->compensationForStepId !== '' ? 'compensation' : 'forward';
            $display = $this->skywriter->resourceDisplay($ctx, $step->resourceType, $step->resourceId, $step->siteId);
            $row['siteName'] = $display['siteName'];
            $row['resourceTypeLabel'] = $display['resourceTypeLabel'];
            $row['resourceName'] = $display['resourceName'];
            $row['operationTypeLabel'] = $step->operationType !== '' ? $this->labelFor('operationTypes', $step->operationType) : '';
            if ($step->compensationForStepId !== '') {
                foreach ($steps as $candidate) {
                    if ($candidate->id === $step->compensationForStepId) {
                        $row['compensationForKey'] = $candidate->key;
                        break;
                    }
                }
            }
            $stepViews[] = $row;
        }
        $previewDisplay = $this->skywriter->resourceDisplay($ctx, (string) $normalized['resourceType'], (string) $normalized['resourceId'], (string) $normalized['siteId']);
        return [
            'dryRun' => true,
            'valid' => true,
            'type' => $normalized['type'],
            'typeLabel' => $this->labelFor('planTypes', $normalized['type']),
            'siteId' => $normalized['siteId'],
            'siteName' => $previewDisplay['siteName'],
            'resourceType' => $normalized['resourceType'],
            'resourceTypeLabel' => $previewDisplay['resourceTypeLabel'],
            'resourceId' => $normalized['resourceId'],
            'resourceName' => $previewDisplay['resourceName'],
            'desiredGeneration' => $normalized['desiredGeneration'],
            'rollbackOnFailure' => $normalized['rollbackOnFailure'],
            'requiresApproval' => $requiresApproval,
            'maintenanceWindow' => $normalized['maintenanceWindow'],
            'maintenanceWindowBlocked' => $windowStatus['blocked'],
            'orderedStepKeys' => $orderedKeys,
            'steps' => $stepViews,
            'compensationStepKeys' => array_map(static fn (SkywriterPlanStepDTO $s): string => $s->key, $compensations),
            'risks' => $risks,
            'sideEffects' => $sideEffects,
            'provider' => ['feature' => SkywriterProviderContract::FEATURE_PLANS, 'supported' => true],
        ];
    }

    /** @param SkywriterPlanDTO[] ... */
    private function planView(AuthContextDTO $ctx, SkywriterPlanDTO $plan, ?string $leaseToken = null): array
    {
        $raw = $plan->toArray();
        $raw['typeLabel'] = $this->labelFor('planTypes', $plan->type);
        $raw['statusLabel'] = $this->labelFor('planStates', $plan->status);
        $display = $this->skywriter->resourceDisplay($ctx, $plan->resourceType, $plan->resourceId, $plan->siteId);
        $raw['siteName'] = $plan->siteId !== '' ? ($this->repo->findSite($plan->siteId)?->name ?? '') : $display['siteName'];
        if ($raw['siteName'] === '') {
            $raw['siteName'] = $display['siteName'];
        }
        $raw['resourceTypeLabel'] = $display['resourceTypeLabel'];
        $raw['resourceName'] = $display['resourceName'];
        if ($plan->approvalId !== '' && $this->approvals !== null) {
            try {
                $detail = $this->approvals->show($ctx, $plan->approvalId);
                $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
                if ($approval !== []) {
                    $raw['approvalTitle'] = (string) ($approval['title'] ?? '');
                    $raw['approvalStatus'] = (string) ($approval['status'] ?? '');
                }
            } catch (\Throwable) {
            }
        }
        $raw['steps'] = array_map(fn (SkywriterPlanStepDTO $step): array => $this->stepView($ctx, $plan, $step), $plan->steps);
        $forward = array_values(array_filter($plan->steps, static fn (SkywriterPlanStepDTO $s): bool => $s->compensationForStepId === ''));
        $doneStates = ['succeeded', 'skipped', 'cancelled', 'compensated'];
        $forwardDone = count(array_filter($forward, static fn (SkywriterPlanStepDTO $s): bool => in_array($s->status, $doneStates, true)));
        $total = count($plan->steps);
        $terminalDone = count(array_filter($plan->steps, static fn (SkywriterPlanStepDTO $s): bool => in_array($s->status, $doneStates, true)));
        $raw['progress'] = [
            'totalSteps' => $total,
            'forwardSteps' => count($forward),
            'completedSteps' => $terminalDone,
            'forwardCompletedSteps' => $forwardDone,
            'percent' => $total > 0 ? (int) round(($terminalDone / $total) * 100) : 0,
            'runningSteps' => count(array_filter($plan->steps, static fn (SkywriterPlanStepDTO $s): bool => in_array($s->status, ['running', 'compensating'], true))),
            'failedSteps' => count(array_filter($plan->steps, static fn (SkywriterPlanStepDTO $s): bool => $s->status === 'failed')),
        ];
        $raw['access'] = $this->authorization->accessMap($ctx, 'skywriter_plan', SkywriterPolicies::planObject($plan->toArray()));
        $raw['permissions'] = [
            'canManage' => (bool) ($raw['access']['manage'] ?? false),
            'canApprove' => (bool) ($raw['access']['approve'] ?? false),
        ];
        if ($leaseToken !== null && $leaseToken !== '') {
            $raw['leaseToken'] = $leaseToken;
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function stepView(AuthContextDTO $ctx, SkywriterPlanDTO $plan, SkywriterPlanStepDTO $step): array
    {
        $raw = $step->toArray();
        $raw['typeLabel'] = $this->labelFor('planStepKinds', $step->type);
        $raw['statusLabel'] = $this->labelFor('planStepStates', $step->status);
        $raw['phase'] = $step->compensationForStepId !== '' ? 'compensation' : 'forward';
        $display = $this->skywriter->resourceDisplay($ctx, $step->resourceType, $step->resourceId, $step->siteId);
        $raw['siteName'] = $display['siteName'];
        $raw['resourceTypeLabel'] = $display['resourceTypeLabel'];
        $raw['resourceName'] = $display['resourceName'];
        $raw['operationTypeLabel'] = $step->operationType !== '' ? $this->labelFor('operationTypes', $step->operationType) : '';
        if ($step->compensationForStepId !== '') {
            $compensated = $plan->findStep($step->compensationForStepId);
            $raw['compensationForKey'] = $compensated?->key ?? '';
        }
        if ($step->operationId !== '') {
            $operation = $this->repo->findOperation($ctx->tenant->id, $step->operationId);
            if ($operation !== null) {
                $raw['operationStatus'] = $operation->status;
                $raw['operationProviderStatus'] = $operation->providerStatus;
                $raw['operationError'] = $operation->error;
                $raw['operationType'] = $operation->type;
                $raw['operationTypeLabel'] = $this->labelFor('operationTypes', $operation->type);
            }
        }
        return $raw;
    }

    /** @param array<string, mixed> $normalized @param array<string, mixed> $input */
    private function advancePlanInternal(AuthContextDTO $ctx, SkywriterPlanDTO $plan, ?string &$leaseToken = null, bool $fromJob = false): array
    {
        $leaseToken = $leaseToken ?? '';
        if ($plan->status === 'rolling_back') {
            return $this->advanceRollbackInternal($ctx, $plan, $leaseToken);
        }
        if (in_array($plan->status, ['paused', 'succeeded', 'failed', 'cancelled', 'rolled_back', 'awaiting_approval', 'draft'], true)) {
            return $this->planView($ctx, $plan, $leaseToken);
        }
        if (!$this->leaseActive($plan)) {
            $newToken = $this->acquirePlanLease($ctx, $plan);
            if ($newToken !== '') $leaseToken = $newToken;
        }
        if ($plan->status === 'planned') {
            $plan->status = 'leased';
            $plan->updatedAt = Dates::now();
            $this->repo->savePlan($plan);
            $this->publish($ctx, 'plan.leased', $this->planEventPayload($plan), 'plan-leased-' . $plan->id . '-e' . $plan->epoch);
            $this->publish($ctx, 'lease.acquired', [
                'leaseId' => $plan->leaseId, 'operationId' => $plan->id, 'siteId' => $plan->siteId,
                'epoch' => $plan->epoch, 'holder' => $plan->requestedByName, 'desiredGeneration' => $plan->desiredGeneration,
                'expiresAt' => (string) ($this->repo->findLease($plan->tenantId, $plan->leaseId)?->expiresAt ?? ''),
            ], 'plan-lease-acquired-' . $plan->id . '-e' . $plan->epoch);
        }
        if ($plan->status === 'leased') {
            $plan->status = 'running';
            $plan->startedAt = $plan->startedAt ?? Dates::now();
            $plan->updatedAt = Dates::now();
            $this->repo->savePlan($plan);
            $this->publish($ctx, 'plan.running', $this->planEventPayload($plan), 'plan-running-' . $plan->id);
        }
        $forward = $this->orderedForwardSteps($plan->steps);
        $maxIterations = max(1, count($forward) * 3 + 2);
        for ($iteration = 0; $iteration < $maxIterations; $iteration++) {
            $progressed = false;
            $waiting = false;
            foreach ($forward as $step) {
                if (in_array($step->status, ['succeeded', 'failed', 'skipped', 'cancelled', 'compensated'], true)) {
                    continue;
                }
                $depsDone = true;
                foreach ($step->dependsOn as $depKey) {
                    $dep = $this->findStepByKey($plan->steps, $depKey);
                    if ($dep === null || $dep->status !== 'succeeded') {
                        $depsDone = false;
                        break;
                    }
                }
                if (!$depsDone) {
                    if ($step->status === 'pending') {
                        $step->status = 'pending';
                    }
                    continue;
                }
                if (in_array($step->type, ['approval', 'wait'], true) && in_array($step->status, ['pending', 'ready'], true)) {
                    $now = Dates::now();
                    $step->status = 'succeeded';
                    $step->attempts++;
                    $step->startedAt = $step->startedAt ?? $now;
                    $step->completedAt = $now;
                    $step->updatedAt = $now;
                    $step->result = ['checkpoint' => $step->type === 'approval' ? 'plan_approved_checkpoint' : 'wait_elapsed'];
                    $step->checkpoint = ['phase' => $step->type, 'completedAt' => $now];
                    $plan->updatedAt = $now;
                    $this->repo->savePlan($plan);
                    $this->publish($ctx, 'plan.step_succeeded', $this->stepEventPayload($plan, $step), 'plan-step-succeeded-' . $plan->id . '-' . $step->id . '-' . $now);
                    $progressed = true;
                    continue;
                }
                if (in_array($step->status, ['pending', 'ready'], true)) {
                    $now = Dates::now();
                    if ($step->status === 'ready' && $step->operationId !== '' && $step->attempts >= 1) {
                        $step->attempts++;
                    } else {
                        $step->attempts++;
                    }
                    $step->status = 'running';
                    $step->startedAt = $step->startedAt ?? $now;
                    $step->error = '';
                    $step->updatedAt = $now;
                    $plan->updatedAt = $now;
                    $this->repo->savePlan($plan);
                    $retryExisting = $step->operationId !== '';
                    $operationView = $this->skywriter->createPlanStepOperation(
                        $ctx,
                        $plan,
                        $step,
                        $plan->leaseId,
                        $plan->epoch,
                        $leaseToken,
                        $retryExisting
                    );
                    $step->operationId = (string) ($operationView['id'] ?? $step->operationId);
                    $step->result = ['operationId' => $step->operationId, 'status' => (string) ($operationView['status'] ?? '')];
                    $step->checkpoint = ['operationStatus' => (string) ($operationView['status'] ?? ''), 'attempt' => $step->attempts, 'updatedAt' => Dates::now()];
                    $this->publish($ctx, 'plan.step_running', $this->stepEventPayload($plan, $step), 'plan-step-running-' . $plan->id . '-' . $step->id . '-a' . $step->attempts);
                    $opStatus = (string) ($operationView['status'] ?? 'failed');
                    if ($opStatus === 'succeeded') {
                        $step->status = 'succeeded';
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $plan->updatedAt = Dates::now();
                        $this->progressedStepAliases($plan, $step);
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, 'plan.step_succeeded', $this->stepEventPayload($plan, $step), 'plan-step-succeeded-' . $plan->id . '-' . $step->id . '-a' . $step->attempts);
                        $progressed = true;
                        continue;
                    }
                    if (in_array($opStatus, ['failed', 'cancelled'], true)) {
                        $error = trim((string) ($operationView['error'] ?? ''));
                        $step->status = $opStatus === 'cancelled' ? 'cancelled' : 'failed';
                        $step->error = $this->safeError($error !== '' ? $error : ('Plan step operation ' . $opStatus . '.'));
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $plan->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, $opStatus === 'cancelled' ? 'plan.step_cancelled' : 'plan.step_failed', $this->stepEventPayload($plan, $step), 'plan-step-' . $opStatus . '-' . $plan->id . '-' . $step->id);
                        if ($opStatus === 'cancelled') {
                            $this->cancelRemainingForProviderCancel($ctx, $plan, $step);
                        } else {
                            $this->handleForwardFailure($ctx, $plan, $step, $step->error);
                        }
                        return $this->planView($ctx, $plan, $leaseToken);
                    }
                    $step->status = 'running';
                    $step->updatedAt = Dates::now();
                    $plan->updatedAt = Dates::now();
                    $this->repo->savePlan($plan);
                    $this->scheduleAdvance($plan, max(1, min(300, $step->timeoutSeconds)));
                    $waiting = true;
                    break;
                }
                if ($step->status === 'running') {
                    $operation = $step->operationId !== '' ? $this->repo->findOperation($ctx->tenant->id, $step->operationId) : null;
                    if ($operation === null) {
                        $step->status = 'failed';
                        $step->error = 'Plan step operation is missing.';
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $plan->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, 'plan.step_failed', $this->stepEventPayload($plan, $step), 'plan-step-failed-' . $plan->id . '-' . $step->id . '-missing');
                        $this->handleForwardFailure($ctx, $plan, $step, $step->error);
                        return $this->planView($ctx, $plan, $leaseToken);
                    }
                    $opStatus = $operation->status;
                    if ($opStatus === 'succeeded') {
                        $step->status = 'succeeded';
                        $step->completedAt = $operation->completedAt ?? Dates::now();
                        $step->updatedAt = Dates::now();
                        $step->result = [
                            'operationId' => $operation->id, 'operationStatus' => $operation->status,
                            'providerStatus' => $operation->providerStatus, 'observedGeneration' => $operation->observedGeneration,
                            'result' => $operation->result,
                        ];
                        $plan->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, 'plan.step_succeeded', $this->stepEventPayload($plan, $step), 'plan-step-succeeded-' . $plan->id . '-' . $step->id . '-resume');
                        $progressed = true;
                        continue;
                    }
                    if ($opStatus === 'failed') {
                        $step->status = 'failed';
                        $step->error = $this->safeError($operation->error !== '' ? $operation->error : 'Plan step operation failed.');
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $plan->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, 'plan.step_failed', $this->stepEventPayload($plan, $step), 'plan-step-failed-' . $plan->id . '-' . $step->id . '-resume');
                        $this->handleForwardFailure($ctx, $plan, $step, $step->error);
                        return $this->planView($ctx, $plan, $leaseToken);
                    }
                    if ($opStatus === 'cancelled') {
                        $step->status = 'cancelled';
                        $step->error = 'Operation cancelled by provider.';
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $plan->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, 'plan.step_cancelled', $this->stepEventPayload($plan, $step), 'plan-step-cancelled-' . $plan->id . '-' . $step->id . '-resume');
                        $this->cancelRemainingForProviderCancel($ctx, $plan, $step);
                        return $this->planView($ctx, $plan, $leaseToken);
                    }
                    $started = $operation->startedAt ?? $step->startedAt ?? $plan->startedAt;
                    if ($started !== null && $started !== '' && $step->timeoutSeconds > 0 && (time() - (int) strtotime($started)) >= $step->timeoutSeconds) {
                        try {
                            $this->skywriter->cancelPlanStepOperation($ctx, $operation->id);
                        } catch (\Throwable) {
                            // Timeout escalation still records the explicit failed checkpoint.
                        }
                        $step->status = 'failed';
                        $step->error = 'Plan step timed out after ' . $step->timeoutSeconds . ' seconds.';
                        $step->checkpoint = ['timedOutAt' => Dates::now(), 'timeoutSeconds' => $step->timeoutSeconds, 'operationStatus' => $opStatus];
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $plan->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->publish($ctx, 'plan.step_failed', $this->stepEventPayload($plan, $step), 'plan-step-timeout-' . $plan->id . '-' . $step->id . '-' . $step->attempts);
                        $this->handleForwardFailure($ctx, $plan, $step, $step->error);
                        return $this->planView($ctx, $plan, $leaseToken);
                    }
                    $remaining = $started !== null && $started !== '' ? max(1, $step->timeoutSeconds - max(0, time() - (int) strtotime($started))) : max(1, $step->timeoutSeconds);
                    $this->scheduleAdvance($plan, min(300, $remaining));
                    $waiting = true;
                    break;
                }
            }
            if (!$progressed) {
                if ($waiting) {
                    return $this->planView($ctx, $plan, $leaseToken);
                }
                break;
            }
        }
        $allForwardDone = true;
        foreach ($forward as $step) {
            if ($step->status !== 'succeeded') {
                $allForwardDone = false;
                break;
            }
        }
        if ($allForwardDone) {
            $now = Dates::now();
            $plan->status = 'succeeded';
            $plan->completedAt = $now;
            $plan->updatedAt = $now;
            $plan->error = '';
            $plan->result = [
                'desiredState' => 'applied',
                'completedStepKeys' => $this->stepKeysWithStatus($plan, ['succeeded']),
                'operationIds' => array_values(array_filter(array_map(static fn (SkywriterPlanStepDTO $s): string => $s->operationId, $forward))),
            ];
            $this->repo->savePlan($plan);
            $this->releasePlanLease($ctx, $plan, 'plan_succeeded');
            $this->publish($ctx, 'plan.succeeded', $this->planEventPayload($plan), 'plan-succeeded-' . $plan->id . '-' . $now);
            $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
            return $this->planView($ctx, $plan, $leaseToken);
        }
        return $this->planView($ctx, $plan, $leaseToken);
    }

    private function progressedStepAliases(SkywriterPlanDTO $plan, SkywriterPlanStepDTO $step): void
    {
        $step->checkpoint = ($step->checkpoint ?: []) + ['completedAt' => $step->completedAt];
    }

    private function handleForwardFailure(AuthContextDTO $ctx, SkywriterPlanDTO $plan, SkywriterPlanStepDTO $failedStep, string $error): void
    {
        $now = Dates::now();
        foreach ($plan->steps as $step) {
            if ($step->compensationForStepId === '' && in_array($step->status, ['pending', 'ready'], true)) {
                $step->status = 'skipped';
                $step->completedAt = $now;
                $step->updatedAt = $now;
            }
        }
        $plan->error = $this->safeError($error);
        $plan->updatedAt = $now;
        $this->repo->savePlan($plan);
        $hasComp = $this->hasApplicableCompensation($plan);
        if ($plan->rollbackOnFailure && $hasComp) {
            $this->startRollbackInternal($ctx, $plan, 'Automatic rollback after step failure: ' . $failedStep->key, true);
            return;
        }
        $plan->status = 'failed';
        $plan->completedAt = $now;
        $plan->updatedAt = $now;
        $plan->result = [
            'desiredState' => 'failed',
            'failedStepKey' => $failedStep->key,
            'completedStepKeys' => $this->stepKeysWithStatus($plan, ['succeeded']),
        ];
        $this->repo->savePlan($plan);
        $this->releasePlanLease($ctx, $plan, 'plan_failed');
        $this->publish($ctx, 'plan.failed', $this->planEventPayload($plan), 'plan-failed-' . $plan->id . '-' . $now);
        $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
    }

    private function cancelRemainingForProviderCancel(AuthContextDTO $ctx, SkywriterPlanDTO $plan, SkywriterPlanStepDTO $cancelledStep): void
    {
        $now = Dates::now();
        foreach ($plan->steps as $step) {
            if ($step->compensationForStepId === '' && in_array($step->status, ['pending', 'ready', 'running'], true) && $step->id !== $cancelledStep->id) {
                if ($step->status === 'running' && $step->operationId !== '') {
                    try { $this->skywriter->cancelPlanStepOperation($ctx, $step->operationId); } catch (\Throwable) {}
                }
                $step->status = 'cancelled';
                $step->completedAt = $now;
                $step->updatedAt = $now;
            }
        }
        $plan->status = 'cancelled';
        $plan->error = 'Operation cancelled by provider.';
        $plan->completedAt = $now;
        $plan->updatedAt = $now;
        $plan->result = ['desiredState' => 'cancelled', 'completedStepKeys' => $this->stepKeysWithStatus($plan, ['succeeded'])];
        $this->repo->savePlan($plan);
        $this->releasePlanLease($ctx, $plan, 'plan_cancelled');
        $this->publish($ctx, 'plan.cancelled', $this->planEventPayload($plan), 'plan-cancelled-' . $plan->id . '-' . $now);
        $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
    }

    private function startRollbackInternal(AuthContextDTO $ctx, SkywriterPlanDTO $plan, string $reason, bool $automatic): void
    {
        $now = Dates::now();
        foreach ($plan->steps as $step) {
            if ($step->compensationForStepId !== '') continue;
            if ($step->status === 'running' && $step->operationId !== '') {
                try { $this->skywriter->cancelPlanStepOperation($ctx, $step->operationId); } catch (\Throwable) {}
                $step->status = 'cancelled';
                $step->completedAt = $now;
                $step->updatedAt = $now;
            } elseif (in_array($step->status, ['pending', 'ready'], true)) {
                $step->status = 'skipped';
                $step->completedAt = $now;
                $step->updatedAt = $now;
            }
        }
        if (!$this->leaseActive($plan)) {
            $this->acquirePlanLease($ctx, $plan);
        }
        $plan->status = 'rolling_back';
        $plan->result = ($plan->result ?: []) + ['rollbackReason' => $this->safeError($reason), 'automatic' => $automatic, 'rollbackStartedAt' => $now];
        $plan->updatedAt = $now;
        $this->repo->savePlan($plan);
        $this->publish($ctx, 'plan.rolling_back', $this->planEventPayload($plan), 'plan-rolling-back-' . $plan->id . '-' . $now);
        $this->advanceRollbackInternal($ctx, $plan, '');
    }

    private function advanceRollbackInternal(AuthContextDTO $ctx, SkywriterPlanDTO $plan, string $leaseToken = ''): array
    {
        if ($plan->status !== 'rolling_back') {
            return $this->planView($ctx, $plan, $leaseToken);
        }
        if (!$this->leaseActive($plan)) {
            $newToken = $this->acquirePlanLease($ctx, $plan);
            if ($newToken !== '') $leaseToken = $newToken;
        }
        $compSteps = $this->orderedCompensationSteps($plan);
        foreach ($compSteps as $step) {
            $compensatedMain = $plan->findStep($step->compensationForStepId);
            if ($compensatedMain === null || $compensatedMain->status !== 'succeeded') {
                if (in_array($step->status, ['pending', 'ready'], true)) {
                    $step->status = 'skipped';
                    $step->updatedAt = Dates::now();
                    $plan->updatedAt = Dates::now();
                    $this->repo->savePlan($plan);
                }
                continue;
            }
            if (in_array($step->status, ['compensated', 'cancelled', 'failed', 'skipped'], true)) {
                if ($step->status === 'failed') {
                    $this->failRollback($ctx, $plan, 'Compensation failed: ' . ($step->error !== '' ? $step->error : $step->key));
                    return $this->planView($ctx, $plan, $leaseToken);
                }
                continue;
            }
            if ($step->status === 'compensating' && $step->operationId !== '') {
                $operation = $this->repo->findOperation($ctx->tenant->id, $step->operationId);
                if ($operation !== null && $operation->status === 'succeeded') {
                    $step->status = 'compensated';
                    $step->completedAt = $operation->completedAt ?? Dates::now();
                    $step->updatedAt = Dates::now();
                    $step->result = ['operationId' => $operation->id, 'status' => 'succeeded', 'providerStatus' => $operation->providerStatus];
                    $plan->updatedAt = Dates::now();
                    $this->repo->savePlan($plan);
                    $this->publish($ctx, 'plan.step_compensated', $this->stepEventPayload($plan, $step), 'plan-step-compensated-' . $plan->id . '-' . $step->id);
                    continue;
                }
                if ($operation !== null && $operation->status === 'failed') {
                    $step->status = 'failed';
                    $step->error = $this->safeError($operation->error !== '' ? $operation->error : 'Compensation operation failed.');
                    $step->completedAt = Dates::now();
                    $step->updatedAt = Dates::now();
                    $this->repo->savePlan($plan);
                    $this->failRollback($ctx, $plan, 'Compensation failed: ' . $step->error);
                    return $this->planView($ctx, $plan, $leaseToken);
                }
                if ($operation !== null && $operation->status === 'running') {
                    $started = $operation->startedAt ?? $step->startedAt;
                    if ($started !== null && $started !== '' && $step->timeoutSeconds > 0 && (time() - (int) strtotime($started)) >= $step->timeoutSeconds) {
                        try { $this->skywriter->cancelPlanStepOperation($ctx, $operation->id); } catch (\Throwable) {}
                        $step->status = 'failed';
                        $step->error = 'Compensation step timed out after ' . $step->timeoutSeconds . ' seconds.';
                        $step->completedAt = Dates::now();
                        $step->updatedAt = Dates::now();
                        $this->repo->savePlan($plan);
                        $this->failRollback($ctx, $plan, 'Compensation failed: ' . $step->error);
                        return $this->planView($ctx, $plan, $leaseToken);
                    }
                    $this->scheduleAdvance($plan, max(1, min(300, $step->timeoutSeconds)));
                    return $this->planView($ctx, $plan, $leaseToken);
                }
            }
            $now = Dates::now();
            $step->status = 'compensating';
            $step->attempts++;
            $step->startedAt = $step->startedAt ?? $now;
            $step->error = '';
            $step->updatedAt = $now;
            $plan->updatedAt = $now;
            $this->repo->savePlan($plan);
            $this->publish($ctx, 'plan.step_compensating', $this->stepEventPayload($plan, $step), 'plan-step-compensating-' . $plan->id . '-' . $step->id . '-a' . $step->attempts);
            $opView = $this->skywriter->createPlanStepOperation(
                $ctx,
                $plan,
                $step,
                $plan->leaseId,
                $plan->epoch,
                $leaseToken,
                $step->operationId !== ''
            );
            $step->operationId = (string) ($opView['id'] ?? $step->operationId);
            $opStatus = (string) ($opView['status'] ?? 'failed');
            $step->result = ['operationId' => $step->operationId, 'operationStatus' => $opStatus, 'status' => $opStatus];
            $step->checkpoint = ['operationStatus' => $opStatus, 'attempt' => $step->attempts, 'updatedAt' => Dates::now()];
            if ($opStatus === 'succeeded') {
                $step->status = 'compensated';
                $step->completedAt = Dates::now();
                $step->updatedAt = Dates::now();
                $plan->updatedAt = Dates::now();
                $this->repo->savePlan($plan);
                $this->publish($ctx, 'plan.step_compensated', $this->stepEventPayload($plan, $step), 'plan-step-compensated-' . $plan->id . '-' . $step->id . '-a' . $step->attempts);
                continue;
            }
            if (in_array($opStatus, ['failed', 'cancelled'], true)) {
                $step->status = 'failed';
                $step->error = $this->safeError((string) ($opView['error'] ?? 'Compensation operation failed.'));
                $step->completedAt = Dates::now();
                $step->updatedAt = Dates::now();
                $this->repo->savePlan($plan);
                $this->failRollback($ctx, $plan, 'Compensation failed: ' . $step->error);
                return $this->planView($ctx, $plan, $leaseToken);
            }
            $this->scheduleAdvance($plan, max(1, min(300, $step->timeoutSeconds)));
            return $this->planView($ctx, $plan, $leaseToken);
        }
        $now = Dates::now();
        $plan->status = 'rolled_back';
        $plan->completedAt = $now;
        $plan->updatedAt = $now;
        $plan->result = ($plan->result ?: []) + [
            'desiredState' => 'rolled_back',
            'compensatedStepKeys' => $this->stepKeysWithStatus($plan, ['compensated']),
            'rollbackCompletedAt' => $now,
        ];
        $this->repo->savePlan($plan);
        $this->releasePlanLease($ctx, $plan, 'plan_rolled_back');
        $this->publish($ctx, 'plan.rolled_back', $this->planEventPayload($plan), 'plan-rolled-back-' . $plan->id . '-' . $now);
        $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
        return $this->planView($ctx, $plan, $leaseToken);
    }

    private function failRollback(AuthContextDTO $ctx, SkywriterPlanDTO $plan, string $error): void
    {
        $now = Dates::now();
        $plan->status = 'failed';
        $plan->error = $this->safeError($error);
        $plan->completedAt = $now;
        $plan->updatedAt = $now;
        $plan->result = ($plan->result ?: []) + ['desiredState' => 'failed', 'rollbackFailedAt' => $now];
        $this->repo->savePlan($plan);
        $this->releasePlanLease($ctx, $plan, 'plan_rollback_failed');
        $this->publish($ctx, 'plan.failed', $this->planEventPayload($plan), 'plan-failed-rollback-' . $plan->id . '-' . $now);
        $this->notifyRequester($plan, 'skywriter_plan_updated', ['planStatus' => $plan->status]);
    }

    private function acquirePlanLease(AuthContextDTO $ctx, SkywriterPlanDTO $plan): string
    {
        $config = is_array($this->config()['leases'] ?? null) ? $this->config()['leases'] : [];
        $min = max(5, (int) ($config['minTtlSeconds'] ?? 30));
        $max = max($min, (int) ($config['maxTtlSeconds'] ?? 3600));
        $ttl = max($min, min($max, (int) ($config['ttlSeconds'] ?? 300)));
        $maxEpoch = 0;
        foreach ($this->repo->leasesForTenant($plan->tenantId) as $existing) {
            if ($existing->operationId === $plan->id || ($plan->siteId !== '' && $existing->siteId === $plan->siteId)) {
                $maxEpoch = max($maxEpoch, $existing->epoch);
            }
        }
        $epoch = max($maxEpoch + 1, $plan->epoch + 1);
        $token = bin2hex(random_bytes(24));
        $now = Dates::now();
        $lease = new SkywriterLeaseDTO(
            id: Ids::new('swlease'),
            tenantId: $plan->tenantId,
            operationId: $plan->id,
            siteId: $plan->siteId,
            epoch: $epoch,
            holder: $plan->requestedByName !== '' ? $plan->requestedByName : 'skywriter-plan',
            tokenHash: hash('sha256', $token),
            desiredGeneration: $plan->desiredGeneration,
            snapshotHash: hash('sha256', (string) json_encode(array_map(static fn (SkywriterPlanStepDTO $s): array => $s->toArray(), $plan->steps), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            status: 'active',
            expiresAt: gmdate('Y-m-d\TH:i:s\Z', time() + $ttl),
            createdBy: $plan->requestedBy,
            createdByName: $plan->requestedByName,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveLease($lease);
        $plan->leaseId = $lease->id;
        $plan->epoch = $epoch;
        $plan->updatedAt = $now;
        $this->repo->savePlan($plan);
        return $token;
    }

    private function leaseActive(SkywriterPlanDTO $plan): bool
    {
        if ($plan->leaseId === '') return false;
        $lease = $this->repo->findLease($plan->tenantId, $plan->leaseId);
        if ($lease === null || $lease->status !== 'active') return false;
        if ($lease->expiresAt !== '' && strtotime($lease->expiresAt) <= time()) return false;
        return $lease->epoch === $plan->epoch;
    }

    private function releasePlanLease(AuthContextDTO $ctx, SkywriterPlanDTO $plan, string $reason): void
    {
        if ($plan->leaseId === '') return;
        $lease = $this->repo->findLease($plan->tenantId, $plan->leaseId);
        if ($lease === null || $lease->status !== 'active') return;
        $now = Dates::now();
        $lease->status = 'released';
        $lease->releasedAt = $now;
        $lease->updatedAt = $now;
        $this->repo->saveLease($lease);
        $this->publish($ctx, 'lease.released', [
            'leaseId' => $lease->id, 'operationId' => $lease->operationId, 'siteId' => $lease->siteId,
            'epoch' => $lease->epoch, 'holder' => $lease->holder,
            'desiredGeneration' => $lease->desiredGeneration, 'expiresAt' => $lease->expiresAt, 'reason' => $reason,
        ], 'plan-lease-released-' . $lease->id);
    }

    /** @param SkywriterPlanStepDTO[] $steps @return SkywriterPlanStepDTO[] */
    private function orderedForwardSteps(array $steps): array
    {
        $forward = array_values(array_filter($steps, static fn (SkywriterPlanStepDTO $step): bool => $step->compensationForStepId === ''));
        $byKey = [];
        foreach ($forward as $step) $byKey[$step->key] = $step;
        $ordered = [];
        $visited = [];
        $visit = function (string $key) use (&$visit, &$ordered, &$visited, $byKey): void {
            if (isset($visited[$key]) || !isset($byKey[$key])) return;
            $visited[$key] = true;
            foreach ($byKey[$key]->dependsOn as $dep) {
                if (isset($byKey[$dep])) $visit($dep);
            }
            $ordered[] = $byKey[$key];
        };
        usort($forward, static fn (SkywriterPlanStepDTO $a, SkywriterPlanStepDTO $b): int => [$a->sequence, $a->key] <=> [$b->sequence, $b->key]);
        foreach ($forward as $step) $visit($step->key);
        return $ordered;
    }

    /** @param SkywriterPlanStepDTO[] $steps @return SkywriterPlanStepDTO[] */
    private function orderedCompensationSteps(SkywriterPlanDTO $plan): array
    {
        $forwardOrder = [];
        $seq = 1;
        foreach ($this->orderedForwardSteps($plan->steps) as $step) {
            $forwardOrder[$step->id] = $seq++;
        }
        $comps = array_values(array_filter($plan->steps, static fn (SkywriterPlanStepDTO $s): bool => $s->compensationForStepId !== ''));
        usort($comps, static function (SkywriterPlanStepDTO $a, SkywriterPlanStepDTO $b) use ($forwardOrder): int {
            return [$forwardOrder[$b->compensationForStepId] ?? 0, -$b->sequence] <=> [$forwardOrder[$a->compensationForStepId] ?? 0, -$a->sequence];
        });
        return $comps;
    }

    private function hasApplicableCompensation(SkywriterPlanDTO $plan): bool
    {
        foreach ($plan->steps as $step) {
            if ($step->compensationForStepId === '') continue;
            $main = $plan->findStep($step->compensationForStepId);
            if ($main !== null && $main->status === 'succeeded') {
                return true;
            }
        }
        return false;
    }

    /** @param SkywriterPlanStepDTO[] $steps */
    private function findStepByKey(array $steps, string $key): ?SkywriterPlanStepDTO
    {
        foreach ($steps as $step) {
            if ($step->key === $key || $step->id === $key) return $step;
        }
        return null;
    }

    private function scheduleAdvance(SkywriterPlanDTO $plan, int $delaySeconds): void
    {
        if ($this->jobs === null) return;
        $delay = max(1, min(3600, $delaySeconds));
        try {
            $existing = $this->jobs->listJobs(['type' => self::JOB_TYPE, 'tenantId' => $plan->tenantId, 'limit' => 200]);
            foreach ($existing['items'] as $job) {
                if (in_array($job->status, ['queued', 'leased'], true) && (($job->payload['planId'] ?? '') === $plan->id)) {
                    return;
                }
            }
            $this->jobs->enqueueJob(
                self::JOB_TYPE,
                ['planId' => $plan->id],
                $plan->tenantId,
                null,
                ['availableAt' => Dates::addSeconds(Dates::now(), $delay), 'maxAttempts' => 5]
            );
        } catch (\Throwable) {
            // Plan state remains durable; a later user resume or advance can continue it.
        }
    }

    private function systemContext(string $tenantId): AuthContextDTO
    {
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw new \RuntimeException('Skywriter plan tenant not found.');
        }
        return new AuthContextDTO(
            user: null,
            tenant: $tenant,
            permissions: [],
            tokenAbilities: ['*'],
            actorType: 'app',
            actorLabel: 'skywriter-plan-worker',
            actorless: true,
        );
    }

    /** @return array{requireApproval:bool} */
    private function planGate(string $type, string $operation = 'execute'): array
    {
        $gates = $this->config()['planGates'] ?? [];
        $typeGate = is_array($gates[$type] ?? null) ? $gates[$type] : [];
        if ($operation === 'rollback' && !array_key_exists('requireApproval', $typeGate)) {
            return ['requireApproval' => false];
        }
        $executeGate = is_array($gates['execute'] ?? null) ? $gates['execute'] : [];
        $required = (bool) ($typeGate['requireApproval'] ?? false);
        if ($operation === 'execute') {
            $required = $required || (($executeGate['requireApproval'] ?? false) === true);
        }
        return ['requireApproval' => $required];
    }

    /** @return array{plan:SkywriterPlanDTO,step:SkywriterPlanStepDTO}|null */
    private function findPlanForOperation(string $tenantId, string $operationId): ?array
    {
        foreach ($this->repo->plansForTenant($tenantId) as $plan) {
            $step = $plan->findStepByOperation($operationId);
            if ($step !== null) {
                return [$plan, $step];
            }
        }
        return null;
    }

    private function operationStatusToStepStatus(string $operationStatus, SkywriterPlanStepDTO $step): string
    {
        if ($step->compensationForStepId !== '') {
            return match ($operationStatus) {
                'succeeded' => 'compensated',
                'failed' => 'failed',
                'cancelled' => 'cancelled',
                default => in_array($operationStatus, ['running', 'queued', 'approved', 'leased', 'requested'], true) ? 'compensating' : $step->status,
            };
        }
        return match ($operationStatus) {
            'succeeded' => 'succeeded',
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            default => in_array($operationStatus, ['running', 'queued', 'approved', 'leased', 'requested'], true) ? 'running' : $step->status,
        };
    }

    private function assertStepTransition(SkywriterPlanStepDTO $step, string $target): void
    {
        $rank = [
            'pending' => 0, 'ready' => 1, 'running' => 2, 'compensating' => 2,
            'succeeded' => 3, 'failed' => 3, 'skipped' => 3, 'compensated' => 3, 'cancelled' => 3,
        ];
        $currentRank = $rank[$step->status] ?? 0;
        $targetRank = $rank[$target] ?? 0;
        if ($targetRank < $currentRank) {
            throw HttpException::conflict('The provider callback step status is out of order.', 'plan_callback_out_of_order', [
                'stepKey' => $step->key, 'from' => $step->status, 'to' => $target,
            ]);
        }
        if ($currentRank >= 3 && $targetRank >= 3 && $step->status === $target) {
            throw HttpException::conflict('The provider callback duplicates a terminal plan step status.', 'stale_plan_step', [
                'stepKey' => $step->key, 'status' => $step->status,
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function planEventPayload(SkywriterPlanDTO $plan): array
    {
        return [
            'planId' => $plan->id,
            'planType' => $plan->type,
            'type' => $plan->type,
            'status' => $plan->status,
            'siteId' => $plan->siteId,
            'resourceType' => $plan->resourceType,
            'resourceId' => $plan->resourceId,
            'desiredGeneration' => $plan->desiredGeneration,
            'dryRun' => $plan->dryRun,
            'rollbackOnFailure' => $plan->rollbackOnFailure,
            'approvalId' => $plan->approvalId,
            'leaseId' => $plan->leaseId,
            'epoch' => $plan->epoch,
            'stepCount' => count($plan->steps),
        ];
    }

    /** @return array<string, mixed> */
    private function stepEventPayload(SkywriterPlanDTO $plan, SkywriterPlanStepDTO $step): array
    {
        return [
            'planId' => $plan->id,
            'planType' => $plan->type,
            'planStatus' => $plan->status,
            'stepId' => $step->id,
            'stepKey' => $step->key,
            'stepType' => $step->type,
            'stepStatus' => $step->status,
            'sequence' => $step->sequence,
            'operationId' => $step->operationId,
            'operationType' => $step->operationType,
            'siteId' => $step->siteId,
            'resourceType' => $step->resourceType,
            'resourceId' => $step->resourceId,
            'attempts' => $step->attempts,
            'maxAttempts' => $step->maxAttempts,
            'compensationForStepId' => $step->compensationForStepId,
            'leaseId' => $plan->leaseId,
            'epoch' => $plan->epoch,
        ];
    }

    private function stepEventName(string $stepStatus): string
    {
        return match ($stepStatus) {
            'running' => 'plan.step_running',
            'succeeded' => 'plan.step_succeeded',
            'failed' => 'plan.step_failed',
            'compensating' => 'plan.step_compensating',
            'compensated' => 'plan.step_compensated',
            'cancelled' => 'plan.step_cancelled',
            default => 'plan.step_updated',
        };
    }

    /** @param array<string, mixed> $payload */
    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
            // Event/audit projection failures must not roll back durable plan state.
        }
    }

    /** @param array<string, mixed> $params */
    private function notifyRequester(SkywriterPlanDTO $plan, string $type, array $params = []): void
    {
        if ($plan->requestedBy === '') return;
        try {
            $this->userNotifications->notifyUser($plan->tenantId, $plan->requestedBy, [
                'appId' => 'skywriter',
                'type' => $type,
                'entityType' => 'skywriter_plan',
                'entityId' => $plan->id,
                'reference' => 'Plan ' . $plan->type . ' ' . $plan->id,
                'actionHref' => '#/skywriter/plans/' . rawurlencode($plan->id),
                'params' => ['planId' => $plan->id, 'planType' => $plan->type] + $params,
                'dedupeKey' => 'skywriter_plan:' . $plan->id . ':' . $type . ':' . $plan->status . ':' . ($plan->updatedAt ?? ''),
            ]);
        } catch (\Throwable) {
            // Notification delivery is best-effort and never blocks plan state.
        }
    }

    /** @return string[] */
    private function stepKeysWithStatus(SkywriterPlanDTO $plan, array $statuses): array
    {
        $keys = [];
        foreach ($plan->steps as $step) {
            if (in_array($step->status, $statuses, true)) $keys[] = $step->key;
        }
        return $keys;
    }

    /** @return string[] */
    private function configIds(string $key): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && is_scalar($row['id'] ?? null) && trim((string) $row['id']) !== '') {
                $out[] = trim((string) $row['id']);
            }
        }
        return $out;
    }

    /** @return string[] */
    private function operationTypeIds(): array
    {
        return $this->configIds('operationTypes');
    }

    /** @return array{operationType?:string,resourceType?:string} */
    private function planStepKindMeta(string $kind): array
    {
        foreach (($this->config()['planStepKinds'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $kind) {
                return [
                    'operationType' => is_string($row['operationType'] ?? null) ? $row['operationType'] : '',
                    'resourceType' => is_string($row['resourceType'] ?? null) ? $row['resourceType'] : '',
                ];
            }
        }
        return [];
    }

    private function labelFor(string $listKey, string $id): string
    {
        foreach (($this->config()[$listKey] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) {
                return (string) ($row['label'] ?? $id);
            }
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    private function boolInput(mixed $value): bool
    {
        if (is_bool($value)) return $value;
        if (is_int($value) || is_float($value)) return $value !== 0;
        if (is_string($value)) return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        return false;
    }

    private function safeError(string $error): string
    {
        $error = trim(preg_replace('/\s+/', ' ', $error) ?? $error);
        return mb_strlen($error) > 500 ? mb_substr($error, 0, 500) : $error;
    }
}
