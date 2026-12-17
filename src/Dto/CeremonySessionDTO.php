<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** Persisted state for a single-facilitator / shared-screen ceremony session. */
final class CeremonySessionDTO
{
    /**
     * @param array<string, array<string, mixed>> $stepStates
     * @param array<int, array<string, mixed>> $decisionLog
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public string $ceremonyId,
        public string $contextId,
        public string $status,
        public int $currentStepIndex,
        public array $stepStates,
        public array $decisionLog,
        public string $summary,
        public ?string $facilitatorId,
        public int $timerSeconds,
        public ?string $startedAt,
        public ?string $completedAt,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $stepStates = [];
        if (is_array($data['stepStates'] ?? null)) {
            foreach ($data['stepStates'] as $key => $state) {
                if (is_string($key) && is_array($state)) {
                    $stepStates[$key] = $state;
                }
            }
        }
        $decisionLog = [];
        if (is_array($data['decisionLog'] ?? null)) {
            foreach ($data['decisionLog'] as $row) {
                if (is_array($row)) {
                    $decisionLog[] = $row;
                }
            }
        }
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            (string) ($data['ceremonyId'] ?? ''),
            (string) ($data['contextId'] ?? ''),
            (string) ($data['status'] ?? 'planned'),
            max(0, (int) ($data['currentStepIndex'] ?? 0)),
            $stepStates,
            $decisionLog,
            (string) ($data['summary'] ?? ''),
            $nullable('facilitatorId'),
            max(15, (int) ($data['timerSeconds'] ?? 300)),
            $nullable('startedAt'),
            $nullable('completedAt'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'projectId' => $this->projectId,
            'ceremonyId' => $this->ceremonyId,
            'contextId' => $this->contextId,
            'status' => $this->status,
            'currentStepIndex' => $this->currentStepIndex,
            'stepStates' => $this->stepStates,
            'decisionLog' => array_values($this->decisionLog),
            'summary' => $this->summary,
            'facilitatorId' => $this->facilitatorId,
            'timerSeconds' => $this->timerSeconds,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
