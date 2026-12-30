<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\ApprovalRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/** Reusable configurable approval chain primitive (single/all/any/ordered). */
final class ApprovalService
{
    private ?RolePackRegistry $rolePacks = null;

    public function setRolePackRegistry(?RolePackRegistry $rolePacks): void
    {
        $this->rolePacks = $rolePacks;
    }

    private ?GovernanceComplianceService $governance = null;

    public function __construct(
        private readonly ApprovalRepositoryInterface $approvals,
        private readonly WorkflowParentService $parents,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly ?ApprovalPolicyService $approvalPolicy = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?DomainEventPipeline $domainEvents = null,
        private readonly ?ScopedResourceService $resources = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null
            ? $this->authorization->allowsCapability($ctx, $permission)
            : $ctx->can($permission);
    }

    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool
    {
        return $this->authorization !== null
            ? $this->authorization->allowsAnyCapability($ctx, $permissions)
            : $ctx->canAny($permissions);
    }

    private function approvalCan(AuthContextDTO $ctx, string $operation, ApprovalDTO $approval, ?array $parent = null): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        return $this->authorization->can($ctx, 'approval', $operation, IncidentPolicies::approvalObject($approval, $parent));
    }

    public function setGovernanceCompliance(GovernanceComplianceService $governance): void
    {
        $this->governance = $governance;
    }

    /** @return array<string, mixed> */
    public function list(AuthContextDTO $ctx, array $params): array
    {
        $this->requireView($ctx);
        $parent = $this->parents->assertView($ctx, (string) ($params['parentType'] ?? ''), (string) ($params['parentId'] ?? ''));
        $rows = $this->approvals->forParent($ctx->tenant->id, $parent['type'], $parent['id']);
        $view = [];
        foreach ($rows as $approval) {
            $this->expireIfDue($approval, $ctx);
            $view[] = $this->transform($ctx, $approval, $parent);
        }
        $total = count($view);
        if ($this->resources !== null && $this->resources->registry()->get('approvals') !== null) {
            $query = array_merge($params, ['parentType' => $parent['type'], 'parentId' => $parent['id']]);
            $result = $this->resources->list($this->resources->definition('approvals'), $ctx, $query, $view);
            $view = $result['items'];
            $total = $result['total'];
        }
        $canRequest = $this->authorization !== null
            ? $this->authorization->can($ctx, 'approval', 'request', ['parentType' => (string) ($parent['type'] ?? '')])
            : $ctx->can('app:tiny_tickets:approvals.request');
        $canManage = $this->allows($ctx, 'app:tiny_tickets:approvals.manage');
        return [
            'parent' => $parent,
            'approvals' => $view,
            'total' => $total,
            'permissions' => [
                'canRequest' => $canRequest,
                'canManage' => $canManage,
            ],
            'access' => [
                'read' => true,
                'request' => $canRequest,
                'manage' => $canManage,
            ],
        ];
    }

    /** @return array{approvals:array<int,array<string,mixed>>,total:int} */
    public function inbox(AuthContextDTO $ctx, array $parentTypes = []): array
    {
        $this->requireView($ctx);
        $rows = [];
        foreach ($this->approvals->forTenant($ctx->tenant->id) as $approval) {
            if ($approval->status !== 'pending') {
                continue;
            }
            if ($parentTypes !== [] && !in_array($approval->parentType, $parentTypes, true)) {
                continue;
            }
            $this->expireIfDue($approval, $ctx);
            if ($approval->status !== 'pending') {
                continue;
            }
            if ($this->matchingStepIndex($ctx, $approval) === null) {
                continue;
            }
            $rows[] = $this->transform($ctx, $approval);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        return ['approvals' => $rows, 'total' => count($rows)];
    }

    /** @return array<string, mixed> */
    public function show(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $approval = $this->findOrFail($ctx, $id);
        $parent = $this->parents->assertView($ctx, $approval->parentType, $approval->parentId);
        $this->expireIfDue($approval, $ctx);
        return ['parent' => $parent, 'approval' => $this->transform($ctx, $approval, $parent)];
    }

    /** @return array<string, mixed> */
    public function create(AuthContextDTO $ctx, array $input, bool $internal = false): array
    {
        $parentTypeInput = strtolower(trim((string) ($input['parentType'] ?? '')));
        if (!$internal) {
            $canRequest = $this->authorization !== null
                ? $this->authorization->can($ctx, 'approval', 'request', ['parentType' => $parentTypeInput])
                : ($ctx->can('app:tiny_tickets:approvals.request')
                    || (in_array($parentTypeInput, ['governance_assessment', 'governance_finding'], true)
                        && $ctx->canAny(['core:governance.manage', 'core:governance.review', 'core:governance.risk.manage'])));
            if (!$canRequest) {
                throw HttpException::forbidden('You do not have permission to request approvals.');
            }
        }
        $parent = $this->parents->assertView($ctx, (string) ($input['parentType'] ?? ''), (string) ($input['parentId'] ?? ''));
        $errors = [];
        $chainName = trim((string) ($input['chainName'] ?? 'Approval chain'));
        if (mb_strlen($chainName) < 2 || mb_strlen($chainName) > 120) {
            $errors['chainName'] = 'Chain name must be between 2 and 120 characters.';
        }
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = $parent['reference'] !== '' ? $parent['reference'] . ' - ' . $chainName : $chainName;
        } elseif (mb_strlen($title) > 200) {
            $errors['title'] = 'Title must be 200 characters or fewer.';
        }
        $rawSteps = $input['steps'] ?? [];
        if (is_string($rawSteps)) {
            $rawSteps = json_decode($rawSteps, true);
        }
        if (!is_array($rawSteps) || $rawSteps === []) {
            $errors['steps'] = 'Add at least one approval step.';
            $rawSteps = [];
        }
        $mode = strtolower(trim((string) ($input['mode'] ?? '')));
        if ($mode === '') {
            $mode = count($rawSteps) > 1 ? 'all' : 'single';
        }
        if (!in_array($mode, ApprovalDTO::MODES, true)) {
            $errors['mode'] = 'Select a valid approval mode (single, all, any or ordered).';
        }
        if ($mode === 'single' && count($rawSteps) > 1) {
            $errors['mode'] = 'Single mode accepts exactly one approval step; use all, any or ordered for multiple steps.';
        }
        $steps = [];
        foreach ($rawSteps as $index => $raw) {
            if (!is_array($raw)) {
                $errors['steps'] = 'Approval step ' . ($index + 1) . ' is invalid.';
                continue;
            }
            $approverType = strtolower(trim((string) ($raw['approverType'] ?? 'user')));
            if (!in_array($approverType, ['user', 'role', 'group'], true)) {
                $errors['steps'] = 'Approval step ' . ($index + 1) . ': choose user, role or group.';
                continue;
            }
            $approverId = trim((string) ($raw['approverId'] ?? ''));
            $label = $this->approverLabel($ctx->tenant->id, $approverType, $approverId);
            if ($label === null) {
                $errors['steps'] = 'Approval step ' . ($index + 1) . ': select a valid ' . $approverType . ' approver.';
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            if ($name === '') {
                $name = 'Approval ' . ($index + 1);
            }
            if (mb_strlen($name) > 120) {
                $errors['steps'] = 'Approval step ' . ($index + 1) . ': name must be 120 characters or fewer.';
                continue;
            }
            $steps[] = [
                'id' => Ids::new('ast'),
                'name' => $name,
                'order' => max(1, Input::int($raw['order'] ?? null, null) ?? ($index + 1)),
                'approverType' => $approverType,
                'approverId' => $approverId,
                'status' => 'pending',
                'decidedById' => null,
                'decidedByName' => null,
                'decidedAt' => null,
                'decisionNote' => '',
                'delegatedFromId' => null,
            ];
        }
        if (count($steps) > 20) {
            $errors['steps'] = 'A maximum of 20 approval steps is supported.';
        }
        usort($steps, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);
        $dueAt = trim((string) ($input['dueAt'] ?? ''));
        if ($dueAt !== '' && strtotime($dueAt) === false) {
            $errors['dueAt'] = 'Enter a valid due date or date-time.';
        }
        // Self-approval is governed by the tenant approval policy at decision
        // time (four-eyes when peers exist, audited sole-approver fallback and
        // the strict four-eyes setting). The requester cannot opt out of it.
        $preventSelf = true;
        $allowSelf = false;
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $approval = new ApprovalDTO(
            Ids::new('apr'), $ctx->tenant->id, $parent['type'], $parent['id'], $title, $chainName, $mode, 'pending',
            $ctx->user->id, $now, $dueAt !== '' ? $dueAt : null, $steps,
            [new TimelineEventDTO(Ids::new('evt'), 'approval_requested', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, 'Approval requested: ' . $chainName, ['mode' => $mode, 'stepCount' => count($steps)])],
            $preventSelf, $allowSelf, $now, $now
        );
        $this->approvals->save($approval);
        $this->publishApprovalEvent($ctx, 'approval.created', [
            'approvalId' => $approval->id, 'title' => $approval->title, 'parentType' => $approval->parentType,
            'parentId' => $approval->parentId, 'mode' => $approval->mode, 'status' => $approval->status,
        ], 'approval.created:' . $approval->id);
        $this->notifyPendingApprovers($approval, $this->parentReference($parent, $approval), $ctx->user->id, $ctx->user->name, $ctx);
        return ['parent' => $parent, 'approval' => $this->transform($ctx, $approval, $parent)];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function supersedeForParent(AuthContextDTO $ctx, string $parentType, string $parentId, array $input, bool $internal = false): array
    {
        $now = Dates::now();
        foreach ($this->approvals->forParent($ctx->tenant->id, $parentType, $parentId) as $existing) {
            if ($existing->status !== 'pending') {
                continue;
            }
            $existing->status = 'cancelled';
            foreach ($existing->steps as $index => $step) {
                if (($step['status'] ?? '') === 'pending') {
                    $existing->steps[$index]['status'] = 'skipped';
                }
            }
            $this->addEvent($existing, 'approval_cancelled', $ctx, 'Approval request superseded by a newer submission.', ['superseded' => true], $now);
            $existing->updatedAt = $now;
            $this->approvals->save($existing);
        }
        return $this->create($ctx, ['parentType' => $parentType, 'parentId' => $parentId] + $input, $internal);
    }

    public function syncExternalDecision(AuthContextDTO $ctx, string $parentType, string $parentId, string $status, string $note = ''): void
    {
        if (!in_array($status, ['approved', 'rejected', 'cancelled'], true)) {
            return;
        }
        $now = Dates::now();
        foreach ($this->approvals->forParent($ctx->tenant->id, $parentType, $parentId) as $existing) {
            if ($existing->status !== 'pending') {
                continue;
            }
            $existing->status = $status;
            foreach ($existing->steps as $index => $step) {
                if (($step['status'] ?? '') !== 'pending') {
                    continue;
                }
                if ($status === 'cancelled') {
                    $existing->steps[$index]['status'] = 'skipped';
                    continue;
                }
                $existing->steps[$index]['status'] = $status;
                $existing->steps[$index]['decidedById'] = $ctx->user->id;
                $existing->steps[$index]['decidedByName'] = $ctx->user->name;
                $existing->steps[$index]['decidedAt'] = $now;
                $existing->steps[$index]['decisionNote'] = $note;
            }
            $this->addEvent($existing, 'approval_synchronized', $ctx, 'Approval record synchronized with governance decision: ' . $status . '.', ['status' => $status, 'note' => $note], $now);
            $existing->updatedAt = $now;
            $this->approvals->save($existing);
            $this->publishApprovalEvent($ctx, 'approval.decided', [
                'approvalId' => $existing->id, 'title' => $existing->title, 'parentType' => $existing->parentType,
                'parentId' => $existing->parentId, 'status' => $status, 'selfApproved' => false,
            ], 'approval.decided:' . $existing->id . ':' . $status . ':' . $existing->updatedAt);
            if (in_array($status, ['approved', 'rejected', 'cancelled'], true)) {
                $type = match ($status) {
                    'approved' => 'approval_approved',
                    'rejected' => 'approval_rejected',
                    default => 'approval_cancelled',
                };
                $this->notifyRequester($existing, $type, $existing->title, $ctx->user->id, $ctx->user->name, 'sync:' . $status . ':' . $existing->updatedAt, true, $ctx);
            }
        }
    }

    /** @return array<string, mixed> */
    public function decide(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireView($ctx);
        $approval = $this->findOrFail($ctx, $id);
        $parent = $this->parents->assertView($ctx, $approval->parentType, $approval->parentId);
        if ($approval->status !== 'pending') {
            throw HttpException::conflict('Only pending approval requests can be decided.', 'approval_not_pending');
        }
        if ($this->expireIfDue($approval, $ctx)) {
            throw HttpException::conflict('This approval request has expired.', 'approval_expired');
        }
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject', 'delegate'], true)) {
            throw HttpException::validation(['action' => 'Select approve, reject or delegate.']);
        }
        $note = trim((string) ($input['note'] ?? $input['decisionNote'] ?? ''));
        if (mb_strlen($note) > 1000) {
            throw HttpException::validation(['note' => 'Note must be 1000 characters or fewer.']);
        }
        $stepIndex = $this->matchingStepIndex($ctx, $approval);
        if ($stepIndex === null) {
            throw HttpException::forbidden('You are not an eligible approver for the current pending step.');
        }
        $now = Dates::now();
        $step = $approval->steps[$stepIndex];
        if ($action === 'delegate') {
            $userId = trim((string) ($input['userId'] ?? ''));
            $delegate = $userId !== '' ? $this->users->findById($userId) : null;
            if ($delegate === null || $delegate->tenantId !== $ctx->tenant->id || !$delegate->active) {
                throw HttpException::validation(['userId' => 'Select an active user from this tenant to delegate to.']);
            }
            if ($delegate->id === $ctx->user->id) {
                throw HttpException::validation(['userId' => 'Choose a different user to delegate this step to.']);
            }
            $approval->steps[$stepIndex]['approverType'] = 'user';
            $approval->steps[$stepIndex]['approverId'] = $delegate->id;
            $approval->steps[$stepIndex]['delegatedFromId'] = $ctx->user->id;
            $this->addEvent($approval, 'approval_delegated', $ctx, 'Approval step delegated to ' . $delegate->name . '.', ['stepId' => $step['id'], 'toUserId' => $delegate->id, 'note' => $note], $now);
            $approval->updatedAt = $now;
            $this->approvals->save($approval);
            $this->publishApprovalEvent($ctx, 'approval.delegated', [
                'approvalId' => $approval->id, 'title' => $approval->title, 'parentType' => $approval->parentType,
                'parentId' => $approval->parentId, 'stepId' => (string) $step['id'], 'toUserId' => $delegate->id,
            ], 'approval.delegated:' . $approval->id . ':' . (string) $step['id'] . ':' . $delegate->id . ':' . $now);
            $reference = $this->parentReference($parent, $approval);
            $this->notifyUserRecipients($approval, [$delegate->id], 'approval_delegated', $reference, $ctx->user->id, $ctx->user->name, 'delegated:' . $step['id'] . ':' . $delegate->id, true, ['stepName' => (string) ($step['name'] ?? '')], $ctx);
            $this->notifyRequester($approval, 'approval_delegated', $reference, $ctx->user->id, $ctx->user->name, 'delegated:' . $step['id'] . ':' . $delegate->id, true, $ctx);
            return ['parent' => $parent, 'approval' => $this->transform($ctx, $approval, $parent)];
        }
        $isSelf = $ctx->user->id === $approval->requestedById
            || ($parent['createdById'] !== null && $ctx->user->id === $parent['createdById']);
        $selfApproved = false;
        if ($action === 'approve' && $isSelf) {
            $verdict = $this->selfApprovalVerdict($ctx, $step);
            if ($verdict['blocked']) {
                throw HttpException::forbidden($verdict['strict']
                    ? 'This workspace enforces strict four-eyes approvals; another eligible approver must decide this request.'
                    : 'You cannot approve an approval request you created. Another eligible approver must decide it.');
            }
            $selfApproved = $verdict['soleApprover'];
        }
        if ($action === 'reject') {
            if (mb_strlen($note) < 3) {
                throw HttpException::validation(['note' => 'Enter a short reason for rejecting this approval.']);
            }
            $approval->steps[$stepIndex]['status'] = 'rejected';
            $approval->steps[$stepIndex]['decidedById'] = $ctx->user->id;
            $approval->steps[$stepIndex]['decidedByName'] = $ctx->user->name;
            $approval->steps[$stepIndex]['decidedAt'] = $now;
            $approval->steps[$stepIndex]['decisionNote'] = $note;
            foreach ($approval->steps as $i => $candidate) {
                if ($i !== $stepIndex && $candidate['status'] === 'pending') {
                    $approval->steps[$i]['status'] = 'skipped';
                }
            }
            $approval->status = 'rejected';
            $this->addEvent($approval, 'approval_rejected', $ctx, 'Approval rejected at step "' . $step['name'] . '". Reason: ' . $note, ['stepId' => $step['id'], 'note' => $note], $now);
        } else {
            $approval->steps[$stepIndex]['status'] = 'approved';
            $approval->steps[$stepIndex]['decidedById'] = $ctx->user->id;
            $approval->steps[$stepIndex]['decidedByName'] = $ctx->user->name;
            $approval->steps[$stepIndex]['decidedAt'] = $now;
            $approval->steps[$stepIndex]['decisionNote'] = $note;
            if ($selfApproved) {
                $approval->steps[$stepIndex]['selfApproved'] = true;
            }
            $stepMeta = ['stepId' => $step['id'], 'note' => $note];
            if ($selfApproved) {
                $stepMeta['selfApproved'] = true;
                $stepMeta['soleApprover'] = true;
            }
            $this->addEvent($approval, 'approval_step_approved', $ctx, 'Approval step "' . $step['name'] . '" approved.' . ($selfApproved ? ' (self-approved as sole eligible approver)' : ''), $stepMeta, $now);
            $pendingLeft = 0;
            foreach ($approval->steps as $candidate) {
                if ($candidate['status'] === 'pending') $pendingLeft++;
            }
            if ($approval->mode === 'any' || $approval->mode === 'single') {
                foreach ($approval->steps as $i => $candidate) {
                    if ($candidate['status'] === 'pending') $approval->steps[$i]['status'] = 'skipped';
                }
                $approval->status = 'approved';
                $this->addEvent($approval, 'approval_approved', $ctx, 'Approval request approved.', ['note' => $note], $now);
            } elseif ($pendingLeft === 0) {
                $approval->status = 'approved';
                $this->addEvent($approval, 'approval_approved', $ctx, 'Approval request approved.', ['note' => $note], $now);
            }
        }
        $approval->updatedAt = $now;
        $this->approvals->save($approval);
        $this->publishApprovalEvent($ctx, 'approval.decided', [
            'approvalId' => $approval->id, 'title' => $approval->title, 'parentType' => $approval->parentType,
            'parentId' => $approval->parentId, 'status' => $approval->status, 'selfApproved' => $selfApproved,
        ], 'approval.decided:' . $approval->id . ':' . $approval->status . ':' . $approval->updatedAt);
        $reference = $this->parentReference($parent, $approval);
        if (in_array($approval->status, ['approved', 'rejected'], true)) {
            if ($approval->parentType === 'service_request') {
                $type = $approval->status === 'approved' ? 'service_request_approved' : 'service_request_rejected';
                $dedupeSuffix = 'service_request:' . $approval->parentId . ':' . $approval->id;
            } else {
                $type = $approval->status === 'approved' ? 'approval_approved' : 'approval_rejected';
                $dedupeSuffix = $approval->status . ':' . $step['id'] . ':' . $approval->updatedAt;
            }
            $this->notifyRequester($approval, $type, $reference, $ctx->user->id, $ctx->user->name, $dedupeSuffix, true, $ctx);
        } elseif ($approval->status === 'pending') {
            $this->notifyPendingApprovers($approval, $reference, $ctx->user->id, $ctx->user->name, $ctx);
        }
        if ($this->governance !== null && in_array($approval->status, ['approved', 'rejected'], true)) {
            if ($approval->parentType === 'governance_assessment') {
                $this->governance->applyApprovalChainDecision($ctx, $approval->parentId, $approval->status, $note, $approval->id);
            } elseif ($approval->parentType === 'governance_finding') {
                $this->governance->applyFindingApprovalDecision($ctx, $approval->parentId, $approval->status, $note, $approval->id);
            }
        }
        return ['parent' => $parent, 'approval' => $this->transform($ctx, $approval, $parent)];
    }

    /** @return array<string, mixed> */
    public function cancel(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireView($ctx);
        $approval = $this->findOrFail($ctx, $id);
        $parent = $this->parents->assertView($ctx, $approval->parentType, $approval->parentId);
        if ($approval->status !== 'pending') {
            throw HttpException::conflict('Only pending approval requests can be cancelled.', 'approval_not_pending');
        }
        $allowed = $this->authorization !== null
            ? $this->approvalCan($ctx, 'cancel', $approval, $parent)
            : ($ctx->user->id === $approval->requestedById
                || ($parent['createdById'] !== null && $ctx->user->id === $parent['createdById'])
                || $ctx->can('app:tiny_tickets:approvals.manage')
                || (in_array($approval->parentType, ['governance_assessment', 'governance_finding'], true) && $ctx->can('core:governance.manage')));
        if (!$allowed) {
            throw HttpException::forbidden('Only the requester or an approval manager can cancel this request.');
        }
        $now = Dates::now();
        $pendingSteps = [];
        foreach ($approval->steps as $step) {
            if (($step['status'] ?? '') === 'pending') {
                $pendingSteps[] = $step;
            }
        }
        $approval->status = 'cancelled';
        foreach ($approval->steps as $i => $step) {
            if ($step['status'] === 'pending') $approval->steps[$i]['status'] = 'skipped';
        }
        $note = trim((string) ($input['note'] ?? ''));
        $this->addEvent($approval, 'approval_cancelled', $ctx, 'Approval request cancelled.' . ($note !== '' ? ' ' . $note : ''), ['note' => $note], $now);
        $approval->updatedAt = $now;
        $this->approvals->save($approval);
        $this->publishApprovalEvent($ctx, 'approval.cancelled', [
            'approvalId' => $approval->id, 'title' => $approval->title, 'parentType' => $approval->parentType,
            'parentId' => $approval->parentId, 'status' => $approval->status,
        ], 'approval.cancelled:' . $approval->id . ':' . $approval->updatedAt);
        $reference = $this->parentReference($parent, $approval);
        $this->notifyApprovalSteps($approval, $pendingSteps, 'approval_cancelled', $reference, $ctx->user->id, $ctx->user->name, 'cancelled:' . $approval->updatedAt, $ctx);
        $this->notifyRequester($approval, 'approval_cancelled', $reference, $ctx->user->id, $ctx->user->name, 'cancelled:' . $approval->updatedAt, true, $ctx);
        return ['parent' => $parent, 'approval' => $this->transform($ctx, $approval, $parent)];
    }

    private function expireIfDue(ApprovalDTO $approval, ?AuthContextDTO $ctx = null): bool
    {
        if ($approval->status !== 'pending' || $approval->dueAt === null || $approval->dueAt === '') {
            return false;
        }
        $dueTs = strtotime($approval->dueAt);
        if ($dueTs === false || $dueTs >= time()) {
            return false;
        }
        $now = Dates::now();
        $pendingSteps = [];
        foreach ($approval->steps as $step) {
            if (($step['status'] ?? '') === 'pending') {
                $pendingSteps[] = $step;
            }
        }
        $approval->status = 'expired';
        foreach ($approval->steps as $i => $step) {
            if ($step['status'] === 'pending') $approval->steps[$i]['status'] = 'expired';
        }
        $approval->events[] = new TimelineEventDTO(Ids::new('evt'), 'approval_expired', $now, null, 'System', TimelineEventDTO::VISIBILITY_INTERNAL, 'Approval request expired after its due date.', ['dueAt' => $approval->dueAt]);
        $approval->updatedAt = $now;
        $this->approvals->save($approval);
        if ($ctx !== null) {
            $this->publishApprovalEvent($ctx, 'approval.expired', [
                'approvalId' => $approval->id, 'title' => $approval->title, 'parentType' => $approval->parentType,
                'parentId' => $approval->parentId, 'status' => $approval->status, 'dueAt' => $approval->dueAt,
            ], 'approval.expired:' . $approval->id . ':' . $approval->updatedAt);
        }
        $reference = $approval->title;
        $this->notifyApprovalSteps($approval, $pendingSteps, 'approval_expired', $reference, null, null, 'expired:' . $approval->updatedAt, $ctx);
        $this->notifyRequester($approval, 'approval_expired', $reference, null, null, 'expired:' . $approval->updatedAt, true, $ctx);
        return true;
    }

    /** @return array<string, mixed> */
    private function transform(AuthContextDTO $ctx, ApprovalDTO $approval, ?array $parent = null): array
    {
        $steps = array_map(function (array $step) use ($ctx, $approval, $parent): array {
            $step['canDecide'] = $this->stepCanDecide($ctx, $approval, $step, $parent);
            $step['access'] = ['decide' => $step['canDecide']];
            $step['selfApproved'] = (bool) ($step['selfApproved'] ?? false);
            $approverType = (string) ($step['approverType'] ?? 'user');
            $approverId = (string) ($step['approverId'] ?? '');
            $step['approverName'] = null;
            if ($approverId !== '') {
                if ($approverType === 'user') {
                    $step['approverName'] = $this->users->findById($approverId)?->name;
                } elseif ($approverType === 'group') {
                    $step['approverName'] = $this->groups->find($approval->tenantId, $approverId)?->name;
                }
            }
            return $step;
        }, $approval->steps);
        $canCancel = $approval->status === 'pending' && $this->authorization !== null
            ? $this->approvalCan($ctx, 'cancel', $approval, $parent)
            : ($approval->status === 'pending' && $ctx->user->id === $approval->requestedById);
        $access = [
            'read' => true,
            'decide' => $approval->status === 'pending' && in_array(true, array_column($steps, 'canDecide'), true),
            'cancel' => $canCancel,
        ];
        return [
            'id' => $approval->id,
            'tenantId' => $approval->tenantId,
            'parentType' => $approval->parentType,
            'parentId' => $approval->parentId,
            'title' => $approval->title,
            'chainName' => $approval->chainName,
            'mode' => $approval->mode,
            'status' => $approval->status,
            'requestedById' => $approval->requestedById,
            'requestedByName' => $this->users->findById($approval->requestedById)?->name,
            'requestedAt' => $approval->requestedAt,
            'dueAt' => $approval->dueAt,
            'steps' => $steps,
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $approval->events),
            'preventSelfApproval' => $approval->preventSelfApproval,
            'allowSelfApproval' => $approval->allowSelfApproval,
            'createdAt' => $approval->createdAt,
            'updatedAt' => $approval->updatedAt,
            'permissions' => [
                'canDecide' => $access['decide'],
                'canCancel' => $canCancel,
                'isRequester' => $ctx->user->id === $approval->requestedById,
            ],
            'access' => $access,
        ];
    }

    private function stepCanDecide(AuthContextDTO $ctx, ApprovalDTO $approval, array $step, ?array $parent = null): bool
    {
        $index = $this->matchingStepIndex($ctx, $approval);
        if ($index === null || ($approval->steps[$index]['id'] ?? null) !== ($step['id'] ?? null)) {
            return false;
        }
        $parentCreator = $parent['createdById'] ?? null;
        $isSelf = $ctx->user->id === $approval->requestedById
            || ($parentCreator !== null && $ctx->user->id === $parentCreator);
        if (!$isSelf) {
            return true;
        }
        return $this->selfApprovalVerdict($ctx, $approval->steps[$index])['allowed'];
    }

    /** @param array<string, mixed> $step @return array{self:bool,allowed:bool,blocked:bool,soleApprover:bool,strict:bool,peerCount:int} */
    private function selfApprovalVerdict(AuthContextDTO $ctx, array $step): array
    {
        if ($this->approvalPolicy === null) {
            $strict = (bool) ($ctx->tenant->strictFourEyes ?? false);
            return [
                'self' => true,
                'allowed' => false,
                'blocked' => true,
                'soleApprover' => false,
                'strict' => $strict,
                'peerCount' => 0,
            ];
        }
        $type = (string) ($step['approverType'] ?? 'user');
        $id = (string) ($step['approverId'] ?? '');
        $eligible = static function (UserDTO $user) use ($type, $id): bool {
            return match ($type) {
                'user' => $id !== '' && $user->id === $id,
                'role' => $id !== '' && $user->hasRole($id),
                'group' => $id !== '' && in_array($id, $user->groupIds, true),
                default => false,
            };
        };
        return $this->approvalPolicy->verdict($ctx, true, '', [], $eligible);
    }

    /** @return array<string, mixed>|null */
    private function matchingStep(AuthContextDTO $ctx, ApprovalDTO $approval): ?array
    {
        $index = $this->matchingStepIndex($ctx, $approval);
        return $index === null ? null : $approval->steps[$index];
    }

    private function matchingStepIndex(AuthContextDTO $ctx, ApprovalDTO $approval): ?int
    {
        if ($approval->status !== 'pending') return null;
        $pending = [];
        foreach ($approval->steps as $index => $step) {
            if (($step['status'] ?? '') === 'pending') $pending[$index] = (int) ($step['order'] ?? 0);
        }
        if ($pending === []) return null;
        if ($approval->mode === 'ordered') {
            $minOrder = min($pending);
            foreach ($pending as $index => $order) {
                if ($order !== $minOrder) unset($pending[$index]);
            }
        }
        $matches = [];
        foreach ($pending as $index => $order) {
            $step = $approval->steps[$index];
            $type = (string) ($step['approverType'] ?? 'user');
            $id = (string) ($step['approverId'] ?? '');
            $ok = match ($type) {
                'user' => $id === $ctx->user->id,
                'role' => $ctx->hasRole($id),
                'group' => in_array($id, $ctx->user->groupIds, true),
                default => false,
            };
            if ($ok) $matches[$index] = $order;
        }
        if ($matches === []) return null;
        asort($matches);
        return (int) array_key_first($matches);
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allowsAny($ctx, [
            'app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.request',
            'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage',
            'app:skywriter:approve', 'app:skywriter:view',
            'core:governance.view', 'core:governance.manage', 'core:governance.review',
            'core:governance.approve', 'core:governance.risk.manage',
        ])) {
            throw HttpException::forbidden('You do not have permission to view approvals.');
        }
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): ApprovalDTO
    {
        if ($id === '' || str_contains($id, '/') || str_contains($id, '..')) {
            throw HttpException::notFound('Approval request not found.', 'approval_not_found');
        }
        $approval = $this->approvals->find($ctx->tenant->id, $id);
        if ($approval === null || $approval->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('Approval request not found.', 'approval_not_found');
        }
        return $approval;
    }

    private function approverLabel(string $tenantId, string $type, string $id): ?string
    {
        if ($id === '') return null;
        if ($type === 'user') {
            $u = $this->users->findById($id);
            return ($u !== null && $u->tenantId === $tenantId && $u->active) ? $u->name : null;
        }
        if ($type === 'group') {
            $g = $this->groups->find($tenantId, $id);
            return ($g !== null && $g->active) ? $g->name : null;
        }
        if ($type === 'role') {
            if (in_array($id, $this->config->roleIds(), true)) {
                return $this->config->roleLabel($id);
            }
            $role = $this->rolePacks?->role($id);
            return $role !== null ? $role->label : null;
        }
        return null;
    }

    /** @param array<string,mixed> $parent */
    private function parentReference(array $parent, ApprovalDTO $approval): string
    {
        $reference = trim((string) ($parent['reference'] ?? ''));
        return $reference !== '' ? $reference : $approval->title;
    }

    private function notificationAppId(string $parentType): string
    {
        return match ($parentType) {
            'service_request' => 'work_plaza',
            'governance_assessment', 'governance_finding' => 'governance',
            'skywriter_operation', 'skywriter_plan', 'skywriter_rate_card', 'skywriter_invoice_draft' => 'skywriter',
            default => 'tiny_tickets',
        };
    }

    private function publishApprovalEvent(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        $this->domainEvents?->publish($ctx, 'tiny_tickets', $type, $payload, $idempotencyKey);
    }

    private function notifyPendingApprovers(ApprovalDTO $approval, string $reference, ?string $actorId, ?string $actorName, ?AuthContextDTO $ctx = null): void
    {
        if ($this->domainEvents !== null && $ctx !== null) {
            $this->domainEvents->notifyApprovalPending(
                $ctx,
                $approval,
                $reference,
                UserNotificationService::actionHrefFor($approval->parentType, $approval->parentId, true),
                $actorId,
                $actorName,
                $this->notificationAppId($approval->parentType)
            );
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyApprovalPending(
            $approval->tenantId,
            $approval,
            $reference,
            UserNotificationService::actionHrefFor($approval->parentType, $approval->parentId, true),
            $actorId,
            $actorName,
            $this->notificationAppId($approval->parentType)
        );
    }

    /** @param array<int,array<string,mixed>> $steps */
    private function notifyApprovalSteps(
        ApprovalDTO $approval,
        array $steps,
        string $type,
        string $reference,
        ?string $actorId,
        ?string $actorName,
        string $dedupeSuffix,
        ?AuthContextDTO $ctx = null,
    ): void {
        if ($steps === []) {
            return;
        }
        if ($this->domainEvents !== null && $ctx !== null) {
            $this->domainEvents->notifyApprovalSteps(
                $ctx,
                $approval,
                $steps,
                $type,
                $reference,
                UserNotificationService::actionHrefFor($approval->parentType, $approval->parentId, true),
                $actorId,
                $actorName,
                $this->notificationAppId($approval->parentType),
                [],
                $dedupeSuffix
            );
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyApprovalSteps(
            $approval->tenantId,
            $approval,
            $steps,
            $type,
            $reference,
            UserNotificationService::actionHrefFor($approval->parentType, $approval->parentId, true),
            $actorId,
            $actorName,
            $this->notificationAppId($approval->parentType),
            [],
            $dedupeSuffix
        );
    }

    /** @param string[] $recipientIds @param array<string,mixed> $params */
    private function notifyUserRecipients(
        ApprovalDTO $approval,
        array $recipientIds,
        string $type,
        string $reference,
        ?string $actorId,
        ?string $actorName,
        string $dedupeSuffix,
        bool $approverHref,
        array $params = [],
        ?AuthContextDTO $ctx = null,
    ): void {
        if ($recipientIds === []) {
            return;
        }
        $appId = $this->notificationAppId($approval->parentType);
        $actionHref = UserNotificationService::actionHrefFor($approval->parentType, $approval->parentId, $approverHref);
        $notificationParams = array_merge([
            'approvalId' => $approval->id,
            'approvalTitle' => $approval->title,
            'chainName' => $approval->chainName,
            'parentType' => $approval->parentType,
        ], $params);
        $dedupeKey = 'approval:' . $approval->id . ':' . $type . ':' . $dedupeSuffix;
        if ($this->domainEvents !== null && $ctx !== null) {
            $this->domainEvents->notify($ctx, $appId, $type, [
                '_actorId' => $actorId,
                '_actorName' => $actorName ?? '',
                'recipientIds' => $recipientIds,
                'entityType' => $approval->parentType,
                'entityId' => $approval->parentId,
                'reference' => $reference,
                'actionHref' => $actionHref,
                'params' => $notificationParams,
                'dedupeKey' => $dedupeKey,
            ]);
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyMany($approval->tenantId, $recipientIds, [
            'appId' => $appId,
            'type' => $type,
            'entityType' => $approval->parentType,
            'entityId' => $approval->parentId,
            'reference' => $reference,
            'actionHref' => $actionHref,
            'actorId' => $actorId,
            'actorName' => $actorName,
            'params' => $notificationParams,
            'dedupeKey' => $dedupeKey,
        ]);
    }

    private function notifyRequester(
        ApprovalDTO $approval,
        string $type,
        string $reference,
        ?string $actorId,
        ?string $actorName,
        string $dedupeSuffix,
        bool $includeServiceRequest = false,
        ?AuthContextDTO $ctx = null,
    ): void {
        $this->notifyUserRecipients(
            $approval,
            [$approval->requestedById],
            $type,
            $reference,
            $actorId,
            $actorName,
            $dedupeSuffix,
            false,
            [],
            $ctx
        );
    }

    private function addEvent(ApprovalDTO $approval, string $type, AuthContextDTO $ctx, string $message, array $meta, string $now): void
    {
        $approval->events[] = new TimelineEventDTO(
            Ids::new('evt'), $type, $now, $ctx->user->id, $ctx->user->name,
            TimelineEventDTO::VISIBILITY_INTERNAL, $message, $meta
        );
    }
}
