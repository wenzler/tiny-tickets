<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class ProjectDTO
{
    /** @param string[] $memberIds @param array<string, int> $wipLimits */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $key,
        public string $name,
        public string $description,
        public string $type,
        public string $status,
        public ?string $leadId,
        public array $memberIds,
        public ?string $startDate,
        public ?string $targetDate,
        public ?string $currentPhase,
        public int $sprintLengthDays,
        public array $wipLimits,
        public ?float $hourlyRate,
        public string $createdAt,
        public string $updatedAt,
        public bool $archived = false,
        public string $governanceFramework = 'standard',
        public ?string $currency = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $members = [];
        foreach (($data['memberIds'] ?? []) as $id) {
            if (is_string($id) && $id !== '' && !in_array($id, $members, true)) {
                $members[] = $id;
            }
        }
        $limits = [];
        if (is_array($data['wipLimits'] ?? null)) {
            foreach ($data['wipLimits'] as $key => $value) {
                if (is_string($key) && $key !== '' && is_numeric($value) && (int) $value >= 0) {
                    $limits[$key] = (int) $value;
                }
            }
        }
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        $hourlyRate = isset($data['hourlyRate']) && $data['hourlyRate'] !== '' && is_numeric($data['hourlyRate']) ? (float) $data['hourlyRate'] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            strtoupper(trim((string) ($data['key'] ?? ''))),
            (string) ($data['name'] ?? ''),
            (string) ($data['description'] ?? ''),
            (string) ($data['type'] ?? 'scrum'),
            (string) ($data['status'] ?? 'active'),
            $nullable('leadId'),
            $members,
            $nullable('startDate'),
            $nullable('targetDate'),
            $nullable('currentPhase'),
            max(1, (int) ($data['sprintLengthDays'] ?? 10)),
            $limits,
            $hourlyRate,
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['archived'] ?? false),
            (string) ($data['governanceFramework'] ?? 'standard'),
            isset($data['currency']) && trim((string) $data['currency']) !== '' ? strtoupper(trim((string) $data['currency'])) : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            'type' => $this->type,
            'status' => $this->status,
            'leadId' => $this->leadId,
            'memberIds' => array_values($this->memberIds),
            'startDate' => $this->startDate,
            'targetDate' => $this->targetDate,
            'currentPhase' => $this->currentPhase,
            'sprintLengthDays' => $this->sprintLengthDays,
            'wipLimits' => $this->wipLimits,
            'hourlyRate' => $this->hourlyRate,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'archived' => $this->archived,
            'governanceFramework' => $this->governanceFramework,
            'currency' => $this->currency,
        ];
    }
}
