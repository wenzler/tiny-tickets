<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/** Bounded tenant-scoped attachment audit (upload/scan/download/delete/orphan cleanup/retention). */
final class AttachmentAuditService
{
    public const FILE = 'attachment_audit.json';
    private const MAX_ITEMS = 2000;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @param array<string,mixed> $details */
    public function record(string $tenantId, string $action, ?string $attachmentId = null, ?string $actorId = null, array $details = []): void
    {
        if ($tenantId === '' || $this->store->isReadOnly()) {
            return;
        }
        $safe = [];
        foreach ($details as $key => $value) {
            if (is_string($key) && preg_match('/token|secret|password|authorization|cookie/i', $key) === 1) {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $safe[$key] = is_string($value) ? mb_substr($value, 0, 500) : $value;
            } elseif (is_array($value)) {
                $safe[$key] = array_slice(array_values(array_map(static fn ($v): string => mb_substr((string) $v, 0, 120), array_filter($value, 'is_scalar'))), 0, 100);
            }
        }
        $entry = [
            'id' => Ids::new('attaud'),
            'tenantId' => $tenantId,
            'at' => Dates::now(),
            'action' => $action,
            'attachmentId' => $attachmentId,
            'actorId' => $actorId,
            'details' => $safe,
        ];
        try {
            $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($entry): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $items[] = $entry;
                if (count($items) > self::MAX_ITEMS) {
                    $items = array_slice($items, -self::MAX_ITEMS);
                }
                $doc['items'] = array_values($items);
            }, ['version' => 1, 'items' => []]);
        } catch (\Throwable) {
            // Auditing must never block attachment cleanup/download.
        }
    }

    /** @param array<string,mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    public function list(AuthContextDTO $ctx, array $filters = []): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_security_audit', 'read', CorePolicies::auditObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->canAny(['core:admin.tenant', 'core:admin.users']));
        if ($allowed && $ctx->can('core:delegated.audit') && !$ctx->isMasterAdmin()
            && !$ctx->tenantCan('core:admin.users') && !$ctx->tenantCan('core:admin.tenant')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'audit', 'core:delegated.audit');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view attachment audit events.');
        }
        $action = trim((string) ($filters['action'] ?? ''));
        $attachmentId = trim((string) ($filters['attachmentId'] ?? ''));
        $doc = $this->store->readTenant($ctx->tenant->id, self::FILE, ['version' => 1, 'items' => []]);
        $rows = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (!is_array($item) || ($item['tenantId'] ?? '') !== $ctx->tenant->id) {
                continue;
            }
            if ($action !== '' && ($item['action'] ?? '') !== $action) {
                continue;
            }
            if ($attachmentId !== '' && ($item['attachmentId'] ?? '') !== $attachmentId) {
                continue;
            }
            $rows[] = $item;
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
        $total = count($rows);
        $limit = max(1, min(500, (int) ($filters['limit'] ?? 100)));
        return ['items' => array_slice($rows, 0, $limit), 'total' => $total];
    }
}
