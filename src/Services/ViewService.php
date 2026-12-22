<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\ViewRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ViewDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Saved cross-entity views ("search profiles"): named sets of sections across
 * incidents, changes, problems, service requests, knowledge and CIs with
 * per-section support-group filters, presets, key flags and keywords. Views
 * can be shared or private, one shared view can be the tenant default, and each
 * user can pin any accessible view as their personal default.
 */
final class ViewService
{
    private const ENTITIES = ['tickets', 'changes', 'problems', 'service_requests', 'knowledge', 'assets'];
    private const PREF_FILE = 'view_preferences.json';

    public function __construct(
        private readonly ViewRepositoryInterface $repo,
        private readonly TicketService $tickets,
        private readonly ChangeService $changes,
        private readonly ProblemService $problems,
        private readonly ServiceRequestService $serviceRequests,
        private readonly KnowledgeService $knowledge,
        private readonly AssetService $assets,
        private readonly AssetRepositoryInterface $assetRepo,
        private readonly GroupRepositoryInterface $groups,
        private readonly ItsmConfig $config,
        private readonly StorageInterface $store,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $operation, ?ViewDTO $view = null): bool
    {
        if ($this->authorization === null) {
            return match ($operation) {
                'create', 'manage' => $ctx->can('app:tiny_tickets:views.manage') || $ctx->isMasterAdmin(),
                'update', 'delete' => ($ctx->can('app:tiny_tickets:views.manage') || $ctx->isMasterAdmin())
                    && $view !== null
                    && ($view->ownerId === $ctx->user->id || $ctx->isMasterAdmin() || $ctx->can('core:admin.tenant')),
                'read' => $view !== null
                    && ($view->visibility === 'shared' || $view->ownerId === $ctx->user->id || $ctx->isMasterAdmin()),
                default => false,
            };
        }
        return $this->authorization->can(
            $ctx,
            'saved_view',
            $operation,
            $view !== null ? ViewPolicies::viewObject($view) : null
        );
    }

    private function viewVisible(AuthContextDTO $ctx, ViewDTO $view): bool
    {
        if ($this->authorization === null) {
            return $view->visibility === 'shared' || $view->ownerId === $ctx->user->id || $ctx->isMasterAdmin();
        }
        return $this->authorization->isVisible($ctx, 'saved_view', ViewPolicies::viewObject($view), 'read');
    }

