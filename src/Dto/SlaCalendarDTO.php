<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Tenant business calendar for SLA clocks: weekly working intervals in an IANA
 * timezone, holiday/exception dates, 24/7 override and optional assignments to
 * support groups, configuration items/services and customer contracts.
 */
final class SlaCalendarDTO
{
    /**
     * @param array<int, array{day:int,start:string,end:string}> $intervals
     * @param array<int, array{date:string,label:string}> $holidays
     * @param string[] $supportGroupIds
     * @param string[] $assetIds
     * @param string[] $contractIds
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $timezone,
        public bool $is24x7,
        public array $intervals,
        public array $holidays,
        public array $supportGroupIds,
        public array $assetIds,
        public array $contractIds,
        public bool $isDefault,
        public bool $active,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $intervals = [];
        foreach (($data['intervals'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $intervals[] = [
                'day' => (int) ($row['day'] ?? 0),
                'start' => (string) ($row['start'] ?? '09:00'),
                'end' => (string) ($row['end'] ?? '17:00'),
            ];
        }
        $holidays = [];
        foreach (($data['holidays'] ?? []) as $row) {
            if (is_string($row)) {
                $holidays[] = ['date' => $row, 'label' => ''];
            } elseif (is_array($row) && isset($row['date'])) {
                $holidays[] = ['date' => (string) $row['date'], 'label' => (string) ($row['label'] ?? '')];
            }
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['timezone'] ?? 'UTC'),
            (bool) ($data['is24x7'] ?? false),
            $intervals,
            $holidays,
            self::stringList($data['supportGroupIds'] ?? []),
            self::stringList($data['assetIds'] ?? []),
            self::stringList($data['contractIds'] ?? []),
            (bool) ($data['isDefault'] ?? false),
            (bool) ($data['active'] ?? true),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'timezone' => $this->timezone,
            'is24x7' => $this->is24x7,
            'intervals' => array_values($this->intervals),
            'holidays' => array_values($this->holidays),
            'supportGroupIds' => array_values($this->supportGroupIds),
            'assetIds' => array_values($this->assetIds),
            'contractIds' => array_values($this->contractIds),
            'isDefault' => $this->isDefault,
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /** @return string[] */
    private static function stringList(mixed $value): array
    {
        $out = [];
        if (!is_array($value)) {
            return $out;
        }
        foreach ($value as $item) {
            if (is_string($item) && $item !== '' && !in_array($item, $out, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
