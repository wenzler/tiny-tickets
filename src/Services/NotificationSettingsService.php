<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Support\Dates;

/**
 * Application-level notification binding settings (owned by tiny_tickets):
 * which mail account is used by default and optional per-support-queue mail
 * account/inbound mappings. Transport accounts, outbox, agents and retries stay
 * in the central kernel mail subsystem.
 */
final class NotificationSettingsService
{
    private const FILE = 'notification_settings.json';
    private const DEFAULT_DOC = ['version' => 1, 'defaultMailAccountId' => null, 'groupAccounts' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly MailQueueRepositoryInterface $mailQueues,
        private readonly GroupRepositoryInterface $groups,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array{version:int,defaultMailAccountId:?string,groupAccounts:array<string,array{mailAccountId:?string,inboundEnabled:bool}>} */
    public function settingsForTenant(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $default = isset($doc['defaultMailAccountId']) && is_string($doc['defaultMailAccountId']) && $doc['defaultMailAccountId'] !== ''
            ? $doc['defaultMailAccountId'] : null;
        $groupAccounts = [];
        foreach (($doc['groupAccounts'] ?? []) as $groupId => $row) {
            if (!is_string($groupId) || $groupId === '' || !is_array($row)) {
                continue;
            }
            $accountId = isset($row['mailAccountId']) && is_string($row['mailAccountId']) && $row['mailAccountId'] !== ''
                ? $row['mailAccountId'] : null;
            $groupAccounts[$groupId] = [
                'mailAccountId' => $accountId,
                'inboundEnabled' => (bool) ($row['inboundEnabled'] ?? false),
            ];
        }
        return ['version' => 1, 'defaultMailAccountId' => $default, 'groupAccounts' => $groupAccounts];
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        return [
            'settings' => $this->settingsForTenant($tenantId),
            'mailAccounts' => array_map(static fn (MailQueueDTO $q): array => $q->toArray(), $this->mailQueues->forTenant($tenantId)),
            'groups' => array_map(static fn ($g): array => [
                'id' => $g->id, 'name' => $g->name, 'code' => $g->code, 'active' => $g->active,
                'routingStrategy' => $g->routingStrategy,
            ], $this->groups->forTenant($tenantId)),
            'permissions' => ['canManage' => $this->canManage($ctx)],
            'access' => [
                'read' => $this->authorization !== null
                    ? $this->authorization->can($ctx, 'core_notification_settings', 'read')
                    : $this->canManage($ctx),
                'manage' => $this->canManage($ctx),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function save(AuthContextDTO $ctx, array $input): array
    {
        if (!$this->canManage($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage notification settings.');
        }
        $tenantId = $ctx->tenant->id;
        $queues = [];
        foreach ($this->mailQueues->forTenant($tenantId) as $queue) {
            $queues[$queue->id] = $queue;
        }
        $groups = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groups[$group->id] = $group;
        }
        $errors = [];
        $defaultId = null;
        if (array_key_exists('defaultMailAccountId', $input)) {
            $raw = is_string($input['defaultMailAccountId']) ? trim($input['defaultMailAccountId']) : '';
            if ($raw !== '') {
                $defaultId = $raw;
                if (!isset($queues[$defaultId])) {
                    $errors['defaultMailAccountId'] = 'Select a mail account from this tenant.';
                } elseif (!$queues[$defaultId]->enabled || !$queues[$defaultId]->outboundEnabled) {
                    $errors['defaultMailAccountId'] = 'Select an enabled outbound-capable mail account.';
                }
            }
        }
        $groupAccounts = [];
        $rawGroupAccounts = $input['groupAccounts'] ?? [];
        if (!is_array($rawGroupAccounts)) {
            $errors['groupAccounts'] = 'Group notification mappings must be an object.';
            $rawGroupAccounts = [];
        }
        foreach ($rawGroupAccounts as $groupId => $row) {
            $groupId = is_string($groupId) ? trim($groupId) : '';
            if ($groupId === '' || !is_array($row)) {
                continue;
            }
            if (!isset($groups[$groupId])) {
                $errors['groupAccounts'] = 'One or more support queue groups do not exist in this tenant.';
                continue;
            }
            $accountId = isset($row['mailAccountId']) && is_string($row['mailAccountId']) && trim($row['mailAccountId']) !== ''
                ? trim($row['mailAccountId']) : null;
            $inbound = (bool) ($row['inboundEnabled'] ?? false);
            if ($accountId !== null) {
                if (!isset($queues[$accountId])) {
                    $errors['groupAccounts'] = 'One or more selected mail accounts do not exist in this tenant.';
                    continue;
                }
                if ($inbound && (!$queues[$accountId]->enabled || !$queues[$accountId]->inboundEnabled)) {
                    $errors['groupAccounts'] = 'Inbound requires an enabled inbound-capable mail account.';
                    continue;
                }
            } elseif ($inbound) {
                $errors['groupAccounts'] = 'Choose a mail account before enabling inbound for a support queue.';
                continue;
            }
            if ($accountId !== null || $inbound) {
                $groupAccounts[$groupId] = ['mailAccountId' => $accountId, 'inboundEnabled' => $inbound];
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $doc = ['version' => 1, 'defaultMailAccountId' => $defaultId, 'groupAccounts' => $groupAccounts, 'updatedAt' => Dates::now()];
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$current) use ($doc): void {
            $current = $doc;
        }, self::DEFAULT_DOC);
        return $this->overview($ctx);
    }

    public function updateGroupBinding(string $tenantId, string $groupId, ?string $mailAccountId, bool $inboundEnabled): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $groupId, $mailAccountId, $inboundEnabled): void {
            $doc['version'] = 1;
            $doc['groupAccounts'] = is_array($doc['groupAccounts'] ?? null) ? $doc['groupAccounts'] : [];
            if ($mailAccountId === null && !$inboundEnabled) {
                unset($doc['groupAccounts'][$groupId]);
            } else {
                $doc['groupAccounts'][$groupId] = ['mailAccountId' => $mailAccountId, 'inboundEnabled' => $inboundEnabled];
            }
            $doc['updatedAt'] = Dates::now();
        }, self::DEFAULT_DOC);
    }

    public function defaultAccountId(string $tenantId): ?string
    {
        return $this->settingsForTenant($tenantId)['defaultMailAccountId'];
    }

    /** @return array{mailAccountId:?string,inboundEnabled:bool}|null */
    public function groupBinding(string $tenantId, ?string $groupId): ?array
    {
        if ($groupId === null || $groupId === '') {
            return null;
        }
        return $this->settingsForTenant($tenantId)['groupAccounts'][$groupId] ?? null;
    }

    private function canManage(AuthContextDTO $ctx): bool
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_notification_settings', 'manage')
            : ($ctx->isMasterAdmin() || $ctx->canAny(['core:admin.notifications', 'core:admin.mail', 'core:admin.tenant']));
        if ($allowed && $ctx->can('core:delegated.mail') && !$ctx->isMasterAdmin()
            && !$ctx->tenantCan('core:admin.notifications') && !$ctx->tenantCan('core:admin.mail') && !$ctx->tenantCan('core:admin.tenant')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'mail', 'core:delegated.mail');
        }
        return $allowed;
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_notification_settings', 'read')
            : $this->canManage($ctx);
        if ($allowed && $ctx->can('core:delegated.mail') && !$ctx->isMasterAdmin()
            && !$ctx->tenantCan('core:admin.notifications') && !$ctx->tenantCan('core:admin.mail') && !$ctx->tenantCan('core:admin.tenant')) {
            $allowed = CorePolicies::hasDelegatedArea($ctx, 'mail', 'core:delegated.mail');
        }
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view notification settings.');
        }
    }
}
