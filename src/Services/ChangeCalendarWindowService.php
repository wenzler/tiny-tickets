<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeCalendarWindowRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeCalendarWindowDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Change freeze/blackout and maintenance windows. Freeze windows block
 * submission, approval and start of overlapping changes; maintenance windows
 * are planning aids on the change calendar.
 */
final class ChangeCalendarWindowService
{
    public const TYPE_FREEZE = 'freeze';
    public const TYPE_MAINTENANCE = 'maintenance';

    public function __construct(
        private readonly ChangeCalendarWindowRepositoryInterface $repo,
        private readonly AssetRepositoryInterface $assets,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission);
    }

    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsAnyCapability($ctx, $permissions) : $ctx->canAny($permissions);
    }

    /** @return ChangeCalendarWindowDTO[] */
    public function allForTenant(string $tenantId, bool $activeOnly = false): array
    {
        return array_values(array_filter(
            $this->repo->forTenant($tenantId),
            static fn (ChangeCalendarWindowDTO $w): bool => !$activeOnly || $w->active
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listApi(AuthContextDTO $ctx, bool $activeOnly = false): array
    {
        if (!$this->allowsAny($ctx, ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'])) {
            throw HttpException::forbidden('You do not have permission to view change calendar windows.');
        }
        $assets = $this->assetMap($ctx->tenant->id);
        return array_map(
            fn (ChangeCalendarWindowDTO $w): array => $this->toApi($w, $assets),
            $this->allForTenant($ctx->tenant->id, $activeOnly)
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rowsForRange(string $tenantId, string $fromIso, string $toIso): array
    {
        $assets = $this->assetMap($tenantId);
        $rows = [];
        foreach ($this->allForTenant($tenantId, true) as $window) {
            if ($window->start >= $toIso || $window->end <= $fromIso) {
                continue;
            }
            $rows[] = $this->toApi($window, $assets);
        }
        return $rows;
    }

    public function create(AuthContextDTO $ctx, array $input): ChangeCalendarWindowDTO
    {
        $this->requireManage($ctx);
        $now = Dates::now();
        $clean = $this->validate($ctx, $input, null);
        $window = new ChangeCalendarWindowDTO(
            id: Ids::new('cw'),
            tenantId: $ctx->tenant->id,
            name: $clean['name'],
            type: $clean['type'],
            start: $clean['start'],
            end: $clean['end'],
            description: $clean['description'],
            assetIds: $clean['assetIds'],
            active: true,
            createdById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->save($window);
        return $window;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ChangeCalendarWindowDTO
    {
        $this->requireManage($ctx);
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Calendar window not found.', 'calendar_window_not_found');
        }
        $raw = array_merge($existing->toArray(), $input);
        $clean = $this->validate($ctx, $raw, $existing);
        $window = new ChangeCalendarWindowDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            name: $clean['name'],
            type: $clean['type'],
            start: $clean['start'],
            end: $clean['end'],
            description: $clean['description'],
            assetIds: $clean['assetIds'],
            active: Input::has($input, 'active') ? Input::bool($input['active'], $existing->active) : $existing->active,
            createdById: $existing->createdById,
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        $this->repo->save($window);
        return $window;
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $this->requireManage($ctx);
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Calendar window not found.', 'calendar_window_not_found');
        }
        $this->repo->delete($ctx->tenant->id, $id);
    }

    /**
     * Active freeze windows overlapping the candidate change window. A freeze
     * with no asset ids applies globally; otherwise it must share an affected CI.
     *
     * @return array<int, array<string, mixed>>
     */
    public function freezeConflicts(ChangeDTO $candidate, ?array $assets = null): array
    {
        if ($candidate->plannedStart === '' || $candidate->plannedEnd === '') {
            return [];
        }
        return $this->freezeConflictsForWindow($candidate->tenantId, $candidate->plannedStart, $candidate->plannedEnd, $candidate->assetIds, $assets);
    }

    /**
     * Active freeze windows overlapping an arbitrary UTC window for a set of
     * affected CIs. Used by release deployment checks across the whole release
     * window as well as individual changes.
     *
     * @param string[] $assetIds
     * @param array<string, AssetDTO>|null $assets
     * @return array<int, array<string, mixed>>
     */
    public function freezeConflictsForWindow(string $tenantId, string $start, string $end, array $assetIds, ?array $assets = null): array
    {
        if ($start === '' || $end === '') {
            return [];
        }
        $assets = $assets ?? $this->assetMap($tenantId);
        $out = [];
        foreach ($this->allForTenant($tenantId, true) as $window) {
            if ($window->type !== self::TYPE_FREEZE) {
                continue;
            }
            if ($start >= $window->end || $window->start >= $end) {
                continue;
            }
            if ($window->assetIds !== [] && array_intersect($assetIds, $window->assetIds) === []) {
                continue;
            }
            $out[] = $this->toApi($window, $assets) + ['appliesToAll' => $window->assetIds === []];
        }
        return $out;
    }

    /** @param array<string, AssetDTO> $assets */
    public function toApi(ChangeCalendarWindowDTO $w, array $assets = []): array
    {
        $data = $w->toArray();
        $labels = [];
        foreach ($w->assetIds as $assetId) {
            if (isset($assets[$assetId])) {
                $labels[] = ['id' => $assetId, 'ciNumber' => $assets[$assetId]->ciNumber, 'name' => $assets[$assetId]->name];
            }
        }
        $data['assets'] = $labels;
        $data['appliesToAll'] = $w->assetIds === [];
        return $data;
    }

    /** @param string[] $ids @return array<int, array{id:string,ciNumber:string,name:string}> */
    public function assetLabels(string $tenantId, array $ids): array
    {
        $assets = $this->assetMap($tenantId);
        return array_map(
            static fn (string $id): array => ['id' => $id, 'ciNumber' => $assets[$id]->ciNumber, 'name' => $assets[$id]->name],
            array_values(array_filter($ids, static fn (string $id): bool => isset($assets[$id])))
        );
    }

    /** @return array<string, AssetDTO> */
    private function assetMap(string $tenantId): array
    {
        $map = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $map[$asset->id] = $asset;
        }
        return $map;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:changes.manage')) {
            throw HttpException::forbidden('You do not have permission to manage change calendar windows.');
        }
    }

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?ChangeCalendarWindowDTO $existing): array
    {
        $errors = [];
        $name = Input::str($input, 'name', '') ?? '';
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            $errors['name'] = 'Name must be between 3 and 120 characters.';
        }
        $type = Input::str($input, 'type', self::TYPE_FREEZE) ?? self::TYPE_FREEZE;
        if (!in_array($type, [self::TYPE_FREEZE, self::TYPE_MAINTENANCE], true)) {
            $errors['type'] = 'Select freeze or maintenance window.';
        }
        $start = $this->normalizeDateTime($input['start'] ?? null);
        if ($start === null) {
            $errors['start'] = 'Enter a valid UTC start date and time.';
        }
        $end = $this->normalizeDateTime($input['end'] ?? null);
        if ($end === null) {
            $errors['end'] = 'Enter a valid UTC end date and time.';
        }
        if ($start !== null && $end !== null && !isset($errors['start']) && !isset($errors['end'])) {
            if ($end <= $start) {
                $errors['end'] = 'End must be after start.';
            } elseif (Dates::diffMs($start, $end) > 366 * 24 * 60 * 60 * 1000) {
                $errors['end'] = 'A calendar window can span at most 366 days.';
            }
        }
        $description = Input::str($input, 'description', '') ?? '';
        if (mb_strlen($description) > 1000) {
            $errors['description'] = 'Description must be 1000 characters or fewer.';
        }
        $assetIds = Input::stringList($input['assetIds'] ?? []);
        foreach ($assetIds as $assetId) {
            if ($this->assets->find($ctx->tenant->id, $assetId) === null) {
                $errors['assetIds'] = 'One or more selected configuration items do not exist in this tenant.';
                break;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'name' => trim($name),
            'type' => $type,
            'start' => $start,
            'end' => $end,
            'description' => trim($description),
            'assetIds' => $assetIds,
        ];
    }

    private function normalizeDateTime(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) === 1) {
            $value .= ':00Z';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value) !== 1) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