    /** @return array<string, bool> */
    private function viewAccess(AuthContextDTO $ctx, ViewDTO $view): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'saved_view', ViewPolicies::viewObject($view), ViewPolicies::ACCESS_OPERATIONS);
        }
        $access = [];
        foreach (ViewPolicies::ACCESS_OPERATIONS as $operation) {
            $access[$operation] = $this->allows($ctx, $operation, $view);
        }
        return $access;
    }

    /** @return array{views:array<int,array<string,mixed>>,defaultViewId:?string,sharedDefaultViewId:?string} */
    public function overview(AuthContextDTO $ctx): array
    {
        $accessible = $this->accessible($ctx);
        $personal = $this->preference($ctx);
        $sharedDefault = $this->findSharedDefault($ctx->tenant->id);
        $defaultId = null;
        if ($personal !== null && in_array($personal, array_map(static fn (ViewDTO $v): string => $v->id, $accessible), true)) {
            $defaultId = $personal;
        } elseif ($sharedDefault !== null) {
            $defaultId = $sharedDefault->id;
        } elseif ($accessible !== []) {
            $defaultId = $accessible[0]->id;
        }
        $rows = array_map(fn (ViewDTO $v): array => $this->toApi($ctx, $v, $defaultId, $sharedDefault?->id, $personal), $accessible);
        return ['views' => $rows, 'defaultViewId' => $defaultId, 'sharedDefaultViewId' => $sharedDefault?->id];
    }

    /** @return ViewDTO[] */
    public function accessible(AuthContextDTO $ctx): array
    {
        $views = $this->repo->forTenant($ctx->tenant->id);
        $out = array_values(array_filter($views, fn (ViewDTO $view): bool => $this->viewVisible($ctx, $view)));
        usort($out, static function (ViewDTO $a, ViewDTO $b): int {
            $ad = $a->isDefault && $a->visibility === 'shared' ? 0 : 1;
            $bd = $b->isDefault && $b->visibility === 'shared' ? 0 : 1;
            return [$ad, $a->visibility === 'shared' ? 0 : 1, strtolower($a->name)] <=> [$bd, $b->visibility === 'shared' ? 0 : 1, strtolower($b->name)];
        });
        return $out;
    }

    public function create(AuthContextDTO $ctx, array $input): ViewDTO
    {
        $this->requireManage($ctx);
        $errors = [];
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $view = new ViewDTO(
            id: Ids::new('view'),
            tenantId: $ctx->tenant->id,
            ownerId: $ctx->user->id,
            name: $clean['name'],
            description: $clean['description'],
            icon: $clean['icon'],
            visibility: $clean['visibility'],
            isDefault: $clean['isDefault'],
            sections: $clean['sections'],
            createdAt: $now,
            updatedAt: $now,
        );
        if ($view->isDefault) {
            $this->clearSharedDefault($ctx->tenant->id, $view->id);
        }
        $this->repo->save($view);
        return $view;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ViewDTO
    {
        $this->requireManage($ctx, 'manage');
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('View not found.', 'view_not_found');
        }
        $this->assertCanEdit($ctx, $existing);
        $errors = [];
        $clean = $this->validate($ctx, array_merge($existing->toArray(), $input), $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $view = new ViewDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            ownerId: $existing->ownerId,
            name: $clean['name'],
            description: $clean['description'],
            icon: $clean['icon'],
            visibility: $clean['visibility'],
            isDefault: $clean['isDefault'],
            sections: $clean['sections'],
            createdAt: $existing->createdAt,
            updatedAt: Dates::now(),
        );
        if ($view->isDefault) {
            $this->clearSharedDefault($ctx->tenant->id, $view->id);
        }
        $this->repo->save($view);
        return $view;
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $this->requireManage($ctx, 'delete');
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('View not found.', 'view_not_found');
        }
        $this->assertCanEdit($ctx, $existing);
        $this->repo->delete($ctx->tenant->id, $id);
        if ($this->preference($ctx) === $id) {
            $this->writePreference($ctx, null);
        }
    }

    public function setDefault(AuthContextDTO $ctx, string $id, bool $default = true): void
    {
        $view = $this->findAccessibleOrFail($ctx, $id);
        if ($default) {
            $this->writePreference($ctx, $view->id);
        } elseif ($this->preference($ctx) === $view->id) {
            $this->writePreference($ctx, null);
        }
    }

    /** @return array<string,mixed> */
    public function run(AuthContextDTO $ctx, string $id): array
    {
        $view = $this->findAccessibleOrFail($ctx, $id);
        $sections = [];
        $total = 0;
        foreach ($view->sections as $section) {
            if (!is_array($section)) {
                continue;
            }
            $result = $this->runSection($ctx, $section);
            $total += (int) $result['total'];
            $sections[] = $result;
        }
        return [
            'view' => $this->toApi($ctx, $view, $this->overview($ctx)['defaultViewId'], $this->findSharedDefault($ctx->tenant->id)?->id, $this->preference($ctx)),
            'total' => $total,
            'sections' => $sections,
        ];
    }

    /** @return array<string,mixed> */
    private function runSection(AuthContextDTO $ctx, array $section): array
    {
        $entity = (string) ($section['entity'] ?? '');
        $label = trim((string) ($section['label'] ?? ''));
        $filters = is_array($section['filters'] ?? null) ? $section['filters'] : [];
        try {
            $result = match ($entity) {
                'tickets' => $this->runTickets($ctx, $filters),
                'changes' => $this->runChanges($ctx, $filters),
                'problems' => $this->runProblems($ctx, $filters),
                'service_requests' => $this->runServiceRequests($ctx, $filters),
                'knowledge' => $this->runKnowledge($ctx, $filters),
                'assets' => $this->runAssets($ctx, $filters),
                default => ['total' => 0, 'rows' => []],
            };
            return ['entity' => $entity, 'label' => $label, 'filters' => $filters, 'total' => $result['total'], 'rows' => $result['rows']];
        } catch (HttpException $e) {
            return ['entity' => $entity, 'label' => $label, 'filters' => $filters, 'total' => 0, 'rows' => [], 'error' => $e->getMessage()];
        }
    }

    /** @return array{total:int,rows:array<int,array<string,mixed>>} */
    private function runTickets(AuthContextDTO $ctx, array $f): array
    {
        $params = ['limit' => 100, 'sort' => 'updatedAt', 'order' => 'desc'];
        $preset = (string) ($f['preset'] ?? '');
        if ($preset === 'open') $params['statuses'] = $this->config->activeStatuses();
        elseif ($preset === 'unassigned') { $params['statuses'] = $this->config->activeStatuses(); $params['unassigned'] = 1; }
        elseif (in_array($preset, $this->config->statusIds(), true)) $params['status'] = $preset;
        if (!empty($f['unassigned']) && $preset !== 'unassigned') $params['unassigned'] = 1;
        if (!empty($f['assignedToMe'])) $params['assigneeId'] = 'me';
        if (!empty($f['openedByMe'])) $params['openedBy'] = 'me';
        if (($f['priority'] ?? '') !== '') $params['priority'] = (string) $f['priority'];
        if (($f['category'] ?? '') !== '') $params['category'] = (string) $f['category'];
        if (($f['search'] ?? '') !== '') $params['search'] = (string) $f['search'];
        if (!empty($f['groupIds'])) $params['groupIds'] = implode(',', $f['groupIds']);
        if (($f['archive'] ?? '') === 'include') $params['archived'] = 'include';
        $result = $this->tickets->list($ctx, $params);
        $rows = [];
        foreach ($result['rows'] as $row) {
            $rows[] = [
                'entity' => 'tickets', 'id' => $row['id'], 'reference' => $row['number'], 'title' => $row['title'],
                'status' => $row['status'], 'priority' => $row['priority'], 'category' => $row['category'] ?? null,
                'requesterName' => $row['requesterName'] ?? null, 'groupName' => $row['groupName'] ?? null,
                'assigneeName' => $row['assigneeName'] ?? null, 'updatedAt' => $row['updatedAt'],
                'url' => '#/tickets/' . rawurlencode($row['id']),
            ];
        }
        return ['total' => (int) $result['total'], 'rows' => $rows];
    }

    /** @return array{total:int,rows:array<int,array<string,mixed>>} */
    private function runChanges(AuthContextDTO $ctx, array $f): array
    {
        $overview = $this->changes->overview($ctx, !empty($f['openedByMe']) ? ['openedBy' => 'me'] : []);
        $all = array_merge($overview['current'] ?? [], $overview['upcoming'] ?? [], $overview['past'] ?? []);
        $assetGroups = [];
        foreach ($this->assetRepo->forTenant($ctx->tenant->id) as $asset) $assetGroups[$asset->id] = $asset->supportGroupId;
        $preset = (string) ($f['preset'] ?? '');
        $rows = [];
        foreach ($all as $c) {
            if ($preset === 'awaiting_approval' && $c['status'] !== 'submitted') continue;
            if ($preset === 'open' && !in_array($c['status'], ['draft', 'submitted', 'approved', 'in_progress'], true)) continue;
            if ($preset === 'upcoming' && $c['statusGroup'] !== 'upcoming') continue;
            if ($preset === 'in_progress' && $c['status'] !== 'in_progress') continue;
            if ($preset === 'past' && $c['statusGroup'] !== 'past') continue;
            if ($preset !== '' && !in_array($preset, ['awaiting_approval', 'open', 'upcoming', 'in_progress', 'past'], true) && $c['status'] !== $preset) continue;
            if (!empty($f['groupIds'])) {
                $groups = array_values(array_unique(array_filter(array_map(static fn (string $id) => $assetGroups[$id] ?? null, $c['assetIds'] ?? []))));
                if (array_intersect($groups, $f['groupIds']) === []) continue;
            }
            if (($f['search'] ?? '') !== '') {
                $hay = mb_strtolower(($c['reference'] ?? '') . ' ' . ($c['title'] ?? ''));
                if (!str_contains($hay, mb_strtolower((string) $f['search']))) continue;
            }
            if (($f['priority'] ?? '') !== '') {
                // For changes, priority maps to risk filter to keep the control reusable.
                if (($c['risk'] ?? '') !== $f['priority']) continue;
            }
            $rows[] = [
                'entity' => 'changes', 'id' => $c['id'], 'reference' => $c['reference'], 'title' => $c['title'],
                'status' => $c['status'], 'priority' => $c['risk'] ?? null, 'type' => $c['type'] ?? null,
                'plannedStart' => $c['plannedStart'] ?? null, 'plannedEnd' => $c['plannedEnd'] ?? null,
                'groupName' => null, 'assigneeName' => $c['createdByName'] ?? null,
                'updatedAt' => $c['updatedAt'], 'url' => '#/changes/' . rawurlencode($c['id']),
            ];
        }
        return ['total' => count($rows), 'rows' => array_slice($rows, 0, 100)];
    }

    /** @return array{total:int,rows:array<int,array<string,mixed>>} */
    private function runProblems(AuthContextDTO $ctx, array $f): array
    {
        $overview = $this->problems->overview($ctx, !empty($f['openedByMe']) ? ['openedBy' => 'me'] : []);
        $seen = [];
        $all = [];
        foreach (array_merge($overview['open'] ?? [], $overview['knownErrors'] ?? [], $overview['past'] ?? []) as $p) {
            $key = $p['id'];
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $all[] = $p;
        }
        $preset = (string) ($f['preset'] ?? '');
        $rows = [];
        foreach ($all as $p) {
            $status = $p['status'] ?? '';
            if ($preset === 'open' && in_array($status, ['resolved', 'closed', 'cancelled'], true)) continue;
            if ($preset === 'known_error' && $status !== 'known_error') continue;
            if ($preset === 'past' && !in_array($status, ['resolved', 'closed', 'cancelled'], true)) continue;
            if ($preset !== '' && !in_array($preset, ['open', 'known_error', 'past'], true) && $status !== $preset) continue;
            if (!empty($f['groupIds']) && !in_array($p['supportGroupId'] ?? null, $f['groupIds'], true)) continue;
            if (($f['priority'] ?? '') !== '' && ($p['priority'] ?? '') !== $f['priority']) continue;
            if (($f['search'] ?? '') !== '') {
                $hay = mb_strtolower(($p['reference'] ?? '') . ' ' . ($p['title'] ?? '') . ' ' . ($p['description'] ?? ''));
                if (!str_contains($hay, mb_strtolower((string) $f['search']))) continue;
            }
            $rows[] = [
                'entity' => 'problems', 'id' => $p['id'], 'reference' => $p['reference'], 'title' => $p['title'],
                'status' => $status, 'priority' => $p['priority'] ?? null, 'category' => $p['category'] ?? null,
                'groupName' => null, 'assigneeName' => $p['ownerName'] ?? null,
                'updatedAt' => $p['updatedAt'] ?? null, 'url' => '#/problems/' . rawurlencode($p['id']),
            ];
        }
        return ['total' => count($rows), 'rows' => array_slice($rows, 0, 100)];
    }

    /** @return array{total:int,rows:array<int,array<string,mixed>>} */
    private function runServiceRequests(AuthContextDTO $ctx, array $f): array
    {
        $overview = $this->serviceRequests->overview($ctx, !empty($f['openedByMe']) ? ['openedBy' => 'me'] : []);
        $preset = (string) ($f['preset'] ?? '');
        $rows = [];
        foreach ($overview['items'] ?? [] as $r) {
            $status = $r['status'] ?? '';
            if (in_array($preset, ['awaiting_approval', 'new'], true) && $status !== 'new') continue;
            if ($preset === 'open' && !in_array($status, ['new', 'approved', 'in_progress'], true)) continue;
            if ($preset === 'in_progress' && $status !== 'in_progress') continue;
            if ($preset === 'past' && !in_array($status, ['fulfilled', 'rejected', 'cancelled'], true)) continue;
            if ($preset !== '' && !in_array($preset, ['awaiting_approval', 'new', 'open', 'in_progress', 'past'], true) && $status !== $preset) continue;
            if (!empty($f['groupIds']) && !in_array($r['supportGroupId'] ?? null, $f['groupIds'], true)) continue;
            if (($f['priority'] ?? '') !== '' && ($r['priority'] ?? '') !== $f['priority']) continue;
            if (($f['search'] ?? '') !== '') {
                $hay = mb_strtolower(($r['reference'] ?? '') . ' ' . ($r['title'] ?? '') . ' ' . ($r['description'] ?? ''));
                if (!str_contains($hay, mb_strtolower((string) $f['search']))) continue;
            }
            $rows[] = [
                'entity' => 'service_requests', 'id' => $r['id'], 'reference' => $r['reference'], 'title' => $r['title'],
                'status' => $status, 'priority' => $r['priority'] ?? null,
                'catalogueItemName' => $r['catalogueItemName'] ?? null, 'catalogItem' => $r['catalogItem'] ?? null,
                'requesterName' => $r['requesterName'] ?? null, 'groupName' => null, 'assigneeName' => null,
                'updatedAt' => $r['updatedAt'] ?? null, 'url' => '#/service-requests?open=' . rawurlencode($r['id']),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')) ?: strcmp($a['id'], $b['id']));
        return ['total' => count($rows), 'rows' => array_slice($rows, 0, 100)];
    }

    /** @return array{total:int,rows:array<int,array<string,mixed>>} */
    private function runKnowledge(AuthContextDTO $ctx, array $f): array
    {
        $overview = $this->knowledge->overview($ctx, !empty($f['openedByMe']) ? ['mine' => '1'] : []);
        $preset = (string) ($f['preset'] ?? '');
        $rows = [];
        foreach ($overview['items'] ?? [] as $k) {
            $status = $k['status'] ?? '';
            if ($preset === 'open' && !in_array($status, ['draft', 'in_review'], true)) continue;
            if ($preset === 'published' && $status !== 'published') continue;
            if ($preset === 'draft' && $status !== 'draft') continue;
            if ($preset !== '' && !in_array($preset, ['open', 'published', 'draft'], true) && $status !== $preset) continue;
            if (($f['search'] ?? '') !== '') {
                $hay = mb_strtolower(($k['reference'] ?? '') . ' ' . ($k['title'] ?? '') . ' ' . ($k['summary'] ?? ''));
                if (!str_contains($hay, mb_strtolower((string) $f['search']))) continue;
            }
            if (($f['category'] ?? '') !== '' && ($k['category'] ?? '') !== $f['category']) continue;
            if (!empty($f['groupIds'])) {
                $assets = $this->assetsForGroups($ctx->tenant->id, $f['groupIds']);
                if (empty(array_intersect($k['assetIds'] ?? [], $assets))) continue;
            }
            $rows[] = [
                'entity' => 'knowledge', 'id' => $k['id'], 'reference' => $k['reference'], 'title' => $k['title'],
                'status' => $status, 'priority' => null, 'summary' => $k['summary'] ?? '',
                'groupName' => null, 'assigneeName' => null,
                'updatedAt' => $k['updatedAt'] ?? null, 'url' => '#/knowledge',
            ];
        }
        return ['total' => count($rows), 'rows' => array_slice($rows, 0, 100)];
    }

    /** @return array{total:int,rows:array<int,array<string,mixed>>} */
    private function runAssets(AuthContextDTO $ctx, array $f): array
    {
        $all = $this->assets->list($ctx);
        $preset = (string) ($f['preset'] ?? '');
        $rows = [];
        foreach ($all as $a) {
            if ($preset === 'active' && $a->lifecycleStatus !== 'active') continue;
            if (in_array($preset, ['server', 'switch', 'room', 'rack', 'service', 'software', 'database', 'application', 'network'], true) && $a->type !== $preset) continue;
            if ($preset !== '' && !in_array($preset, ['active', 'server', 'switch', 'room', 'rack', 'service', 'software', 'database', 'application', 'network'], true) && $a->lifecycleStatus !== $preset) continue;
            if (($f['type'] ?? '') !== '' && $a->type !== $f['type']) continue;
            if (!empty($f['groupIds']) && !in_array($a->supportGroupId, $f['groupIds'], true)) continue;
            if (!empty($f['openedByMe']) && $a->ownerId !== $ctx->user->id) continue;
            if (($f['criticality'] ?? '') !== '' && $a->criticality !== $f['criticality']) continue;
            if (($f['environment'] ?? '') !== '' && $a->environment !== $f['environment']) continue;
            if (($f['search'] ?? '') !== '') {
                $hay = mb_strtolower(implode(' ', [$a->ciNumber, $a->name, (string) $a->hostname, (string) $a->operatingSystem, (string) $a->vendor, (string) $a->model]));
                if (!str_contains($hay, mb_strtolower((string) $f['search']))) continue;
            }
            $rows[] = [
                'entity' => 'assets', 'id' => $a->id, 'reference' => $a->ciNumber, 'title' => $a->name,
                'status' => $a->lifecycleStatus, 'priority' => $a->criticality, 'type' => $a->type,
                'environment' => $a->environment, 'groupName' => null, 'assigneeName' => null,
                'updatedAt' => $a->updatedAt, 'url' => '#/configuration?view=' . rawurlencode($a->id),
            ];
        }
        return ['total' => count($rows), 'rows' => array_slice($rows, 0, 100)];
    }

    /** @param string[] $groupIds @return string[] */
    private function assetsForGroups(string $tenantId, array $groupIds): array
    {
        $ids = [];
        foreach ($this->assetRepo->forTenant($tenantId) as $asset) {
            if ($asset->supportGroupId !== null && in_array($asset->supportGroupId, $groupIds, true)) $ids[] = $asset->id;
        }
        return $ids;
    }

    /** @return array<string,mixed> */
    private function toApi(AuthContextDTO $ctx, ViewDTO $v, ?string $defaultId, ?string $sharedDefaultId, ?string $personalId): array
    {
        $data = $v->toArray();
        $data['isShared'] = $v->visibility === 'shared';
        $data['isPersonalDefault'] = $personalId === $v->id;
        $data['isSharedDefault'] = $v->isDefault && $v->visibility === 'shared' && $sharedDefaultId === $v->id;
        $data['isEffectiveDefault'] = $defaultId === $v->id;
        $access = $this->viewAccess($ctx, $v);
        $data['access'] = $access;
        $data['canEdit'] = (bool) ($access['update'] ?? false);
        $data['canDelete'] = (bool) ($access['delete'] ?? false);
        $data['sectionCount'] = count($v->sections);
        return $data;
    }

    /** @return array<string, mixed> */
    public function viewApi(AuthContextDTO $ctx, ViewDTO $v): array
    {
        return $this->toApi($ctx, $v, null, null, null);
    }

    private function findAccessibleOrFail(AuthContextDTO $ctx, string $id): ViewDTO
    {
        $view = $this->repo->find($ctx->tenant->id, $id);
        if ($view === null || !$this->viewVisible($ctx, $view)) {
            throw HttpException::notFound('View not found.', 'view_not_found');
        }
        return $view;
    }

    private function assertCanEdit(AuthContextDTO $ctx, ViewDTO $view): void
    {
        if (!$this->allows($ctx, 'update', $view)) {
            throw HttpException::forbidden('You can only edit your own views.');
        }
    }

    private function requireManage(AuthContextDTO $ctx, string $operation = 'create'): void
    {
        if (!$this->allows($ctx, $operation)) {
            throw HttpException::forbidden('You do not have permission to manage saved views.');
        }
    }

    /** @return array<string,mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?ViewDTO $existing, array &$errors): array
    {
        $name = trim(Input::str($input, 'name', '') ?? '');
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) $errors['name'] = 'View name must be between 2 and 100 characters.';
        $description = trim(Input::str($input, 'description', '') ?? '');
        if (mb_strlen($description) > 500) $errors['description'] = 'Description must be 500 characters or fewer.';
        $icon = trim(Input::str($input, 'icon', $existing?->icon ?? 'bi-collection') ?? 'bi-collection');
        if (preg_match('/^bi-[a-z0-9-]+$/', $icon) !== 1) $icon = 'bi-collection';
        $visibility = Input::str($input, 'visibility', $existing?->visibility ?? 'shared') ?? 'shared';
        if (!in_array($visibility, ['shared', 'private'], true)) $errors['visibility'] = 'Select shared or private.';
        $isDefault = array_key_exists('isDefault', $input) ? Input::bool($input['isDefault'], false) : ($existing?->isDefault ?? false);
        if ($isDefault && $visibility !== 'shared') $isDefault = false;
        $rawSections = $input['sections'] ?? ($existing?->sections ?? []);
        if (!is_array($rawSections) || $rawSections === []) {
            $errors['sections'] = 'Add at least one section to the view.';
            $rawSections = [];
        }
        if (count($rawSections) > 12) $errors['sections'] = 'A view can contain at most 12 sections.';
        $sections = [];
        foreach ($rawSections as $i => $raw) {
            if (!is_array($raw)) { $errors['sections'] = 'One or more sections are invalid.'; break; }
            $entity = (string) ($raw['entity'] ?? '');
            if (!in_array($entity, self::ENTITIES, true)) { $errors['sections'] = 'Section ' . ($i + 1) . ': select a valid artifact type.'; break; }
            $filtersIn = is_array($raw['filters'] ?? null) ? $raw['filters'] : [];
            $filters = [];
            foreach (['preset', 'search', 'priority', 'category', 'risk', 'type', 'lifecycleStatus', 'criticality', 'environment', 'archive'] as $key) {
                if (isset($filtersIn[$key]) && is_string($filtersIn[$key])) {
                    $val = trim($filtersIn[$key]);
                    if ($val !== '' && mb_strlen($val) <= 200) $filters[$key] = $val;
                }
            }
            $groupIds = Input::stringList($filtersIn['groupIds'] ?? []);
            $knownGroups = [];
            foreach ($this->groups->forTenant($ctx->tenant->id) as $g) $knownGroups[$g->id] = true;
            $filters['groupIds'] = array_values(array_filter($groupIds, static fn (string $id): bool => isset($knownGroups[$id])));
            foreach (['unassigned', 'assignedToMe', 'openedByMe'] as $flag) {
                if (!empty($filtersIn[$flag])) $filters[$flag] = true;
            }
            $sections[] = [
                'entity' => $entity,
                'label' => mb_substr(trim((string) ($raw['label'] ?? '')), 0, 100),
                'filters' => $filters,
            ];
        }
        return [
            'name' => $name,
            'description' => $description,
            'icon' => $icon,
            'visibility' => $visibility,
            'isDefault' => $isDefault,
            'sections' => $sections,
        ];
    }

    private function clearSharedDefault(string $tenantId, string $keepId): void
    {
        foreach ($this->repo->forTenant($tenantId) as $view) {
            if ($view->id !== $keepId && $view->isDefault && $view->visibility === 'shared') {
                $view->isDefault = false;
                $view->updatedAt = Dates::now();
                $this->repo->save($view);
            }
        }
    }

    private function findSharedDefault(string $tenantId): ?ViewDTO
    {
        foreach ($this->repo->forTenant($tenantId) as $view) {
            if ($view->visibility === 'shared' && $view->isDefault) return $view;
        }
        return null;
    }

    private function preference(AuthContextDTO $ctx): ?string
    {
        $doc = $this->store->readTenant($ctx->tenant->id, self::PREF_FILE, ['version' => 1, 'items' => []]);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['userId'] ?? null) === $ctx->user->id) {
                return is_string($row['viewId'] ?? null) && $row['viewId'] !== '' ? $row['viewId'] : null;
            }
        }
        return null;
    }

    private function writePreference(AuthContextDTO $ctx, ?string $viewId): void
    {
        $tenantId = $ctx->tenant->id;
        $userId = $ctx->user->id;
        $this->store->mutateTenant($tenantId, self::PREF_FILE, static function (array &$doc) use ($tenantId, $userId, $viewId): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter($doc['items'], static fn (mixed $row): bool => !(is_array($row) && ($row['userId'] ?? null) === $userId)));
            if ($viewId !== null) {
                $doc['items'][] = ['tenantId' => $tenantId, 'userId' => $userId, 'viewId' => $viewId, 'updatedAt' => Dates::now()];
            }
        }, ['version' => 1, 'items' => []]);
    }

}
