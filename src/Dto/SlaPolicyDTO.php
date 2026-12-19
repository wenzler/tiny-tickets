<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Tenant-wide SLA policy: incident pause statuses, service-request
 * response/fulfilment targets by priority, change implementation targets by
 * change type, optional SR/change pause statuses and the near-breach threshold.
 */
final class SlaPolicyDTO
{
    /**
     * @param string[] $incidentPauseStatuses
     * @param array<string,int> $requestResponseMinutes
     * @param array<string,int> $requestFulfilmentMinutes
     * @param array<string,int> $changeImplementationMinutes
     * @param string[] $requestPauseStatuses
     * @param string[] $changePauseStatuses
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public array $incidentPauseStatuses,
        public array $requestResponseMinutes,
        public array $requestFulfilmentMinutes,
        public array $changeImplementationMinutes,
        public array $requestPauseStatuses,
        public array $changePauseStatuses,
        public int $nearBreachPercent,
        public string $createdAt,
        public string $updatedAt,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $intMap = static function (mixed $value): array {
            $out = [];
            if (is_array($value)) {
                foreach ($value as $key => $minutes) {
                    if (is_string($key) && (is_int($minutes) || is_numeric($minutes))) {
                        $out[$key] = (int) $minutes;
                    }
                }
            }
            return $out;
        };
        $strings = static function (mixed $value): array {
            $out = [];
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_string($item) && $item !== '' && !in_array($item, $out, true)) {
                        $out[] = $item;
                    }
                }
            }
            return $out;
        };
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            $strings($data['incidentPauseStatuses'] ?? ['on_hold']),
            $intMap($data['requestResponseMinutes'] ?? []),
            $intMap($data['requestFulfilmentMinutes'] ?? []),
            $intMap($data['changeImplementationMinutes'] ?? []),
            $strings($data['requestPauseStatuses'] ?? []),
            $strings($data['changePauseStatuses'] ?? []),
            max(1, min(100, (int) ($data['nearBreachPercent'] ?? 20))),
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
            'incidentPauseStatuses' => array_values($this->incidentPauseStatuses),
            'requestResponseMinutes' => $this->requestResponseMinutes,
            'requestFulfilmentMinutes' => $this->requestFulfilmentMinutes,
            'changeImplementationMinutes' => $this->changeImplementationMinutes,
            'requestPauseStatuses' => array_values($this->requestPauseStatuses),
            'changePauseStatuses' => array_values($this->changePauseStatuses),
            'nearBreachPercent' => $this->nearBreachPercent,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
