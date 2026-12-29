<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use RuntimeException;
use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;

/** Standard workflow/approval/role-slot/four-eyes/time-window context provider. */
final class WorkflowContextProvider implements ContextProviderInterface
{
    public function id(): string { return 'core:context.workflow'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.workflow.state',
            'core.attr.workflow.approval_id',
            'core.attr.workflow.step_id',
            'core.attr.workflow.role_slot_id',
            'core.attr.role_slot.id',
            'core.attr.role_slot.occupant_ids',
            'core.attr.workflow.requester_id',
            'core.attr.workflow.approver_id',
            'core.attr.workflow.four_eyes_required',
            'core.attr.workflow.self_approval',
            'core.attr.workflow.delegated_from',
            'core.attr.workflow.delegated_to',
            'core.attr.workflow.on_call',
            'core.attr.workflow.valid_from',
            'core.attr.workflow.valid_until',
            'core.attr.workflow.maintenance_window',
            'core.attr.workflow.tolerance',
        ];
    }

    public function relations(): array { return []; }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        $raw = $request->workflow;
        $tenant = $raw['tenantId'] ?? $raw['tenant_id'] ?? null;
        if (is_string($tenant) && trim($tenant) !== '' && trim($tenant) !== $ctx->tenant->id) {
            throw new RuntimeException('Workflow context belongs to another tenant.');
        }
        $value = static function (array $map) use ($raw): mixed {
            foreach ($map as $key) {
                if (array_key_exists($key, $raw)) {
                    return $raw[$key];
                }
            }
            return null;
        };
        $string = static function (mixed $v): ?string {
            return is_scalar($v) && trim((string) $v) !== '' ? trim((string) $v) : null;
        };
        $workflow = [];
        $state = $string($value(['state', 'approval_state', 'approvalState']));
        $approvalId = $string($value(['approval_id', 'approvalId']));
        $stepId = $string($value(['step_id', 'stepId']));
        $roleSlotId = $string($value(['role_slot_id', 'roleSlotId', 'slot_id', 'slotId']));
        $requesterId = $string($value(['requester_id', 'requesterId']));
        $approverId = $string($value(['approver_id', 'approverId']));
        $delegatedFrom = $string($value(['delegated_from', 'delegatedFrom']));
        $delegatedTo = $string($value(['delegated_to', 'delegatedTo']));
        $validFrom = $string($value(['valid_from', 'validFrom']));
        $validUntil = $string($value(['valid_until', 'validUntil']));
        $tolerance = $string($value(['tolerance', 'tolerance_state']));
        $fourEyesRaw = $value(['four_eyes_required', 'fourEyesRequired']);
        $selfRaw = $value(['self_approval', 'selfApproval']);
        $onCallRaw = $value(['on_call', 'onCall']);
        $maintenanceRaw = $value(['maintenance_window', 'maintenanceWindow']);
        $actorId = (string) (($base['actor']['id'] ?? null) ?? '');
        $selfApproval = $selfRaw !== null ? (bool) $selfRaw : ($requesterId !== null && $actorId !== '' && $requesterId === $actorId);
        $maintenance = is_array($maintenanceRaw) ? $maintenanceRaw !== [] : (bool) $maintenanceRaw;
        if ($state !== null) {
            $workflow['state'] = $state;
        }
        if ($approvalId !== null) {
            $workflow['approval_id'] = $approvalId;
        }
        if ($stepId !== null) {
            $workflow['step_id'] = $stepId;
        }
        if ($roleSlotId !== null) {
            $workflow['role_slot_id'] = $roleSlotId;
        }
        if ($requesterId !== null) {
            $workflow['requester_id'] = $requesterId;
        }
        if ($approverId !== null) {
            $workflow['approver_id'] = $approverId;
        }
        $workflow['four_eyes_required'] = $fourEyesRaw !== null ? (bool) $fourEyesRaw : false;
        $workflow['self_approval'] = $selfApproval;
        if ($delegatedFrom !== null) {
            $workflow['delegated_from'] = $delegatedFrom;
        }
        if ($delegatedTo !== null) {
            $workflow['delegated_to'] = $delegatedTo;
        }
        $workflow['on_call'] = $onCallRaw !== null ? (bool) $onCallRaw : false;
        if ($validFrom !== null) {
            $workflow['valid_from'] = $validFrom;
        }
        if ($validUntil !== null) {
            $workflow['valid_until'] = $validUntil;
        }
        $workflow['maintenance_window'] = $maintenance;
        if ($tolerance !== null) {
            $workflow['tolerance'] = $tolerance;
        }
        $attributes = [
            'core.attr.workflow.four_eyes_required' => $workflow['four_eyes_required'],
            'core.attr.workflow.self_approval' => $selfApproval,
            'core.attr.workflow.on_call' => $workflow['on_call'],
            'core.attr.workflow.maintenance_window' => $maintenance,
        ];
        if ($state !== null) $attributes['core.attr.workflow.state'] = $state;
        if ($approvalId !== null) $attributes['core.attr.workflow.approval_id'] = $approvalId;
        if ($stepId !== null) $attributes['core.attr.workflow.step_id'] = $stepId;
        if ($roleSlotId !== null) {
            $attributes['core.attr.workflow.role_slot_id'] = $roleSlotId;
            $attributes['core.attr.role_slot.id'] = $roleSlotId;
        }
        if ($requesterId !== null) $attributes['core.attr.workflow.requester_id'] = $requesterId;
        if ($approverId !== null) $attributes['core.attr.workflow.approver_id'] = $approverId;
        if ($delegatedFrom !== null) $attributes['core.attr.workflow.delegated_from'] = $delegatedFrom;
        if ($delegatedTo !== null) $attributes['core.attr.workflow.delegated_to'] = $delegatedTo;
        if ($validFrom !== null) $attributes['core.attr.workflow.valid_from'] = $validFrom;
        if ($validUntil !== null) $attributes['core.attr.workflow.valid_until'] = $validUntil;
        if ($tolerance !== null) $attributes['core.attr.workflow.tolerance'] = $tolerance;
        $occupants = $value(['role_slot_occupant_ids', 'roleSlotOccupantIds']);
        if (is_array($occupants)) {
            $list = array_values(array_unique(array_filter(array_map(static fn (mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $occupants))));
            $attributes['core.attr.role_slot.occupant_ids'] = $list;
        }
        return ['workflow' => $workflow, 'attributes' => $attributes];
    }
}
