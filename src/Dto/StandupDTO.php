<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class StandupDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public string $date,
        public string $userId,
        public string $yesterday,
        public string $today,
        public string $blockers,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            (string) ($data['date'] ?? ''),
            (string) ($data['userId'] ?? ''),
            (string) ($data['yesterday'] ?? ''),
            (string) ($data['today'] ?? ''),
            (string) ($data['blockers'] ?? ''),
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
            'date' => $this->date,
            'userId' => $this->userId,
            'yesterday' => $this->yesterday,
            'today' => $this->today,
            'blockers' => $this->blockers,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
