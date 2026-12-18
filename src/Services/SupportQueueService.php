<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Tiny Tickets app-level support queue configuration layered over shared
 * kernel teams/groups: routing strategy and optional linked mail account /
 * inbound policy. Shared group identity/membership remains in Setup.
 */
final class SupportQueueService
{
    public function __construct(
        private readonly GroupRepositoryInterface $groups,
        private readonly MailQueueRepositoryInterface $mailQueues,
        private readonly UserRepositoryInterface $users,
        private readonly NotificationSettingsService $settings,
        private readonly ItsmConfig $config,
    ) {
    }

    /** @return array<string, mixed> */
    public function list(AuthContextDTO $ctx): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $accounts = [];
        foreach ($this->mailQueues->forTenant($tenantId) as $account) {
            $accounts[$account->id] = $account;
        }
        $settings = $this->settings->settingsForTenant($tenantId);
        $members = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active) {
                continue;
            }
            foreach ($user->groupIds as $groupId) {
                $members[$groupId] = ($members[$groupId] ?? 0) + 1;
            }
        }
        $rows = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $binding = $settings['groupAccounts'][$group->id] ?? null;
            $account = $binding !== null && $binding['mailAccountId'] !== null ? ($accounts[$binding['mailAccountId']] ?? null) : null;
            $rows[] = [
                'id' => $group->id,
                'name' => $group->name,
                'code' => $group->code,
                'description' => $group->description,
                'active' => $group->active,
                'routingStrategy' => $group->routingStrategy,
                'routingStrategyLabel' => $this->config->routingStrategyLabel($group->routingStrategy),
                'routingStrategyDescription' => (string) ($this->config->routingStrategy($group->routingStrategy)['description'] ?? ''),
                'memberCount' => $members[$group->id] ?? 0,
                'mailAccountId' => $account?->id,
                'mailAccountLabel' => $account !== null ? $account->name . ' · ' . $account->email : null,
                'inboundEnabled' => $binding['inboundEnabled'] ?? false,
            ];
        }
        return [
            'queues' => $rows,
            'mailAccounts' => array_map(static fn (MailQueueDTO $q): array => $q->toArray(), array_values($accounts)),
            'routingStrategies' => $this->config->routingStrategies(),
            'permissions' => ['canManage' => true],
        ];
    }

    /** @return array<string, mixed> */
    public function update(AuthContextDTO $ctx, string $groupId, array $input): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $group = $this->groups->find($tenantId, $groupId);
        if ($group === null) {
            throw HttpException::notFound('Support queue not found.', 'group_not_found');
        }
        $errors = [];
        $strategy = $group->routingStrategy;
        if (array_key_exists('routingStrategy', $input)) {
            $strategy = trim((string) $input['routingStrategy']);
            if ($this->config->routingStrategy($strategy) === null) {
                $errors['routingStrategy'] = 'Select a valid assignment strategy.';
            }
        }
        $accountId = null;
        if (array_key_exists('mailAccountId', $input)) {
            $raw = is_string($input['mailAccountId']) ? trim($input['mailAccountId']) : '';
            if ($raw !== '') {
                $account = $this->mailQueues->find($tenantId, $raw);
                if ($account === null) {
                    $errors['mailAccountId'] = 'Select a mail account from this tenant.';
                } else {
                    $accountId = $account->id;
                }
            }
        }
        $inbound = Input::bool($input['inboundEnabled'] ?? false, false);
        if ($inbound) {
            $account = $accountId !== null ? $this->mailQueues->find($tenantId, $accountId) : null;
            if ($account === null) {
                $errors['inboundEnabled'] = 'Select a linked mail account before enabling inbound.';
            } elseif (!$account->enabled || !$account->inboundEnabled) {
                $errors['inboundEnabled'] = 'The linked mail account must be enabled and inbound-capable.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($group->routingStrategy !== $strategy) {
            $group->routingStrategy = $strategy;
            $group->updatedAt = Dates::now();
            $this->groups->save($group);
        }
        $this->settings->updateGroupBinding($tenantId, $groupId, $accountId, $inbound);
        foreach ($this->list($ctx)['queues'] as $row) {
            if ($row['id'] === $groupId) {
                return ['queue' => $row, 'permissions' => ['canManage' => true]];
            }
        }
        return ['queue' => null];
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->isMasterAdmin() && !$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'])) {
            throw HttpException::forbidden('You do not have permission to configure support queues.');
        }
    }
}
