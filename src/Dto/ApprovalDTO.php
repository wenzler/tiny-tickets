<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** A reusable approval-chain request attached to a parent record. */
final class ApprovalDTO
{
    public const MODES = ['single', 'all', 'any', 'ordered'];
    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled', 'expired'];
    public const STEP_STATUSES = ['pending', 'approved', 'rejected', 'skipped', 'expired'];

    /**
     * @param array<int, array<string, mixed>> $steps
     * @param TimelineEventDTO[] $events
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $parentType,
        public string $parentId,
        public string $title,
        public string $chainName,
        public string $mode,
        public string $status,
        public string $requestedById,
        public string $requestedAt,
        public ?string $dueAt,
        public array $steps,
        public array $events,
        public bool $preventSelfApproval,
        public bool $allowSelfApproval,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $d): self
    {
        $steps = [];
        foreach (($d['steps'] ?? []) as $step) {
            if (!is_array($step)) {
                continue;
            }
            $steps[] = [
                'id' => (string) ($step['id'] ?? ''),
                'name' => (string) ($step['name'] ?? 'Approval'),
                'order' => (int) ($step['order'] ?? 1),
                'approverType' => in_array($step['approverType'] ?? 'user', ['user', 'role', 'group'], true) ? (string) $step['approverType'] : 'user',
                'approverId' => (string) ($step['approverId'] ?? ''),
                'approverLabel' => (string) ($step['approverLabel'] ?? ''),
                'status' => in_array($step['status'] ?? 'pending', self::STEP_STATUSES, true) ? (string) $step['status'] : 'pending',
                'decidedById' => isset($step['decidedById']) && $step['decidedById'] !== '' ? (string) $step['decidedById'] : null,
                'decidedByName' => isset($step['decidedByName']) && $step['decidedByName'] !== '' ? (string) $step['decidedByName'] : null,
                'decidedAt' => isset($step['decidedAt']) && $step['decidedAt'] !== '' ? (string) $step['decidedAt'] : null,
                'decisionNote' => (string) ($step['decisionNote'] ?? ''),
                'delegatedFromId' => isset($step['delegatedFromId']) && $step['delegatedFromId'] !== '' ? (string) $step['delegatedFromId'] : null,
                'selfApproved' => (bool) ($step['selfApproved'] ?? false),
            ];
        }
        $events = [];
        foreach (($d['events'] ?? []) as $event) {
            if (is_array($event)) {
                $events[] = TimelineEventDTO::fromArray($event);
            }
        }
        $n = static fn (string $k): ?string => isset($d[$k]) && $d[$k] !== '' ? (string) $d[$k] : null;
        $mode = in_array($d['mode'] ?? 'all', self::MODES, true) ? (string) $d['mode'] : 'all';
        $status = in_array($d['status'] ?? 'pending', self::STATUSES, true) ? (string) $d['status'] : 'pending';
        return new self(
            (string) ($d['id'] ?? ''),
            (string) ($d['tenantId'] ?? ''),
            (string) ($d['parentType'] ?? ''),
            (string) ($d['parentId'] ?? ''),
            (string) ($d['title'] ?? ''),
            (string) ($d['chainName'] ?? 'Approval'),
            $mode,
            $status,
            (string) ($d['requestedById'] ?? ''),
            (string) ($d['requestedAt'] ?? ''),
            $n('dueAt'),
            $steps,
            $events,
            (bool) ($d['preventSelfApproval'] ?? true),
            (bool) ($d['allowSelfApproval'] ?? false),
            (string) ($d['createdAt'] ?? ''),
            (string) ($d['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'tenantId' => $this->tenantId,
            'parentType' => $this->parentType, 'parentId' => $this->parentId,
            'title' => $this->title, 'chainName' => $this->chainName,
            'mode' => $this->mode, 'status' => $this->status,
            'requestedById' => $this->requestedById, 'requestedAt' => $this->requestedAt,
            'dueAt' => $this->dueAt, 'steps' => array_values($this->steps),
            'events' => array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $this->events),
            'preventSelfApproval' => $this->preventSelfApproval,
            'allowSelfApproval' => $this->allowSelfApproval,
            'createdAt' => $this->createdAt, 'updatedAt' => $this->updatedAt,
        ];
    }
}
