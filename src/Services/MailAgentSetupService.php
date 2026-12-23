<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ApiTokenDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\Roles;

/**
 * Non-secret blueprint for generating a downloadable mail-agent config.
 * The browser combines this with service-account token plaintext once and
 * never sends SMTP/IMAP passwords to core.
 */
final class MailAgentSetupService
{
    private const PROFILES = [
        'core' => [
            'label' => 'Tiny Tickets notifications',
            'description' => 'Deliver Tiny Tickets outbox notifications through the message gateway API.',
            'tokenType' => ApiTokenDTO::TYPE_MAIL_GATEWAY,
            'requiredRole' => Roles::MESSAGE_GATEWAY,
            'mailProfile' => null,
            'apiEndpoint' => '/api/agent/mail',
        ],
        'sale_sail' => [
            'label' => 'Sale Sail CRM mail',
            'description' => 'Deliver plain-text Sale Sail CRM threads, offer emails and protected attachments.',
            'tokenType' => ApiTokenDTO::TYPE_SALE_SAIL_MAIL,
            'requiredRole' => 'app:sale_sail:mail_agent',
            'mailProfile' => 'sale_sail',
            'apiEndpoint' => '/api/sale-sail/agent/mail',
        ],
    ];

    public function __construct(
        private readonly MailQueueRepositoryInterface $queues,
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
        private readonly string $baseUrl,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function setup(AuthContextDTO $ctx, string $profileId = 'core'): array
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_mail_agent_setup', 'read')
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.mail'));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view mail agent setup.', 'mail_agent_setup_forbidden');
        }
        $profileId = strtolower(trim($profileId));
        if ($profileId === '') {
            $profileId = 'core';
        }
        if (!isset(self::PROFILES[$profileId])) {
            throw HttpException::validation(['profile' => 'Choose a valid mail agent profile.']);
        }
        $profile = $this->profileView($profileId);
        $tenantId = $ctx->tenant->id;
        $accounts = [];
        foreach ($this->queues->forTenant($tenantId) as $queue) {
            if (!$queue->enabled || !$queue->outboundEnabled) {
                continue;
            }
            $accounts[] = [
                'id' => $queue->id,
                'name' => $queue->name,
                'email' => $queue->email,
                'isDefault' => $queue->isDefault,
                'inboundEnabled' => $queue->inboundEnabled,
            ];
        }
        $canManageUsers = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_user', 'read')
            : ($ctx->isMasterAdmin() || $ctx->can('core:admin.users'));
        $serviceAccounts = [];
        if ($canManageUsers) {
            foreach ($this->users->forTenant($tenantId) as $user) {
                if (!$user->active || !($user->accountType === 'service' || $user->apiOnly)) {
                    continue;
                }
                if (!$user->hasRole((string) $profile['requiredRole'])) {
                    continue;
                }
                $serviceAccounts[] = [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'roles' => array_values($user->roles),
                ];
            }
        }
        usort($serviceAccounts, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        $domain = '';
        foreach ($accounts as $account) {
            $at = strrpos((string) $account['email'], '@');
            if ($at !== false && $at < strlen((string) $account['email']) - 1) {
                $domain = strtolower(substr((string) $account['email'], $at + 1));
                break;
            }
        }
        $slug = strtolower(trim((string) ($ctx->tenant->slug ?? '')));
        $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug) ?: 'tenant';
        $prefix = $profileId === 'sale_sail' ? 'sale-sail-mail-agent' : 'mail-agent';
        $base = rtrim($this->baseUrl, '/');

        return [
            'profile' => $profileId,
            'profiles' => array_map(fn (string $id): array => $this->profileView($id), array_keys(self::PROFILES)),
            'apiUrl' => ($base !== '' ? $base : '') . '/api',
            'agentName' => $prefix . '-' . $slug,
            'tokenName' => $prefix . '-' . $slug,
            'accounts' => $accounts,
            'serviceAccounts' => $serviceAccounts,
            'canManageUsers' => $canManageUsers,
            'defaults' => [
                'pollInterval' => 30,
                'leaseBatch' => 20,
                'leaseSeconds' => 300,
                'maxAttempts' => 3,
                'retryDelaySeconds' => 3,
                'stateFile' => '/var/lib/tiny-tickets-mail-agent/state.json',
                'logFile' => '/var/log/tiny-tickets-mail-agent.log',
                'includeImap' => true,
                'smtpHost' => $domain !== '' ? 'smtp.' . $domain : '',
                'smtpPort' => 587,
                'smtpEncryption' => 'tls',
                'smtpTlsVerify' => true,
                'smtpUsername' => '',
                'smtpTimeout' => 10,
                'imapHost' => $domain !== '' ? 'imap.' . $domain : '',
                'imapPort' => 993,
                'imapEncryption' => 'ssl',
                'imapTlsVerify' => true,
                'imapFolder' => 'INBOX',
                'imapUsername' => '',
                'imapTimeout' => 10,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function profileView(string $id): array
    {
        $profile = self::PROFILES[$id];
        return [
            'id' => $id,
            'label' => $profile['label'],
            'description' => $profile['description'],
            'tokenType' => $profile['tokenType'],
            'requiredRole' => $profile['requiredRole'],
            'mailProfile' => $profile['mailProfile'],
            'apiEndpoint' => $profile['apiEndpoint'],
        ];
    }
}
