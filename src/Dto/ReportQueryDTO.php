<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\Input;

/**
 * Normalised reporting query: explicit tenant timezone date range, optional
 * filters and a bounded row limit shared by JSON and SQL read paths.
 */
final class ReportQueryDTO
{
    public function __construct(
        public string $tenantId,
        public string $fromDate,
        public string $toDate,
        public string $timezone,
        public string $fromUtc,
        public string $toUtc,
        public ?string $serviceId = null,
        public ?string $groupId = null,
        public ?string $customerOrganisationId = null,
        public ?string $contractId = null,
        public ?string $priority = null,
        public ?string $category = null,
        public int $limit = 2000,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $limits
     */
    public static function fromInput(AuthContextDTO $ctx, array $input, array $limits): self
    {
        $errors = [];
        $tzName = trim((string) ($input['timezone'] ?? ''));
        if ($tzName === '') {
            $tzName = trim((string) ($ctx->tenant->timezone ?? 'UTC')) ?: 'UTC';
        }
        try {
            $tz = new DateTimeZone($tzName);
        } catch (\Throwable) {
            $errors['timezone'] = 'Select a valid IANA timezone.';
            $tz = new DateTimeZone('UTC');
            $tzName = 'UTC';
        }
        $nowLocal = new DateTimeImmutable('now', $tz);
        $toDate = trim((string) ($input['to'] ?? ''));
        $fromDate = trim((string) ($input['from'] ?? ''));
        if ($toDate === '') {
            $toDate = $nowLocal->format('Y-m-d');
        }
        if ($fromDate === '') {
            $fromDate = $nowLocal->modify('-29 days')->format('Y-m-d');
        }
        $parse = static function (string $value) use ($tz): ?DateTimeImmutable {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                return null;
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
            return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
        };
        $from = $parse($fromDate);
        $to = $parse($toDate);
        if ($from === null) {
            $errors['from'] = 'Enter a valid start date (YYYY-MM-DD).';
        }
        if ($to === null) {
            $errors['to'] = 'Enter a valid end date (YYYY-MM-DD).';
        }
        if ($from !== null && $to !== null) {
            if ($from > $to) {
                $errors['to'] = 'The end date must be on or after the start date.';
            }
            $maxRangeDays = max(1, (int) ($limits['maxRangeDays'] ?? 3660));
            if ((int) $from->diff($to)->days > $maxRangeDays) {
                $errors['to'] = sprintf('Select a date range of %d days or fewer.', $maxRangeDays);
            }
        }
        $defaultLimit = max(1, (int) ($limits['defaultRowLimit'] ?? 2000));
        $maxLimit = max($defaultLimit, (int) ($limits['maxRowLimit'] ?? 5000));
        $limitRaw = $input['limit'] ?? null;
        $limit = ($limitRaw === null || $limitRaw === '') ? $defaultLimit : Input::int($limitRaw, $defaultLimit);
        if ($limit === null || $limit < 1) {
            $errors['limit'] = 'Row limit must be a positive integer.';
            $limit = $defaultLimit;
        }
        $limit = min($maxLimit, (int) $limit);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $fromStart = $from->setTime(0, 0, 0, 0)->setTimezone(new DateTimeZone('UTC'));
        $toEnd = $to->setTime(23, 59, 59, 999000)->setTimezone(new DateTimeZone('UTC'));
        $format = static fn (DateTimeImmutable $d): string => $d->format('Y-m-d\TH:i:s.v\Z');
        $clean = static function (mixed $v): ?string {
            if (!is_string($v)) {
                return null;
            }
            $v = trim($v);
            return $v === '' ? null : $v;
        };
        return new self(
            $ctx->tenant->id,
            $fromDate,
            $toDate,
            $tzName,
            $format($fromStart),
            $format($toEnd),
            $clean($input['serviceId'] ?? null),
            $clean($input['groupId'] ?? null),
            $clean($input['customerOrganisationId'] ?? null),
            $clean($input['contractId'] ?? null),
            $clean($input['priority'] ?? null),
            $clean($input['category'] ?? null),
            (int) $limit,
        );
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'from' => $this->fromDate,
            'to' => $this->toDate,
            'timezone' => $this->timezone,
            'fromUtc' => $this->fromUtc,
            'toUtc' => $this->toUtc,
            'serviceId' => $this->serviceId,
            'groupId' => $this->groupId,
            'customerOrganisationId' => $this->customerOrganisationId,
            'contractId' => $this->contractId,
            'priority' => $this->priority,
            'category' => $this->category,
            'limit' => $this->limit,
        ];
    }
}
