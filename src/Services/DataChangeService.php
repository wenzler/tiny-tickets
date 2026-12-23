<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Roles;

/**
 * Maker-checker workflow for all Tiny Tickets data-management changes.
 * Data administrators and tenant administrators submit changes; only users
 * holding the data.approve capability (Data Manager / master admin) approve.
 */
final class DataChangeService
{
    private const FILE = 'data_changes.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?DataAdminRegistry $registry = null,
        private readonly ?AuthorizationService $authorization = null,
    )
    {
    }

    /** @return array<string, mixed> */
    public function submit(AuthContextDTO $ctx, string $method, string $path, array $query, array $body, string $summary): array
    {
        $now = Dates::now();
        $change = [
            'id' => Ids::new('dch'),
            'tenantId' => $ctx->tenant->id,
            'method' => strtoupper($method),
            'path' => $path,
            'query' => $query,
            'body' => $body,
            'summary' => $summary,
            'status' => 'pending',
            'submittedById' => $ctx->user->id,
            'submittedByName' => $ctx->user->name,
            'submittedByEmail' => $ctx->user->email,
            'submittedAt' => $now,
            'decidedById' => null,
            'decidedByName' => null,
            'decidedAt' => null,
            'decisionNote' => null,
            'result' => null,
        ];
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($change): void {
            $doc['version'] = 1;
            $items = [];
            foreach (($doc['items'] ?? []) as $row) {
                if (!is_array($row) || ($row['status'] ?? '') === 'pending' && ($row['method'] ?? '') === $change['method']
                    && ($row['path'] ?? '') === $change['path'] && ($row['body'] ?? null) === $change['body']) {
                    // keep existing; duplicate identical pending changes are still allowed below
                }
                if (is_array($row)) {
                    $items[] = $row;
                }
            }
            $items[] = $change;
            $doc['items'] = $items;
        }, self::DEFAULT_DOC);
        return $change;
    }

    /** @return array<int, array<string, mixed>> */
    public function listFor(AuthContextDTO $ctx): array
    {
        $doc = $this->store->readTenant($ctx->tenant->id, self::FILE, self::DEFAULT_DOC);
        $rows = array_values(array_filter(($doc['items'] ?? []), 'is_array'));
        if ($this->canApprove($ctx)) {
            // managers and admins see all changes
        } else {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['submittedById'] ?? null) === $ctx->user->id));
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['submittedAt'] ?? ''), (string) ($a['submittedAt'] ?? '')));
        return $rows;
    }

    public function find(string $tenantId, string $id): ?array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['id'] ?? null) === $id) {
                return $row;
            }
        }
        return null;
    }

    public function approve(AuthContextDTO $ctx, string $id, mixed $result, string $note = ''): array
    {
        $this->requireApprove($ctx);
        return $this->decide($ctx, $id, 'approved', $result, $note);
    }

    public function reject(AuthContextDTO $ctx, string $id, string $note = ''): array
    {
        $this->requireApprove($ctx);
        if (mb_strlen(trim($note)) < 3) {
            throw HttpException::validation(['note' => 'Enter a rejection reason.']);
        }
        return $this->decide($ctx, $id, 'rejected', null, $note);
    }

    private function decide(AuthContextDTO $ctx, string $id, string $status, mixed $result, string $note): array
    {
        $updated = null;
        $now = Dates::now();
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($ctx, $id, $status, $result, $note, $now, &$updated): void {
            $items = [];
            foreach (($doc['items'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (($row['id'] ?? null) === $id) {
                    if (($row['status'] ?? '') !== 'pending') {
                        throw HttpException::conflict('This data change has already been decided.', 'data_change_decided');
                    }
                    $row['status'] = $status;
                    $row['decidedById'] = $ctx->user->id;
                    $row['decidedByName'] = $ctx->user->name;
                    $row['decidedAt'] = $now;
                    $row['decisionNote'] = trim($note) !== '' ? trim($note) : null;
                    $row['result'] = $result;
                    $updated = $row;
                }
                $items[] = $row;
            }
            $doc['version'] = 1;
            $doc['items'] = $items;
        }, self::DEFAULT_DOC);
        if ($updated === null) {
            throw HttpException::notFound('Data change request not found.', 'data_change_not_found');
        }
        return $updated;
    }

    public function canApprove(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_change', 'approve', ['id' => 'change', 'tenantId' => $ctx->tenant->id]);
        }
        return $ctx->isMasterAdmin()
            || $ctx->hasRole(Roles::DATA_MANAGER)
            || $ctx->can('core:data.approve')
            || $ctx->can('app:tiny_tickets:data.approve');
    }

    public function canSubmit(AuthContextDTO $ctx): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'data_admin_change', 'submit', ['id' => 'change', 'tenantId' => $ctx->tenant->id]);
        }
        return $ctx->can('core:data.manage') || $ctx->can('app:tiny_tickets:data.manage');
    }

    /** @return array<string, bool> */
    public function accessPayload(AuthContextDTO $ctx): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'data_admin_change', ['id' => 'change', 'tenantId' => $ctx->tenant->id]);
        }
        return ['list' => true, 'submit' => $this->canSubmit($ctx), 'approve' => $this->canApprove($ctx), 'reject' => $this->canApprove($ctx)];
    }

    /** @param array<string, mixed> $resource */
    public function canSubmitResource(AuthContextDTO $ctx, array $resource): bool
    {
        if ($this->registry !== null) {
            return $this->registry->canSubmitResource($ctx, $resource);
        }
        return $this->canSubmit($ctx);
    }

    public function requireApprove(AuthContextDTO $ctx): void
    {
        if (!$this->canApprove($ctx)) {
            throw HttpException::forbidden('Only the tenant Data Manager can approve data-management changes.');
        }
    }

    public function describe(string $method, string $path, array $body): string
    {
        $method = strtoupper($method);
        $topic = 'Data management';
        $resource = $this->registry?->resourceForPath(null, $path);
        if ($resource !== null) {
            $topic = (string) ($resource['label'] ?? $resource['id'] ?? 'Data management');
        } else {
            $map = [
                '/api/categories' => 'Categories',
                '/api/lists' => 'Option lists',
                '/api/sla-levels' => 'SLA levels',
                '/api/sla-calendars' => 'SLA calendars',
                '/api/sla-policy' => 'SLA policy',
                '/api/customers' => 'Customers & contracts',
                '/api/routing-rules' => 'Routing rules',
                '/api/support-queues' => 'Support queues',
                '/api/groups' => 'Teams/groups',
                '/api/service-catalog' => 'Service catalogue',
            ];
            foreach ($map as $prefix => $label) {
                if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                    $topic = $label;
                    break;
                }
            }
        }
        $match = $this->registry?->matchAction(null, $path, $method);
        $action = match ($match['action'] ?? '') {
            'create' => 'Create',
            'update' => 'Update',
            'deactivate' => 'Deactivate',
            default => match ($method) {
                'POST' => 'Create/Update',
                'PATCH', 'PUT' => 'Update',
                'DELETE' => 'Deactivate/Delete',
                default => $method,
            },
        };
        $name = '';
        foreach (['name', 'label', 'title', 'id'] as $key) {
            if (isset($body[$key]) && is_scalar($body[$key]) && trim((string) $body[$key]) !== '') {
                $name = ' - ' . trim((string) $body[$key]);
                break;
            }
        }
        return $topic . ': ' . $action . $name;
    }
}
