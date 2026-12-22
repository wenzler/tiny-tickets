<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ContractRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\SlaCalendarRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SlaCalendarDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Tenant business calendars and working-time SLA arithmetic.
 *
 * Calendar resolution precedence for an entity: linked contract -> affected
 * CI/service (first linked asset match) -> support group -> tenant default
 * calendar -> 24/7 fallback when no calendar is assigned. Weekly intervals are
 * interpreted in the calendar's IANA timezone; holidays are local calendar
 * dates. Working-minute additions are exact to the millisecond (no rounding
 * beyond the configured whole-minute target). DST gaps/overlaps follow PHP's
 * IANA timezone normalisation.
 */
final class SlaCalendarService
{
    private const MAX_INTERVALS = 60;
    private const MAX_HOLIDAYS = 500;

    public function __construct(
        private readonly SlaCalendarRepositoryInterface $repo,
        private readonly AssetRepositoryInterface $assets,
        private readonly GroupRepositoryInterface $groups,
        private readonly ContractRepositoryInterface $contracts,
    ) {
    }

    /** @return SlaCalendarDTO[] */
    public function allForTenant(string $tenantId, bool $activeOnly = false): array
    {
        return array_values(array_filter(
            $this->repo->forTenant($tenantId),
            static fn (SlaCalendarDTO $c): bool => !$activeOnly || $c->active
        ));
    }

    /** @return array<int, array<string, mixed>> */
    public function listApi(AuthContextDTO $ctx, bool $activeOnly = false): array
    {
        return array_map(
            fn (SlaCalendarDTO $calendar): array => $this->toApi($calendar, $ctx->tenant->id),
            $this->allForTenant($ctx->tenant->id, $activeOnly)
        );
    }

