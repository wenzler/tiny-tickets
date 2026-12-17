<?php
declare(strict_types=1);
namespace TinyTickets\Dto;

/** A dated live standup meeting session: speaking order, current speaker and timer. */
final class StandupSessionDTO
{
    /** @param string[] $speakingOrder @param string[] $spokenUserIds */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $projectId,
        public string $date,
        public array $speakingOrder,
        public array $spokenUserIds,
        public ?string $currentSpeakerId,
        public int $timerSeconds,
        public string $status,
        public ?string $startedAt,
        public ?string $completedAt,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $ids = static function (mixed $raw): array {
            $out = [];
            if (is_array($raw)) {
                foreach ($raw as $id) {
                    if (is_string($id) && $id !== '' && !in_array($id, $out, true)) {
                        $out[] = $id;
                    }
                }
            }
            return $out;
        };
        $nullable = static fn (string $key): ?string => isset($data[$key]) && $data[$key] !== '' ? (string) $data[$key] : null;
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['projectId'] ?? ''),
            (string) ($data['date'] ?? ''),
            $ids($data['speakingOrder'] ?? []),
            $ids($data['spokenUserIds'] ?? []),
            $nullable('currentSpeakerId'),
            max(15, (int) ($data['timerSeconds'] ?? 120)),
            (string) ($data['status'] ?? 'planned'),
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
            'date' => $this->date,
            'speakingOrder' => array_values($this->speakingOrder),
            'spokenUserIds' => array_values($this->spokenUserIds),
            'currentSpeakerId' => $this->currentSpeakerId,
            'timerSeconds' => $this->timerSeconds,
            'status' => $this->status,
            'startedAt' => $this->startedAt,
            'completedAt' => $this->completedAt,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