    public function api(AuthContextDTO $ctx, string $id): array
    {
        $calendar = $this->repo->find($ctx->tenant->id, $id);
        if ($calendar === null) {
            throw HttpException::notFound('SLA calendar not found.', 'sla_calendar_not_found');
        }
        return $this->toApi($calendar, $ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): SlaCalendarDTO
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $calendar = new SlaCalendarDTO(
            id: Ids::new('slacal'),
            tenantId: $ctx->tenant->id,
            name: $clean['name'],
            timezone: $clean['timezone'],
            is24x7: $clean['is24x7'],
            intervals: $clean['intervals'],
            holidays: $clean['holidays'],
            supportGroupIds: $clean['supportGroupIds'],
            assetIds: $clean['assetIds'],
            contractIds: $clean['contractIds'],
            isDefault: $clean['isDefault'],
            active: $clean['active'],
            createdAt: $now,
            updatedAt: $now,
        );
        if ($calendar->isDefault) {
            $this->clearOtherDefaults($ctx->tenant->id, $calendar->id, $now);
        }
        $this->repo->save($calendar);
        return $calendar;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): SlaCalendarDTO
    {
        $this->requireManage($ctx);
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('SLA calendar not found.', 'sla_calendar_not_found');
        }
        $raw = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validate($ctx, $raw, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $calendar = new SlaCalendarDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            name: $clean['name'],
            timezone: $clean['timezone'],
            is24x7: $clean['is24x7'],
            intervals: $clean['intervals'],
            holidays: $clean['holidays'],
            supportGroupIds: $clean['supportGroupIds'],
            assetIds: $clean['assetIds'],
            contractIds: $clean['contractIds'],
            isDefault: $clean['isDefault'],
            active: $clean['active'],
            createdAt: $existing->createdAt,
            updatedAt: $now,
        );
        if ($calendar->isDefault) {
            $this->clearOtherDefaults($ctx->tenant->id, $calendar->id, $now);
        }
        $this->repo->save($calendar);
        return $calendar;
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $this->requireManage($ctx);
        if ($this->repo->find($ctx->tenant->id, $id) === null) {
            throw HttpException::notFound('SLA calendar not found.', 'sla_calendar_not_found');
        }
        $this->repo->delete($ctx->tenant->id, $id);
    }

    /**
     * Resolve the effective business calendar for an entity using contract ->
     * CI/service -> support group -> tenant default precedence.
     *
     * @param string[] $assetIds
     */
    public function resolveForEntity(string $tenantId, ?string $contractId, array $assetIds, ?string $groupId): ?SlaCalendarDTO
    {
        $calendars = $this->allForTenant($tenantId, true);
        if ($calendars === []) {
            return null;
        }
        if ($contractId !== null && $contractId !== '') {
            foreach ($calendars as $calendar) {
                if (in_array($contractId, $calendar->contractIds, true)) {
                    return $calendar;
                }
            }
        }
        foreach ($assetIds as $assetId) {
            foreach ($calendars as $calendar) {
                if (in_array($assetId, $calendar->assetIds, true)) {
                    return $calendar;
                }
            }
        }
        if ($groupId !== null && $groupId !== '') {
            foreach ($calendars as $calendar) {
                if (in_array($groupId, $calendar->supportGroupIds, true)) {
                    return $calendar;
                }
            }
        }
        foreach ($calendars as $calendar) {
            if ($calendar->isDefault) {
                return $calendar;
            }
        }
        return null;
    }

    /**
     * Add working minutes in a business calendar, skipping non-working days,
     * holidays and out-of-hours periods. No calendar or 24/7 returns exact UTC
     * addition matching the legacy SLA behaviour.
     */
    public function addWorkingMinutes(string $startIso, int $minutes, ?SlaCalendarDTO $calendar): string
    {
        if ($minutes <= 0) {
            return Dates::normalize($startIso);
        }
        if ($calendar === null || $calendar->is24x7) {
            return Dates::addMinutes($startIso, $minutes);
        }
        $tz = new DateTimeZone($calendar->timezone);
        $utc = new DateTimeZone('UTC');
        $start = new DateTimeImmutable($startIso);
        $startUtc = $start->setTimezone($utc);
        $cursorMs = self::dateTimeToMs($startUtc);
        $remainingMs = $minutes * 60_000;
        $local = $startUtc->setTimezone($tz);
        $date = $local->format('Y-m-d');
        $holidays = [];
        foreach ($calendar->holidays as $holiday) {
            $holidays[(string) ($holiday['date'] ?? '')] = true;
        }
        $intervalMap = [];
        foreach ($calendar->intervals as $interval) {
            $day = (int) ($interval['day'] ?? -1);
            if ($day >= 0 && $day <= 6) {
                $intervalMap[$day][] = ['start' => (string) $interval['start'], 'end' => (string) $interval['end']];
            }
        }
        for ($guard = 0; $guard < 3660; $guard++) {
            [$year, $month, $day] = array_map('intval', explode('-', $date));
            $dayCheck = checkdate($month, $day, $year) ? new DateTimeImmutable($date . ' 12:00:00', $tz) : null;
            if ($dayCheck === null) {
                break;
            }
            if (!isset($holidays[$date])) {
                $dow = (int) $dayCheck->format('w');
                $intervals = $intervalMap[$dow] ?? [];
                usort($intervals, static fn (array $a, array $b): int => self::timeToMinutes($a['start']) <=> self::timeToMinutes($b['start']));
                foreach ($intervals as $interval) {
                    $startLocal = new DateTimeImmutable($date . ' ' . $interval['start'], $tz);
                    if ($interval['end'] === '24:00') {
                        $endLocal = (new DateTimeImmutable($date . ' 00:00:00', $tz))->modify('+1 day');
                    } else {
                        $endLocal = new DateTimeImmutable($date . ' ' . $interval['end'], $tz);
                    }
                    $intervalStart = self::dateTimeToMs($startLocal->setTimezone($utc));
                    $intervalEnd = self::dateTimeToMs($endLocal->setTimezone($utc));
                    if ($intervalEnd <= $cursorMs) {
                        continue;
                    }
                    $effectiveStart = max($intervalStart, $cursorMs);
                    $available = $intervalEnd - $effectiveStart;
                    if ($available <= 0) {
                        continue;
                    }
                    if ($remainingMs <= $available) {
                        return self::msToIso($effectiveStart + $remainingMs);
                    }
                    $remainingMs -= $available;
                    $cursorMs = $intervalEnd;
                }
            }
            $date = $dayCheck->modify('+1 day')->format('Y-m-d');
        }
        throw new \RuntimeException('Unable to calculate the SLA due date within the configured business calendar range.');
    }

    /** @return array<string, mixed> */
    public function toApi(SlaCalendarDTO $calendar, ?string $tenantId = null): array
    {
        $tenantId ??= $calendar->tenantId;
        $assetNames = [];
        $assetMap = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $assetMap[$asset->id] = $asset;
        }
        foreach ($calendar->assetIds as $id) {
            if (isset($assetMap[$id])) {
                $assetNames[] = ['id' => $id, 'label' => $assetMap[$id]->ciNumber . ' - ' . $assetMap[$id]->name];
            }
        }
        $groupMap = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groupMap[$group->id] = $group;
        }
        $groupNames = [];
        foreach ($calendar->supportGroupIds as $id) {
            if (isset($groupMap[$id])) {
                $groupNames[] = ['id' => $id, 'label' => $groupMap[$id]->name];
            }
        }
        $contractMap = [];
        foreach ($this->contracts->forTenant($tenantId) as $contract) {
            $contractMap[$contract->id] = $contract;
        }
        $contractNames = [];
        foreach ($calendar->contractIds as $id) {
            if (isset($contractMap[$id])) {
                $contractNames[] = ['id' => $id, 'label' => $contractMap[$id]->reference . ' - ' . $contractMap[$id]->name];
            }
        }
        return $calendar->toArray() + [
            'assets' => $assetNames,
            'supportGroups' => $groupNames,
            'contracts' => $contractNames,
        ];
    }

    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?SlaCalendarDTO $existing, array &$errors): array
    {
        $tenantId = $ctx->tenant->id;
        $name = trim(Input::str($input, 'name', '') ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Calendar name must be between 2 and 120 characters.';
        } else {
            foreach ($this->repo->forTenant($tenantId) as $calendar) {
                if ($calendar->id !== $existing?->id && strcasecmp($calendar->name, $name) === 0) {
                    $errors['name'] = 'Another SLA calendar already uses this name.';
                    break;
                }
            }
        }
        $timezone = trim(Input::str($input, 'timezone', 'UTC') ?? 'UTC');
        if ($timezone === '') {
            $timezone = 'UTC';
        }
        try {
            new DateTimeZone($timezone);
        } catch (\Throwable) {
            $errors['timezone'] = 'Select a valid IANA timezone (for example Europe/London or America/New_York).';
        }
        $is24x7 = Input::bool($input['is24x7'] ?? false, false);
        $intervalsInput = $input['intervals'] ?? ($input['weeklyIntervals'] ?? []);
        $intervals = $this->normalizeIntervals($intervalsInput, $errors);
        if (!$is24x7 && $intervals === [] && !isset($errors['intervals'])) {
            $errors['intervals'] = 'Add at least one working interval or enable 24/7 coverage.';
        }
        $rawHolidays = $input['holidays'] ?? [];
        $holidays = $this->normalizeHolidays($rawHolidays, $errors);
        $supportGroupIds = Input::stringList($input['supportGroupIds'] ?? []);
        foreach ($supportGroupIds as $groupId) {
            if ($this->groups->find($tenantId, $groupId) === null) {
                $errors['supportGroupIds'] = 'One or more support groups do not exist in this tenant.';
                break;
            }
        }
        $assetIds = Input::stringList($input['assetIds'] ?? []);
        foreach ($assetIds as $assetId) {
            if ($this->assets->find($tenantId, $assetId) === null) {
                $errors['assetIds'] = 'One or more configuration items do not exist in this tenant.';
                break;
            }
        }
        $contractIds = Input::stringList($input['contractIds'] ?? []);
        foreach ($contractIds as $contractId) {
            if ($this->contracts->find($tenantId, $contractId) === null) {
                $errors['contractIds'] = 'One or more contracts do not exist in this tenant.';
                break;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'name' => $name,
            'timezone' => $timezone,
            'is24x7' => $is24x7,
            'intervals' => $intervals,
            'holidays' => $holidays,
            'supportGroupIds' => $supportGroupIds,
            'assetIds' => $assetIds,
            'contractIds' => $contractIds,
            'isDefault' => array_key_exists('isDefault', $input) ? Input::bool($input['isDefault'], $existing?->isDefault ?? false) : ($existing?->isDefault ?? false),
            'active' => array_key_exists('active', $input) ? Input::bool($input['active'], $existing?->active ?? true) : ($existing?->active ?? true),
        ];
    }

    /** @return array<int, array{day:int,start:string,end:string}> */
    private function normalizeIntervals(mixed $raw, array &$errors): array
    {
        if (!is_array($raw)) {
            $errors['intervals'] = 'Working intervals must be a list of day/start/end rows.';
            return [];
        }
        if (count($raw) > self::MAX_INTERVALS) {
            $errors['intervals'] = 'A calendar can have at most ' . self::MAX_INTERVALS . ' working intervals.';
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $row) {
            if (!is_array($row)) {
                $errors['intervals'] = 'Each working interval needs day, start and end.';
                return [];
            }
            $day = Input::int($row['day'] ?? null);
            $start = trim((string) ($row['start'] ?? ''));
            $end = trim((string) ($row['end'] ?? ''));
            if ($day === null || $day < 0 || $day > 6) {
                $errors['intervals'] = 'Working interval day must be 0 (Sunday) to 6 (Saturday).';
                return [];
            }
            if (!$this->validTime($start, false) || !$this->validTime($end, true)) {
                $errors['intervals'] = 'Working interval times must use HH:MM (end may be 24:00).';
                return [];
            }
            if (self::timeToMinutes($end) <= self::timeToMinutes($start)) {
                $errors['intervals'] = 'Working interval end must be after its start.';
                return [];
            }
            $out[] = ['day' => $day, 'start' => $start, 'end' => $end];
        }
        usort($out, static fn (array $a, array $b): int => [$a['day'], $a['start']] <=> [$b['day'], $b['start']]);
        for ($i = 1, $count = count($out); $i < $count; $i++) {
            if ($out[$i]['day'] === $out[$i - 1]['day']) {
                $prevEnd = self::timeToMinutes($out[$i - 1]['end']);
                $thisStart = self::timeToMinutes($out[$i]['start']);
                if ($thisStart < $prevEnd) {
                    $errors['intervals'] = 'Working intervals on the same day cannot overlap.';
                    return [];
                }
            }
        }
        return $out;
    }

    /** @return array<int, array{date:string,label:string}> */
    private function normalizeHolidays(mixed $raw, array &$errors): array
    {
        $rows = [];
        if (is_string($raw)) {
            $lines = preg_split('/\r?\n/', $raw) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $rows[] = $line;
                }
            }
        } elseif (is_array($raw)) {
            $rows = array_values($raw);
        } else {
            $errors['holidays'] = 'Holidays must be dates or date/label rows.';
            return [];
        }
        if (count($rows) > self::MAX_HOLIDAYS) {
            $errors['holidays'] = 'A calendar can have at most ' . self::MAX_HOLIDAYS . ' holiday dates.';
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            if (is_string($row)) {
                $text = trim($row);
                if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s*[-,-:]\s*(.*))?$/u', $text, $match) === 1) {
                    $date = $match[1];
                    $label = trim((string) ($match[2] ?? ''));
                } else {
                    $errors['holidays'] = 'Holiday dates must use YYYY-MM-DD.';
                    return [];
                }
            } elseif (is_array($row)) {
                $date = trim((string) ($row['date'] ?? ''));
                $label = trim((string) ($row['label'] ?? ''));
            } else {
                $errors['holidays'] = 'Holiday dates must use YYYY-MM-DD.';
                return [];
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
                $errors['holidays'] = 'Holiday date is invalid: ' . $date;
                return [];
            }
            if (mb_strlen($label) > 120) {
                $errors['holidays'] = 'Holiday labels must be 120 characters or fewer.';
                return [];
            }
            if (isset($seen[$date])) {
                continue;
            }
            $seen[$date] = true;
            $out[] = ['date' => $date, 'label' => $label];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        return $out;
    }

    private function clearOtherDefaults(string $tenantId, string $keepId, string $now): void
    {
        foreach ($this->repo->forTenant($tenantId) as $other) {
            if ($other->id === $keepId || !$other->isDefault) {
                continue;
            }
            $other->isDefault = false;
            $other->updatedAt = $now;
            $this->repo->save($other);
        }
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'])) {
            throw HttpException::forbidden('You do not have permission to manage SLA calendars.');
        }
    }

    private function validTime(string $value, bool $allowEndOfDay): bool
    {
        if ($allowEndOfDay && $value === '24:00') {
            return true;
        }
        return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value) === 1;
    }

    private static function timeToMinutes(string $value): int
    {
        if ($value === '24:00') {
            return 1440;
        }
        [$hour, $minute] = array_map('intval', explode(':', $value));
        return $hour * 60 + $minute;
    }

    private static function dateTimeToMs(DateTimeImmutable $dt): int
    {
        return ((int) $dt->format('U')) * 1000 + (int) $dt->format('v');
    }

    private static function msToIso(int $ms): string
    {
        $seconds = intdiv($ms, 1000);
        $millis = $ms % 1000;
        if ($millis < 0) {
            $seconds--;
            $millis += 1000;
        }
        $dt = (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone('UTC'));
        return $dt->format('Y-m-d\TH:i:s') . sprintf('.%03dZ', $millis);
    }
}
