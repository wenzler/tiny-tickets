<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Dto\SaleSailActivityDTO;
use TinyTickets\Dto\SaleSailCompanyDTO;
use TinyTickets\Dto\SaleSailContactDTO;
use TinyTickets\Dto\SaleSailLeadDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailMailThreadDTO;
use TinyTickets\Dto\SaleSailOpportunityDTO;
use TinyTickets\MailAgent\MessageParser;
use TinyTickets\Support\Dates;
use TinyTickets\Support\HtmlToText;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Sale Sail CRM mail: plain-text threads linked to CRM records, shared
 * framework mail accounts, protected attachments and inbound domain matching.
 * SMTP/IMAP stays in the external mail agent; this service stores/queues and
 * exposes authenticated lease/inbound APIs.
 */
final class SaleSailMailService
{
    public function __construct(
        private readonly SaleSailRepositoryInterface $repo,
        private readonly ItsmConfig $config,
        private readonly MailQueueRepositoryInterface $mailAccounts,
        private readonly AttachmentService $attachments,
        private readonly ?StorageInterface $store = null,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?PrivacyService $privacy = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?GroupRepositoryInterface $groups = null,
        private readonly ?AppSettingsService $appSettings = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission);
    }

    private function authAccessMap(AuthContextDTO $ctx, string $type, array $object, array $operations): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, $type, $object, $operations);
        }
        return array_fill_keys($operations, false);
    }

    private function threadPolicyObject(SaleSailMailThreadDTO $thread): array
    {
        $lead = $thread->leadId !== null ? $this->repo->findLead($thread->tenantId, $thread->leadId) : null;
        $opportunity = $thread->opportunityId !== null ? $this->repo->findOpportunity($thread->tenantId, $thread->opportunityId) : null;
        $teamId = $thread->teamId ?? $lead?->teamId ?? $opportunity?->teamId;
        return SaleSailPolicies::mailThreadObject($thread, [
            'teamId' => $teamId,
            'sharingMode' => $this->effectiveSettings($thread->tenantId)['sharingMode'],
            'leadExists' => $lead !== null,
            'leadOwnerId' => $lead?->ownerId,
            'leadTeamId' => $lead?->teamId,
            'opportunityExists' => $opportunity !== null,
            'opportunityOwnerId' => $opportunity?->ownerId,
            'opportunityTeamId' => $opportunity?->teamId,
        ]);
    }

    private function messagePolicyObject(SaleSailMailMessageDTO $message): array
    {
        $thread = $this->repo->findMailThread($message->tenantId, $message->threadId);
        return SaleSailPolicies::mailMessageObject($message, [
            'thread' => $thread !== null ? $this->threadPolicyObject($thread) : null,
        ]);
    }

    /** @return array<string, mixed> */
    public function settings(AuthContextDTO $ctx): array
    {
        $this->requireMailView($ctx);
        return $this->settingsView($ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function saveSettings(AuthContextDTO $ctx, array $input): array
    {
        $this->requireMailManage($ctx);
        $tenantId = $ctx->tenant->id;
        $defaults = $this->mailConfig();
        $current = $this->storedSettings($tenantId);
        $errors = [];
        $defaultAccountId = trim((string) ($input['defaultAccountId'] ?? ($current['defaultAccountId'] ?? '')));
        if ($defaultAccountId !== '') {
            $account = $this->mailAccounts->find($tenantId, $defaultAccountId);
            if ($account === null || !$account->enabled || !$account->outboundEnabled) {
                $errors['defaultAccountId'] = 'Choose an enabled outbound mail account.';
            }
        }
        $allowedRaw = $input['allowedDomains'] ?? ($current['allowedDomains'] ?? []);
        $allowedText = is_array($allowedRaw)
            ? implode("\n", array_map(static fn ($d): string => (string) $d, $allowedRaw))
            : (string) $allowedRaw;
        $allowedDomains = [];
        foreach (preg_split('/[\s,;]+/', $allowedText) ?: [] as $entry) {
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            $domain = $this->normalizeDomain($entry);
            if ($domain === '') {
                $errors['allowedDomains'] = 'Enter valid domain names such as partner.example.';
                break;
            }
            $allowedDomains[] = $domain;
        }
        $allowedDomains = array_values(array_unique($allowedDomains));
        if (count($allowedDomains) > 100) {
            $errors['allowedDomains'] = 'Up to 100 allowed domains can be configured.';
        }
        $policy = strtolower(trim((string) ($input['unknownSenderPolicy'] ?? ($current['unknownSenderPolicy'] ?? ($defaults['unknownSenderPolicy'] ?? 'create_lead')))));
        if (!in_array($policy, ['create_lead', 'ignore'], true)) {
            $errors['unknownSenderPolicy'] = 'Select create_lead or ignore.';
        }
        $sharingMode = strtolower(trim((string) ($input['sharingMode'] ?? ($current['sharingMode'] ?? 'owner_only'))));
        if (!in_array($sharingMode, ['owner_only', 'team_shared', 'tenant_view_all'], true)) {
            $errors['sharingMode'] = 'Select owner_only, team_shared or tenant_view_all.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $payload = [
            'defaultAccountId' => $defaultAccountId,
            'allowedDomains' => $allowedDomains,
            'unknownSenderPolicy' => $policy,
            'sharingMode' => $sharingMode,
        ];
        if ($this->appSettings !== null) {
            $this->appSettings->save($ctx, 'sale_sail_mail_settings', $payload);
        } else {
            $this->repo->saveMailSettings($tenantId, $payload + [
                'updatedAt' => Dates::now(),
                'updatedById' => $ctx->user->id,
            ]);
        }
        return $this->settingsView($ctx);
    }

    /** @return array<string, mixed> */
    public function inboundPolicy(AuthContextDTO $ctx): array
    {
        if (!$this->allows($ctx, 'app:sale_sail:inbound.receive') && !$this->allows($ctx, 'app:sale_sail:mail.agent') && !$this->allows($ctx, 'core:mail.agent') && !$this->canManageSettings($ctx)) {
            throw HttpException::forbidden('This endpoint requires a Sale Sail mail agent or inbound token.', 'sale_sail_inbound_forbidden');
        }
        $tenantId = $ctx->tenant->id;
        $settings = $this->effectiveSettings($tenantId);
        $known = array_keys($this->knownDomainMap($tenantId));
        sort($known);
        return [
            'knownDomains' => $known,
            'allowedDomains' => $settings['allowedDomains'],
            'unknownSenderPolicy' => $settings['unknownSenderPolicy'],
            'generatedAt' => Dates::now(),
            'version' => hash('sha256', json_encode([$known, $settings['allowedDomains'], $settings['unknownSenderPolicy']]) ?: ''),
        ];
    }

    /** @param array<string, string> $params @return array{items:array<int,array<string,mixed>>,total:int} */
    public function threads(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireMailView($ctx);
        $tenantId = $ctx->tenant->id;
        $messagesByThread = [];
        foreach ($this->repo->mailMessagesForTenant($tenantId) as $message) {
            $messagesByThread[$message->threadId][] = $message;
        }
        $threads = [];
        foreach ($this->repo->mailThreadsForTenant($tenantId) as $thread) {
            if (!$this->threadVisibleTo($ctx, $thread)) {
                continue;
            }
            if (isset($params['ownerId']) && $params['ownerId'] !== '' && $params['ownerId'] !== 'all') {
                $ownerFilter = strtolower(trim((string) $params['ownerId']));
                $ownerOk = $ownerFilter === 'me' ? $thread->ownerId === $ctx->user->id
                    : ($ownerFilter === 'unassigned' ? $thread->ownerId === null : $thread->ownerId === $ownerFilter);
                if (!$ownerOk) {
                    continue;
                }
            }
            if (isset($params['leadId']) && $params['leadId'] !== '' && $thread->leadId !== $params['leadId']) {
                continue;
            }
            if (isset($params['opportunityId']) && $params['opportunityId'] !== '' && $thread->opportunityId !== $params['opportunityId']) {
                continue;
            }
            if (isset($params['companyId']) && $params['companyId'] !== '' && $thread->companyId !== $params['companyId']) {
                continue;
            }
            if (isset($params['contactId']) && $params['contactId'] !== '' && $thread->contactId !== $params['contactId']) {
                continue;
            }
            $teamFilter = trim((string) ($params['teamId'] ?? ''));
            if ($teamFilter !== '' && strtolower($teamFilter) !== 'all') {
                $threadTeam = $this->threadTeamId($thread);
                if (strtolower($teamFilter) === 'unassigned' || strtolower($teamFilter) === 'none') {
                    if ($threadTeam !== null && $threadTeam !== '') {
                        continue;
                    }
                } elseif ($threadTeam !== $teamFilter) {
                    continue;
                }
            }
            $messages = $messagesByThread[$thread->id] ?? [];
            $view = $this->threadView($ctx, $thread, $messages);
            $status = strtolower(trim((string) ($params['status'] ?? '')));
            if ($status !== '' && $status !== 'all') {
                $statuses = array_map(static fn (array $m): string => (string) $m['status'], $view['messages']);
                if (!in_array($status, $statuses, true)) {
                    continue;
                }
            }
            $threads[] = $view;
        }
        usort($threads, static fn (array $a, array $b): int => strcmp((string) ($b['lastMessageAt'] ?? ''), (string) ($a['lastMessageAt'] ?? '')));
        return ['items' => $threads, 'total' => count($threads), 'settings' => $this->composeOptions($ctx), 'teamFilter' => trim((string) ($params['teamId'] ?? ''))];
    }

    /** @return array<string, mixed> */
    public function threadShow(AuthContextDTO $ctx, string $id): array
    {
        $this->requireMailView($ctx);
        $tenantId = $ctx->tenant->id;
        $thread = $this->repo->findMailThread($tenantId, $id);
        if ($thread === null || !$this->threadVisibleTo($ctx, $thread)) {
            throw HttpException::notFound('Mail thread not found.', 'sale_sail_mail_thread_not_found');
        }
        $messages = array_values(array_filter($this->repo->mailMessagesForTenant($tenantId), static fn (SaleSailMailMessageDTO $m): bool => $m->threadId === $thread->id));
        return $this->threadView($ctx, $thread, $messages);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createDraft(AuthContextDTO $ctx, array $input): array
    {
        $this->requireMailUse($ctx);
        $tenantId = $ctx->tenant->id;
        $errors = [];
        $account = $this->resolveAccount($ctx, (string) ($input['accountId'] ?? ''), $errors);
        $toEmails = $this->parseEmails($input['toEmails'] ?? ($input['to'] ?? []), 'toEmails', $errors);
        $ccEmails = $this->parseEmails($input['ccEmails'] ?? ($input['cc'] ?? []), 'ccEmails', $errors);
        $subject = $this->cleanSubject((string) ($input['subject'] ?? ''));
        $bodyText = $this->cleanBody((string) ($input['bodyText'] ?? ($input['body'] ?? '')));
        $now = Dates::now();
        $threadId = trim((string) ($input['threadId'] ?? ''));
        $thread = null;
        if ($threadId !== '') {
            $thread = $this->repo->findMailThread($tenantId, $threadId);
            if ($thread === null || !$this->threadVisibleTo($ctx, $thread)) {
                $errors['threadId'] = 'Select a valid mail thread.';
            } elseif (!$this->threadManageableBy($ctx, $thread)) {
                $threadOwner = $this->threadOwnerId($thread);
                throw $threadOwner === null
                    ? new HttpException(403, 'sale_sail_claim_required', 'Claim the linked lead or opportunity before composing on this mail thread.')
                    : new HttpException(403, 'sale_sail_record_forbidden', 'This mail thread belongs to another sales owner.');
            }
        }
        $leadId = $this->optionalId($input['leadId'] ?? null);
        $opportunityId = $this->optionalId($input['opportunityId'] ?? null);
        $companyId = $this->optionalId($input['companyId'] ?? null);
        $contactId = $this->optionalId($input['contactId'] ?? null);
        $lead = null;
        $opportunity = null;
        if ($thread === null) {
            if ($leadId !== null) {
                $lead = $this->repo->findLead($tenantId, $leadId);
                if ($lead === null || !$this->recordVisibleTo($ctx, $lead->ownerId, $lead->teamId)) {
                    $errors['leadId'] = 'Select a valid lead.';
                } elseif (!$this->recordManageableBy($ctx, $lead->ownerId, $lead->teamId)) {
                    throw $lead->ownerId === null
                        ? new HttpException(403, 'sale_sail_claim_required', 'Claim this lead before composing a new email thread.')
                        : new HttpException(403, 'sale_sail_record_forbidden', 'This lead belongs to another sales owner.');
                } else {
                    $companyId = $companyId ?? $lead->companyId;
                    $contactId = $contactId ?? $lead->contactId;
                }
            }
            if ($companyId !== null && $this->repo->findCompany($tenantId, $companyId) === null) {
                $errors['companyId'] = 'Select a valid company.';
            }
            if ($contactId !== null && $this->repo->findContact($tenantId, $contactId) === null) {
                $errors['contactId'] = 'Select a valid contact.';
            }
            if ($opportunityId !== null) {
                $opportunity = $this->repo->findOpportunity($tenantId, $opportunityId);
                if ($opportunity === null || !$this->recordVisibleTo($ctx, $opportunity->ownerId, $opportunity->teamId)) {
                    $errors['opportunityId'] = 'Select a valid opportunity.';
                } elseif (!$this->recordManageableBy($ctx, $opportunity->ownerId, $opportunity->teamId)) {
                    throw $opportunity->ownerId === null
                        ? new HttpException(403, 'sale_sail_claim_required', 'Claim this opportunity before composing a new email thread.')
                        : new HttpException(403, 'sale_sail_record_forbidden', 'This opportunity belongs to another sales owner.');
                } elseif ($leadId === null) {
                    $leadId = $opportunity->leadId;
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($thread === null) {
            $thread = new SaleSailMailThreadDTO(
                id: Ids::new('sst'),
                tenantId: $tenantId,
                subject: $subject !== '' ? mb_substr($subject, 0, 200) : '(no subject)',
                leadId: $leadId,
                opportunityId: $opportunityId,
                companyId: $companyId,
                contactId: $contactId,
                ownerId: $ctx->user->id,
                lastMessageAt: $now,
                messageCount: 0,
                createdAt: $now,
                updatedAt: $now,
                teamId: $this->teamIdFor($lead, $opportunity, $ctx->user->id, $tenantId),
            );
            $this->repo->saveMailThread($thread);
        } elseif ($thread->teamId === null) {
            $threadTeam = $this->teamIdFor($lead, $opportunity, $thread->ownerId, $tenantId);
            if ($threadTeam !== null) {
                $thread->teamId = $threadTeam;
                $thread->updatedAt = $now;
                $this->repo->saveMailThread($thread);
            }
        }
        $message = new SaleSailMailMessageDTO(
            id: Ids::new('sse'),
            tenantId: $tenantId,
            threadId: $thread->id,
            accountId: $account->id,
            accountEmail: $account->email,
            direction: 'outbound',
            status: 'draft',
            fromEmail: $account->email,
            fromName: $account->name,
            toEmails: $toEmails,
            ccEmails: $ccEmails,
            subject: $subject,
            bodyText: $bodyText,
            messageId: '',
            inReplyTo: '',
            references: '',
            ownerId: $ctx->user->id,
            source: (string) ($input['source'] ?? 'manual'),
            error: null,
            transport: null,
            attempts: 0,
            leaseToken: null,
            leaseExpiresAt: null,
            sentAt: null,
            receivedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveMailMessage($message);
        $this->refreshThread($thread, null);
        return $this->messageView($ctx, $message);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateDraft(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireMailUse($ctx);
        $message = $this->findMessageForWorkOrFail($ctx, $id);
        if ($message->status !== 'draft') {
            throw new HttpException(409, 'mail_not_draft', 'Only draft messages can be edited.');
        }
        $errors = [];
        if (array_key_exists('accountId', $input)) {
            $account = $this->resolveAccount($ctx, (string) $input['accountId'], $errors);
            $message->accountId = $account->id;
            $message->accountEmail = $account->email;
            $message->fromEmail = $account->email;
            $message->fromName = $account->name;
        }
        if (array_key_exists('toEmails', $input) || array_key_exists('to', $input)) {
            $message->toEmails = $this->parseEmails($input['toEmails'] ?? $input['to'], 'toEmails', $errors);
        }
        if (array_key_exists('ccEmails', $input) || array_key_exists('cc', $input)) {
            $message->ccEmails = $this->parseEmails($input['ccEmails'] ?? $input['cc'], 'ccEmails', $errors);
        }
        if (array_key_exists('subject', $input)) {
            $message->subject = $this->cleanSubject((string) $input['subject']);
        }
        if (array_key_exists('bodyText', $input) || array_key_exists('body', $input)) {
            $message->bodyText = $this->cleanBody((string) ($input['bodyText'] ?? $input['body']));
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $message->updatedAt = Dates::now();
        $this->repo->saveMailMessage($message);
        return $this->messageView($ctx, $message);
    }

    /** @return array<string, mixed> */
    public function sendMessage(AuthContextDTO $ctx, string $id): array
    {
        $this->requireMailUse($ctx);
        $tenantId = $ctx->tenant->id;
        $message = $this->findMessageForWorkOrFail($ctx, $id);
        if ($message->direction !== 'outbound') {
            throw new HttpException(409, 'mail_not_draft', 'Only outbound messages can be sent.');
        }
        if ($this->hasRestrictedRecipient($message)) {
            throw new HttpException(409, 'privacy_restricted_recipient', 'Email delivery to this recipient is restricted under an active privacy request.');
        }
        if ($message->status !== 'draft') {
            throw new HttpException(409, 'mail_not_draft', 'Only draft outbound messages can be sent.');
        }
        $errors = [];
        $account = $this->resolveAccount($ctx, $message->accountId ?? '', $errors);
        if ($message->toEmails === []) {
            $errors['toEmails'] = 'Enter at least one recipient email address.';
        }
        if ($message->subject === '') {
            $message->subject = '(no subject)';
        }
        if (trim($message->bodyText) === '') {
            $errors['bodyText'] = 'Enter the plain-text message body.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $thread = $this->repo->findMailThread($tenantId, $message->threadId);
        if ($thread === null) {
            throw HttpException::notFound('Mail thread not found.', 'sale_sail_mail_thread_not_found');
        }
        $now = Dates::now();
        $message->accountId = $account->id;
        $message->accountEmail = $account->email;
        $message->fromEmail = $account->email;
        $message->fromName = $account->name;
        if ($message->messageId === '') {
            $domain = substr(strrchr($account->email, '@') ?: '@sale-sail.local', 1);
            $message->messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        }
        if ($message->inReplyTo === '') {
            $previous = $this->latestThreadMessage($tenantId, $thread->id, $message->id);
            if ($previous !== null && $previous->messageId !== '') {
                $message->inReplyTo = $previous->messageId;
                $message->references = trim(($previous->references !== '' ? $previous->references . ' ' : '') . $previous->messageId);
            }
        }
        $message->status = 'queued';
        $message->error = null;
        $message->transport = null;
        $message->attempts = 0;
        $message->sentAt = null;
        $message->updatedAt = $now;
        $this->repo->saveMailMessage($message);
        $this->refreshThread($thread, $message);
        $this->recordOutboundActivity($ctx, $thread, $message, $now);
        return $this->messageView($ctx, $message);
    }

    /** @return array<string, mixed> */
    public function retryMessage(AuthContextDTO $ctx, string $id): array
    {
        $this->requireMailUse($ctx);
        $message = $this->findMessageForWorkOrFail($ctx, $id);
        if ($message->status !== 'failed') {
            throw new HttpException(409, 'mail_not_failed', 'Only failed messages can be retried.');
        }
        if ($this->hasRestrictedRecipient($message)) {
            throw new HttpException(409, 'privacy_restricted_recipient', 'Email delivery to this recipient is restricted under an active privacy request.');
        }
        $message->status = 'queued';
        $message->error = null;
        $message->leaseToken = null;
        $message->leaseExpiresAt = null;
        $message->updatedAt = Dates::now();
        $this->repo->saveMailMessage($message);
        return $this->messageView($ctx, $message);
    }

    /** @return array<int, array<string, mixed>> */
    public function agentQueues(AuthContextDTO $ctx): array
    {
        $this->requireAgent($ctx);
        $rows = [];
        foreach ($this->mailAccounts->forTenant($ctx->tenant->id) as $account) {
            if ($account->enabled && $account->outboundEnabled) {
                $rows[] = ['id' => $account->id, 'name' => $account->name, 'email' => $account->email, 'enabled' => $account->enabled];
            }
        }
        return $rows;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function lease(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $tenantId = $ctx->tenant->id;
        $accountEmails = array_values(array_unique(array_map(
            static fn (string $e): string => strtolower(trim($e)),
            is_array($input['accountEmails'] ?? null) ? array_map('strval', $input['accountEmails']) : []
        )));
        if ($accountEmails === []) {
            throw HttpException::validation(['accountEmails' => 'Provide at least one configured account email address.']);
        }
        $limit = max(1, min(100, Input::int($input['limit'] ?? 10, 10) ?? 10));
        $leaseSeconds = max(30, min(3600, Input::int($input['leaseSeconds'] ?? 300, 300) ?? 300));
        $now = Dates::now();
        $candidates = [];
        foreach ($this->repo->mailMessagesForTenant($tenantId) as $message) {
            if ($message->direction !== 'outbound' || !in_array($message->accountEmail, $accountEmails, true)) {
                continue;
            }
            $expiredLease = $message->status === 'leased' && $message->leaseExpiresAt !== null && Dates::isPast($message->leaseExpiresAt, $now);
            if (($message->status === 'queued' || $expiredLease) && !$this->hasRestrictedRecipient($message)) {
                $candidates[] = $message;
            }
        }
        usort($candidates, static fn (SaleSailMailMessageDTO $a, SaleSailMailMessageDTO $b): int => strcmp($a->createdAt, $b->createdAt));
        $candidates = array_slice($candidates, 0, $limit);
        $leased = [];
        foreach ($candidates as $message) {
            $message->status = 'leased';
            $message->leaseToken = bin2hex(random_bytes(18));
            $message->leaseExpiresAt = Dates::addSeconds($now, $leaseSeconds);
            $message->updatedAt = $now;
            $this->repo->saveMailMessage($message);
            $leaseToken = (string) $message->leaseToken;
            $rows = $this->attachments->payloadsForEntity($tenantId, 'sale_sail_mail_message', $message->id);
            $leased[] = [
                'id' => $message->id,
                'threadId' => $message->threadId,
                'messageId' => $message->messageId,
                'queueEmail' => $message->accountEmail,
                'accountId' => $message->accountId,
                'fromEmail' => $message->fromEmail,
                'fromName' => $message->fromName,
                'toEmail' => $message->toEmails[0] ?? '',
                'toEmails' => $message->toEmails,
                'toName' => '',
                'ccEmails' => $message->ccEmails,
                'subject' => $message->subject,
                'textBody' => $message->bodyText,
                'htmlBody' => '',
                'textOnly' => true,
                'inReplyTo' => $message->inReplyTo,
                'references' => $message->references,
                'leaseToken' => $leaseToken,
                'attachments' => array_map(static fn (array $row): array => [
                    'id' => $row['id'],
                    'filename' => $row['filename'],
                    'mime' => $row['mime'],
                    'sizeBytes' => $row['sizeBytes'],
                    'contentBase64' => $row['contentBase64'],
                ], $rows),
            ];
        }
        return ['messages' => $leased, 'queues' => array_values(array_map(static fn (string $email): array => ['email' => $email], $accountEmails))];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function ack(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireAgent($ctx);
        $message = $this->leasedMessageOrFail($ctx, $id, (string) ($input['leaseToken'] ?? ''));
        $now = Dates::now();
        $message->status = 'sent';
        $message->transport = mb_substr(trim((string) ($input['transport'] ?? 'smtp')) ?: 'smtp', 0, 40);
        $message->error = null;
        $message->sentAt = $now;
        $message->leaseToken = null;
        $message->leaseExpiresAt = null;
        $message->updatedAt = $now;
        $this->repo->saveMailMessage($message);
        return $this->messageView($ctx, $message);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function fail(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireAgent($ctx);
        $message = $this->leasedMessageOrFail($ctx, $id, (string) ($input['leaseToken'] ?? ''));
        $now = Dates::now();
        $message->status = 'failed';
        $message->transport = mb_substr(trim((string) ($input['transport'] ?? 'smtp')) ?: 'smtp', 0, 40);
        $message->error = mb_substr(trim((string) ($input['error'] ?? 'Delivery failed.')), 0, 500);
        $message->attempts++;
        $message->leaseToken = null;
        $message->leaseExpiresAt = null;
        $message->updatedAt = $now;
        $this->repo->saveMailMessage($message);
        return $this->messageView($ctx, $message);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function bounce(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $messageId = trim((string) ($input['messageId'] ?? ''));
        if ($messageId === '') {
            throw HttpException::validation(['messageId' => 'Provide the original Message-ID.']);
        }
        $message = $this->repo->findMailMessageByRfcId($ctx->tenant->id, $messageId);
        if ($message === null) {
            return ['matched' => false, 'message' => 'No Sale Sail mail message matches this Message-ID.'];
        }
        $recipient = trim((string) ($input['recipient'] ?? ''));
        $diagnostic = trim((string) ($input['diagnostic'] ?? 'Undelivered mail reported by the mail daemon.'));
        $message->status = 'failed';
        $message->error = mb_substr('Undelivered mail' . ($recipient !== '' ? ' for ' . $recipient : '') . ': ' . $diagnostic, 0, 500);
        $message->leaseToken = null;
        $message->leaseExpiresAt = null;
        $message->updatedAt = Dates::now();
        $this->repo->saveMailMessage($message);
        return ['matched' => true, 'message' => $this->messageView($ctx, $message)];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function heartbeat(AuthContextDTO $ctx, array $input): array
    {
        $this->requireAgent($ctx);
        $name = trim((string) ($input['agentName'] ?? $input['name'] ?? 'sale-sail-mail-agent')) ?: 'sale-sail-mail-agent';
        $record = [
            'id' => $ctx->tokenId ?? ('agent_' . substr(hash('sha256', $name), 0, 12)),
            'tenantId' => $ctx->tenant->id,
            'agentName' => mb_substr($name, 0, 120),
            'version' => mb_substr((string) ($input['version'] ?? ''), 0, 40),
            'accounts' => array_values(array_map('strval', is_array($input['accounts'] ?? null) ? $input['accounts'] : [])),
            'lastSeenAt' => Dates::now(),
        ];
        if ($this->store !== null) {
            $this->store->mutateTenant($ctx->tenant->id, 'sale_sail_mail_agents.json', static function (array &$doc) use ($record): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                $replaced = false;
                foreach ($items as $index => $item) {
                    if (is_array($item) && ($item['id'] ?? null) === $record['id']) {
                        $items[$index] = $record;
                        $replaced = true;
                        break;
                    }
                }
                if (!$replaced) {
                    $items[] = $record;
                }
                $doc['items'] = array_values($items);
            }, ['version' => 1, 'items' => []]);
        }
        return $record;
    }

    /**
     * Capture an inbound message as a stored plain-text mail message and a
     * linked email activity. Matching order: thread references, exact lead
     * email, existing contact email, known prospect domain, allowed domain.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function inbound(AuthContextDTO $ctx, array $input): array
    {
        $this->requireInbound($ctx);
        $rawFrom = trim((string) ($input['from'] ?? $input['fromEmail'] ?? ''));
        $fromName = trim((string) ($input['fromName'] ?? ''));
        $email = strtolower($rawFrom);
        if (preg_match('/^(.*)<([^<>]+)>$/', $rawFrom, $m) === 1) {
            $fromName = $fromName !== '' ? $fromName : trim($m[1], " \t\"'");
            $email = strtolower(trim($m[2]));
        } elseif ($fromName === '' && $rawFrom !== '' && !str_contains($rawFrom, '@')) {
            $fromName = $rawFrom;
        }
        $subject = $this->cleanSubject((string) ($input['subject'] ?? ''));
        $rawBody = (string) ($input['body'] ?? $input['text'] ?? '');
        $htmlBody = (string) ($input['htmlBody'] ?? $input['html'] ?? '');
        if (trim($rawBody) === '' && trim($htmlBody) !== '') {
            $rawBody = HtmlToText::convert($htmlBody);
        } elseif (preg_match('/<\s*(html|body|div|p|br|table|style|script)\b/i', $rawBody) === 1) {
            $rawBody = HtmlToText::convert($rawBody);
        }
        $body = $this->cleanBody($rawBody);
        $errors = [];
        if (!Input::isEmail($email)) {
            $errors['from'] = 'Enter a valid sender email address.';
        }
        if ($body === '') {
            $errors['body'] = 'The inbound message body is required.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $maxBody = (int) ($this->mailConfig()['maxBodyLength'] ?? 100000);
        if ($maxBody > 0 && mb_strlen($body) > $maxBody) {
            $body = mb_substr($body, 0, $maxBody);
        }
        $tenantId = $ctx->tenant->id;
        $externalIdRaw = trim((string) ($input['messageId'] ?? $input['externalId'] ?? ''));
        $externalId = $externalIdRaw !== '' ? mb_substr($externalIdRaw, 0, 500) : null;
        if ($externalId !== null) {
            $existingActivity = $this->repo->findActivityByExternalId($tenantId, $externalId);
            if ($existingActivity !== null) {
                return [
                    'status' => 'duplicate',
                    'reason' => 'duplicate_message_id',
                    'leadId' => $existingActivity->leadId,
                    'activityId' => $existingActivity->id,
                ];
            }
            $existingMessage = $this->repo->findMailMessageByRfcId($tenantId, $externalId);
            if ($existingMessage !== null) {
                $existingThread = $this->repo->findMailThread($tenantId, $existingMessage->threadId);
                return [
                    'status' => 'duplicate',
                    'reason' => 'duplicate_message_id',
                    'leadId' => $existingThread?->leadId,
                    'messageId' => $existingMessage->id,
                ];
            }
        }

        $toEmails = $this->parseEmails($input['toEmails'] ?? ($input['to'] ?? []), 'toEmails', $errors, false);
        $ccEmails = $this->parseEmails($input['ccEmails'] ?? ($input['cc'] ?? []), 'ccEmails', $errors, false);
        $settings = $this->effectiveSettings($tenantId);
        $domain = $this->domainFromEmail($email);
        $now = Dates::now();
        $createdLead = false;
        $match = 'unknown_sender';
        $matchedThread = $this->findThreadByReferences($tenantId, $input['inReplyTo'] ?? ($input['inReplyToHeader'] ?? ''), $input['references'] ?? '');
        $lead = null;
        $thread = $matchedThread;
        if ($thread !== null) {
            $match = 'thread_reference';
            if ($thread->leadId !== null) {
                $lead = $this->repo->findLead($tenantId, $thread->leadId);
            }
        }
        if ($lead === null && $thread?->leadId === null) {
            $lead = $this->repo->findLeadByEmail($tenantId, $email);
            if ($lead !== null) {
                $match = 'lead_email';
            }
        }
        if ($lead === null) {
            $contact = $this->findContactByEmail($tenantId, $email);
            if ($contact !== null) {
                $match = 'contact_email';
                $lead = $this->findLeadForContact($tenantId, $contact);
                if ($lead === null && $contact->companyId !== null) {
                    $lead = $this->createLeadForInbound($tenantId, $contact->companyId, $contact, $fromName, $email, $subject, $now, $contact->source ?: 'inbound_email');
                    $createdLead = true;
                }
            }
        }
        $known = $this->knownDomainMap($tenantId);
        $domainMatch = $domain !== '' && isset($known[$domain]);
        if ($lead === null && $domainMatch) {
            $match = 'known_prospect_domain';
            $companyId = (string) ($known[$domain]['companyIds'][0] ?? '');
            if ($companyId !== '') {
                $contact = $this->findContactByEmail($tenantId, $email);
                if ($contact === null) {
                    $contact = $this->findOrCreateContact($tenantId, $companyId, $fromName !== '' ? $fromName : (string) strstr($email, '@', true), $email, '', '', 'inbound_email', $now);
                }
                $lead = $this->findOpenLeadForCompany($tenantId, $companyId);
                if ($lead === null) {
                    $lead = $this->createLeadForInbound($tenantId, $companyId, $contact, $fromName, $email, $subject, $now, 'inbound_email');
                    $createdLead = true;
                }
            }
        }
        if ($lead === null && !$domainMatch) {
            $allowed = in_array($domain, $settings['allowedDomains'], true);
            if (!$allowed && $settings['unknownSenderPolicy'] === 'ignore') {
                return ['status' => 'ignored', 'reason' => 'unknown_domain', 'domain' => $domain];
            }
            $allowedDomain = $allowed;
            $match = $allowedDomain ? 'allowed_domain' : 'unknown_sender';
            $companyName = trim((string) ($input['companyName'] ?? ''));
            if ($companyName === '') {
                $label = $fromName !== '' ? $fromName . ' / ' : '';
                $companyName = $label . ($domain !== '' ? $domain : 'Inbound prospect');
            }
            $companyName = mb_substr($companyName, 0, 160);
            $contactName = mb_substr($fromName !== '' ? $fromName : (string) strstr($email, '@', true), 0, 120);
            $company = $this->findOrCreateCompany($tenantId, $companyName, 'inbound_email', $now);
            $contact = $this->findOrCreateContact($tenantId, $company->id, $contactName, $email, '', '', 'inbound_email', $now);
            $lead = $this->createLeadForInbound($tenantId, $company->id, $contact, $contactName, $email, $subject, $now, 'inbound_email');
            $createdLead = true;
        } elseif ($lead !== null && $thread === null) {
            // Ensure a known-domain colleague is represented as a contact under the lead's company.
            if ($domainMatch && $lead->companyId !== null && $this->findContactByEmail($tenantId, $email) === null) {
                $this->findOrCreateContact($tenantId, $lead->companyId, $fromName !== '' ? $fromName : (string) strstr($email, '@', true), $email, '', '', 'inbound_email', $now);
            }
        }
        if ($lead === null) {
            throw new HttpException(500, 'mail_inbound_route_failed', 'Unable to route the inbound message to a CRM record.');
        }
        if ($lead->status === 'new' && !$createdLead) {
            $lead->status = 'working';
        }
        $opportunityId = $thread?->opportunityId;
        if ($opportunityId === null) {
            foreach ($this->repo->opportunitiesForTenant($tenantId) as $opportunity) {
                if ($opportunity->leadId === $lead->id && !in_array($opportunity->stage, SaleSailOpportunityDTO::CLOSED_STAGES, true)) {
                    $opportunityId = $opportunity->id;
                    break;
                }
            }
        }
        if ($thread === null) {
            $thread = $this->findThreadForLeadSubject($tenantId, $lead->id, $subject);
        }
        if ($thread === null) {
            $thread = new SaleSailMailThreadDTO(
                id: Ids::new('sst'),
                tenantId: $tenantId,
                subject: $subject !== '' ? mb_substr($subject, 0, 200) : '(no subject)',
                leadId: $lead->id,
                opportunityId: $opportunityId,
                companyId: $lead->companyId,
                contactId: $lead->contactId,
                ownerId: $lead->ownerId,
                lastMessageAt: $now,
                messageCount: 0,
                createdAt: $now,
                updatedAt: $now,
                teamId: $this->teamIdFor($lead, null, $lead->ownerId, $tenantId),
            );
            $this->repo->saveMailThread($thread);
        }
        $accountEmail = strtolower(trim((string) ($input['accountEmail'] ?? $input['toAccountEmail'] ?? '')));
        $account = $accountEmail !== '' ? $this->mailAccounts->findByEmail($tenantId, $accountEmail) : null;
        if ($externalId === null) {
            $externalId = '<' . bin2hex(random_bytes(12)) . '@inbound.sale-sail.local>';
        }
        $references = trim((string) ($input['references'] ?? ''));
        $inReplyTo = trim((string) ($input['inReplyTo'] ?? ''));
        $message = new SaleSailMailMessageDTO(
            id: Ids::new('sse'),
            tenantId: $tenantId,
            threadId: $thread->id,
            accountId: $account?->id,
            accountEmail: $account?->email ?? $accountEmail,
            direction: 'inbound',
            status: 'received',
            fromEmail: $email,
            fromName: $fromName,
            toEmails: $toEmails,
            ccEmails: $ccEmails,
            subject: $subject,
            bodyText: $body,
            messageId: $externalId,
            inReplyTo: $inReplyTo,
            references: $references,
            ownerId: $lead->ownerId,
            source: 'inbound_email',
            error: null,
            transport: null,
            attempts: 0,
            leaseToken: null,
            leaseExpiresAt: null,
            sentAt: null,
            receivedAt: $now,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveMailMessage($message);
        $attachmentErrors = $this->storeInboundAttachments($ctx, $message->id, $input['attachments'] ?? []);
        $this->refreshThread($thread, $message);
        $activity = new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $tenantId,
            leadId: $lead->id,
            opportunityId: $opportunityId,
            type: 'email',
            subject: mb_substr($subject !== '' ? $subject : '(no subject)', 0, 200),
            body: mb_substr($body, 0, 5000),
            direction: 'inbound',
            dueAt: null,
            completedAt: $now,
            ownerId: $lead->ownerId,
            source: 'inbound_email',
            externalId: $externalId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveActivity($activity);
        $lead->lastContactAt = $now;
        $lead->updatedAt = $now;
        $this->repo->saveLead($lead);
        $response = [
            'status' => 'accepted',
            'createdLead' => $createdLead,
            'leadId' => $lead->id,
            'activityId' => $activity->id,
            'threadId' => $thread->id,
            'messageId' => $message->id,
            'match' => $match,
            'domain' => $domain,
            'lead' => $lead->toArray(),
        ];
        if ($attachmentErrors !== []) {
            $response['attachmentErrors'] = $attachmentErrors;
        }
        return $response;
    }

    /** @return array<int, array<string, mixed>> */
    public function mailAgents(AuthContextDTO $ctx): array
    {
        $this->requireMailManage($ctx);
        if ($this->store === null) {
            return [];
        }
        $doc = $this->store->readTenant($ctx->tenant->id, 'sale_sail_mail_agents.json', ['version' => 1, 'items' => []]);
        return array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], 'is_array'));
    }

    /** @return array<string, mixed> */
    private function settingsView(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $settings = $this->effectiveSettings($tenantId);
        $accounts = $this->mailAccounts->forTenant($tenantId);
        $row = static fn (MailQueueDTO $a): array => $a->toArray();
        $known = $this->knownDomainDirectory($tenantId);
        return [
            'accounts' => array_map($row, $accounts),
            'outboundAccounts' => array_values(array_map($row, array_filter($accounts, static fn (MailQueueDTO $a): bool => $a->enabled && $a->outboundEnabled))),
            'defaultAccountId' => $settings['defaultAccountId'],
            'allowedDomains' => $settings['allowedDomains'],
            'unknownSenderPolicy' => $settings['unknownSenderPolicy'],
            'sharingMode' => $settings['sharingMode'],
            'freeMailDomains' => $this->mailConfig()['freeMailDomains'] ?? [],
            'knownDomains' => $known,
            'agents' => $this->mailAgentsSafe($ctx),
            'permissions' => [
                'canManage' => $this->canManageSettings($ctx),
                'canSend' => $this->allows($ctx, 'app:sale_sail:mail.use') || $this->allows($ctx, 'app:sale_sail:manage') || $this->allows($ctx, 'app:sale_sail:mail.manage'),
            ],
            'access' => $this->authAccessMap($ctx, 'sale_sail_mail_settings', SaleSailPolicies::mailSettingsObject($tenantId), SaleSailPolicies::MAIL_SETTINGS_OPERATIONS),
        ];
    }

    /** @return array<string, mixed> */
    private function composeOptions(AuthContextDTO $ctx): array
    {
        $tenantId = $ctx->tenant->id;
        $settings = $this->effectiveSettings($tenantId);
        $accounts = array_values(array_filter($this->mailAccounts->forTenant($tenantId), static fn (MailQueueDTO $a): bool => $a->enabled && $a->outboundEnabled));
        return [
            'outboundAccounts' => array_map(static fn (MailQueueDTO $a): array => ['id' => $a->id, 'name' => $a->name, 'email' => $a->email, 'isDefault' => $a->isDefault], $accounts),
            'defaultAccountId' => $settings['defaultAccountId'],
            'sharingMode' => $settings['sharingMode'],
            'canSend' => $this->allows($ctx, 'app:sale_sail:mail.use') || $this->allows($ctx, 'app:sale_sail:manage') || $this->allows($ctx, 'app:sale_sail:mail.manage'),
            'access' => $this->authAccessMap($ctx, 'sale_sail_mail_settings', SaleSailPolicies::mailSettingsObject($tenantId), SaleSailPolicies::MAIL_SETTINGS_OPERATIONS),
        ];
    }

    /** @return array<string, mixed> */
    private function mailAgentsSafe(AuthContextDTO $ctx): array
    {
        if (!$this->canManageSettings($ctx)) {
            return ['items' => []];
        }
        return ['items' => $this->mailAgents($ctx)];
    }

    /** @return array{defaultAccountId:string,allowedDomains:string[],unknownSenderPolicy:string} */
    private function effectiveSettings(string $tenantId): array
    {
        $defaults = $this->mailConfig();
        $stored = $this->storedSettings($tenantId);
        if ($this->appSettings !== null) {
            try {
                $summary = $this->appSettings->read($tenantId, 'sale_sail_mail_settings');
                $stored = array_merge($stored, $summary);
            } catch (\Throwable) {
                // Fall back to the stored document when the typed definition is unavailable.
            }
        }
        $allowed = $stored['allowedDomains'] ?? ($defaults['allowedDomains'] ?? []);
        return [
            'defaultAccountId' => trim((string) ($stored['defaultAccountId'] ?? '')),
            'allowedDomains' => array_values(array_filter(array_map(fn ($d): string => $this->normalizeDomain((string) $d), is_array($allowed) ? $allowed : []))),
            'unknownSenderPolicy' => in_array((string) ($stored['unknownSenderPolicy'] ?? ($defaults['unknownSenderPolicy'] ?? 'create_lead')), ['create_lead', 'ignore'], true)
                ? (string) ($stored['unknownSenderPolicy'] ?? ($defaults['unknownSenderPolicy'] ?? 'create_lead'))
                : 'create_lead',
            'sharingMode' => in_array((string) ($stored['sharingMode'] ?? 'owner_only'), ['owner_only', 'team_shared', 'tenant_view_all'], true)
                ? (string) ($stored['sharingMode'] ?? 'owner_only')
                : 'owner_only',
        ];
    }

    /** @return array<string, mixed> */
    private function storedSettings(string $tenantId): array
    {
        $doc = $this->repo->mailSettings($tenantId);
        return is_array($doc) ? $doc : [];
    }

    /** @return array<string, mixed> */
    private function mailConfig(): array
    {
        $sail = $this->config->get('saleSail', []);
        $mail = is_array($sail) && is_array($sail['mail'] ?? null) ? $sail['mail'] : [];
        return [
            'freeMailDomains' => is_array($mail['freeMailDomains'] ?? null) ? array_values(array_map(static fn ($d): string => strtolower((string) $d), $mail['freeMailDomains'])) : [],
            'allowedDomains' => is_array($mail['allowedDomains'] ?? null) ? array_values($mail['allowedDomains']) : [],
            'unknownSenderPolicy' => (string) ($mail['unknownSenderPolicy'] ?? 'create_lead'),
            'maxBodyLength' => (int) ($mail['maxBodyLength'] ?? 100000),
            'maxInboundBytes' => (int) ($mail['maxInboundBytes'] ?? 10485760),
        ];
    }

    /** @return array<string, array{domain:string,companyIds:string[],companyNames:string[]}> */
    public function knownDomainMap(string $tenantId): array
    {
        $map = [];
        $free = array_fill_keys($this->mailConfig()['freeMailDomains'] ?? [], true);
        foreach ($this->mailAccounts->forTenant($tenantId) as $account) {
            $own = $this->domainFromEmail($account->email);
            if ($own !== '') {
                $free[$own] = true;
            }
        }
        $companies = [];
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            $companies[$company->id] = $company;
            $domain = $this->domainFromWebsite($company->website);
            if ($domain !== '' && !isset($free[$domain])) {
                $this->addKnownDomain($map, $domain, $company->id, $company->name);
            }
        }
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            $domain = $this->domainFromEmail($contact->email);
            $company = $contact->companyId !== null ? ($companies[$contact->companyId] ?? null) : null;
            if ($domain !== '' && !isset($free[$domain]) && $company !== null) {
                $this->addKnownDomain($map, $domain, $company->id, $company->name);
            }
        }
        foreach ($this->repo->leadsForTenant($tenantId) as $lead) {
            $domain = $this->domainFromEmail($lead->email);
            if ($domain !== '' && !isset($free[$domain]) && $lead->companyId !== null) {
                $company = $companies[$lead->companyId] ?? null;
                $this->addKnownDomain($map, $domain, $lead->companyId, $company?->name ?? $lead->companyName);
            }
        }
        ksort($map);
        return $map;
    }

    /** @return array<int, array{domain:string,companies:array<int,array{id:string,name:string}>}> */
    private function knownDomainDirectory(string $tenantId): array
    {
        $rows = [];
        foreach ($this->knownDomainMap($tenantId) as $domain => $row) {
            $companies = [];
            foreach ($row['companyIds'] as $index => $companyId) {
                $companies[] = ['id' => $companyId, 'name' => $row['companyNames'][$index] ?? ''];
            }
            $rows[] = ['domain' => $domain, 'companies' => $companies];
        }
        return $rows;
    }

    /** @param array<string, array{domain:string,companyIds:string[],companyNames:string[]}> $map */
    private function addKnownDomain(array &$map, string $domain, string $companyId, string $companyName): void
    {
        if (!isset($map[$domain])) {
            $map[$domain] = ['domain' => $domain, 'companyIds' => [], 'companyNames' => []];
        }
        if (!in_array($companyId, $map[$domain]['companyIds'], true)) {
            $map[$domain]['companyIds'][] = $companyId;
            $map[$domain]['companyNames'][] = $companyName;
        }
    }

    /** @return array<string, mixed> */
    private function threadView(AuthContextDTO $ctx, SaleSailMailThreadDTO $thread, array $messages): array
    {
        $rows = array_values(array_map(fn (SaleSailMailMessageDTO $m): array => $this->messageView($ctx, $m), $messages));
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['createdAt'], (string) $b['createdAt']));
        $view = $thread->toArray() + [
            'messages' => $rows,
            'lastMessageAt' => $rows !== [] ? (string) end($rows)['createdAt'] : $thread->lastMessageAt,
            'ownerName' => $thread->ownerId !== null ? ($this->userName($thread->ownerId, $thread->tenantId) ?? '') : '',
        ];
        $mode = $this->effectiveSettings($thread->tenantId)['sharingMode'];
        $effectiveTeam = $this->threadTeamId($thread);
        $effectiveOwner = $this->threadOwnerId($thread);
        $view['sharingMode'] = $mode;
        $view['teamId'] = $effectiveTeam;
        $view['teamName'] = $this->teamNameFor($effectiveTeam, $thread->tenantId);
        $view['ownerId'] = $effectiveOwner;
        $view['ownerName'] = $effectiveOwner !== null ? ($this->userName($effectiveOwner, $thread->tenantId) ?? '') : '';
        $view['ownership'] = [
            'yours' => $effectiveOwner !== null && $effectiveOwner === $ctx->user?->id,
            'unassigned' => $effectiveOwner === null,
            'colleagueOwned' => $effectiveOwner !== null && $effectiveOwner !== $ctx->user?->id,
            'teamShared' => $mode === 'team_shared' && $effectiveTeam !== null,
            'teamReadable' => $effectiveTeam !== null && SaleSailPolicies::teamAllowsRead($ctx, $effectiveTeam),
            'mode' => $mode,
        ];
        $view['permissions'] = [
            'canCompose' => $this->threadManageableBy($ctx, $thread) && $this->allows($ctx, 'app:sale_sail:mail.use'),
            'canViewAll' => $this->canViewAllMail($ctx),
        ];
        $view['access'] = $this->authAccessMap($ctx, 'sale_sail_mail_thread', $this->threadPolicyObject($thread), SaleSailPolicies::MAIL_THREAD_OPERATIONS);
        return $view;
    }

    /** @return array<string, mixed> */
    private function messageView(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): array
    {
        $tenantId = $ctx->tenant->id;
        $attachments = [];
        $messagePolicy = $this->messagePolicyObject($message);
        foreach ($this->attachments->itemsForEntity($tenantId, 'sale_sail_mail_message', $message->id) as $attachment) {
            $attachments[] = [
                'id' => $attachment->id,
                'filename' => $attachment->filename,
                'mime' => $attachment->mime,
                'extension' => $attachment->extension,
                'sizeBytes' => $attachment->sizeBytes,
                'description' => $attachment->description,
                'uploadedById' => $attachment->uploadedById,
                'uploadedByName' => $attachment->uploadedByName,
                'uploadedAt' => $attachment->uploadedAt,
                'access' => $this->authAccessMap($ctx, 'sale_sail_mail_attachment', $messagePolicy + ['id' => $attachment->id], SaleSailPolicies::MAIL_ATTACHMENT_OPERATIONS),
            ];
        }
        $manageable = $this->messageManageableBy($ctx, $message);
        $outbound = $message->direction === 'outbound';
        $permissions = [
            'canEdit' => $manageable && $outbound && $message->status === 'draft',
            'canSend' => $manageable && $outbound && $message->status === 'draft',
            'canRetry' => $manageable && $outbound && $message->status === 'failed',
        ];
        return $message->toArray() + [
            'attachments' => $attachments,
            'permissions' => $permissions,
            'access' => $this->authAccessMap($ctx, 'sale_sail_mail_message', $messagePolicy, SaleSailPolicies::MAIL_MESSAGE_OPERATIONS),
        ];
    }

    private function refreshThread(SaleSailMailThreadDTO $thread, ?SaleSailMailMessageDTO $latest): void
    {
        $messages = array_values(array_filter($this->repo->mailMessagesForTenant($thread->tenantId), static fn (SaleSailMailMessageDTO $m): bool => $m->threadId === $thread->id));
        $now = Dates::now();
        $thread->messageCount = count($messages);
        $thread->lastMessageAt = $latest?->createdAt ?? $thread->lastMessageAt ?? $now;
        $thread->updatedAt = $now;
        $this->repo->saveMailThread($thread);
    }

    private function latestThreadMessage(string $tenantId, string $threadId, string $excludeId): ?SaleSailMailMessageDTO
    {
        $messages = array_values(array_filter(
            $this->repo->mailMessagesForTenant($tenantId),
            static fn (SaleSailMailMessageDTO $m): bool => $m->threadId === $threadId && $m->id !== $excludeId && $m->messageId !== ''
        ));
        usort($messages, static fn (SaleSailMailMessageDTO $a, SaleSailMailMessageDTO $b): int => strcmp($b->createdAt, $a->createdAt));
        return $messages[0] ?? null;
    }

    private function recordOutboundActivity(AuthContextDTO $ctx, SaleSailMailThreadDTO $thread, SaleSailMailMessageDTO $message, string $now): void
    {
        if ($thread->leadId === null && $thread->opportunityId === null) {
            return;
        }
        $activity = new SaleSailActivityDTO(
            id: Ids::new('ssa'),
            tenantId: $ctx->tenant->id,
            leadId: $thread->leadId,
            opportunityId: $thread->opportunityId,
            type: 'email',
            subject: mb_substr($message->subject, 0, 200),
            body: mb_substr($message->bodyText, 0, 5000),
            direction: 'outbound',
            dueAt: null,
            completedAt: $now,
            ownerId: $message->ownerId ?? $ctx->user->id,
            source: 'mail_outbound',
            externalId: $message->messageId,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveActivity($activity);
        if ($thread->leadId !== null) {
            $lead = $this->repo->findLead($ctx->tenant->id, $thread->leadId);
            if ($lead !== null) {
                if ($lead->status === 'new') {
                    $lead->status = 'working';
                }
                $lead->lastContactAt = $now;
                $lead->updatedAt = $now;
                $this->repo->saveLead($lead);
            }
        }
    }

    private function findThreadByReferences(string $tenantId, mixed $inReplyTo, mixed $references): ?SaleSailMailThreadDTO
    {
        $refs = [];
        foreach ([$inReplyTo, $references] as $raw) {
            $values = is_array($raw) ? $raw : [$raw];
            foreach ($values as $value) {
                if (!is_string($value)) {
                    continue;
                }
                if (preg_match_all('/<[^<>\s]+>/', $value, $matches) > 0) {
                    foreach ($matches[0] as $token) {
                        $refs[] = $token;
                    }
                } elseif (trim($value) !== '') {
                    $refs[] = trim($value);
                }
            }
        }
        foreach (array_reverse(array_values(array_unique($refs))) as $ref) {
            $message = $this->repo->findMailMessageByRfcId($tenantId, $ref);
            if ($message !== null) {
                $thread = $this->repo->findMailThread($tenantId, $message->threadId);
                if ($thread !== null) {
                    return $thread;
                }
            }
        }
        return null;
    }

    private function findThreadForLeadSubject(string $tenantId, string $leadId, string $subject): ?SaleSailMailThreadDTO
    {
        $normalized = $this->normalizeSubject($subject);
        foreach ($this->repo->mailThreadsForTenant($tenantId) as $thread) {
            if ($thread->leadId === $leadId && $this->normalizeSubject($thread->subject) === $normalized) {
                return $thread;
            }
        }
        return null;
    }

    private function normalizeSubject(string $subject): string
    {
        $value = strtolower(trim($subject));
        do {
            $next = preg_replace('/^(re|fwd?|fw)\s*:\s*/i', '', $value) ?? $value;
            $changed = $next !== $value;
            $value = trim($next);
        } while ($changed);
        return $value;
    }

    private function findContactByEmail(string $tenantId, string $email): ?SaleSailContactDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            if ($contact->email === $email) {
                return $contact;
            }
        }
        return null;
    }

    private function findLeadForContact(string $tenantId, SaleSailContactDTO $contact): ?SaleSailLeadDTO
    {
        $matches = [];
        foreach ($this->repo->leadsForTenant($tenantId) as $lead) {
            if ($lead->contactId === $contact->id && !in_array($lead->status, ['converted', 'disqualified'], true)) {
                $matches[] = $lead;
            }
        }
        if ($matches === [] && $contact->email !== '') {
            $lead = $this->repo->findLeadByEmail($tenantId, $contact->email);
            return $lead;
        }
        usort($matches, static fn (SaleSailLeadDTO $a, SaleSailLeadDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        return $matches[0] ?? null;
    }

    private function findOpenLeadForCompany(string $tenantId, string $companyId): ?SaleSailLeadDTO
    {
        $matches = array_values(array_filter(
            $this->repo->leadsForTenant($tenantId),
            static fn (SaleSailLeadDTO $lead): bool => $lead->companyId === $companyId && !in_array($lead->status, ['converted', 'disqualified'], true)
        ));
        usort($matches, static fn (SaleSailLeadDTO $a, SaleSailLeadDTO $b): int => strcmp($b->updatedAt, $a->updatedAt));
        return $matches[0] ?? null;
    }

    private function createLeadForInbound(string $tenantId, string $companyId, SaleSailContactDTO $contact, string $fromName, string $email, string $subject, string $now, string $source): SaleSailLeadDTO
    {
        $company = $this->repo->findCompany($tenantId, $companyId);
        if ($company === null) {
            throw HttpException::notFound('Prospect company not found.', 'sale_sail_company_not_found');
        }
        $contactName = $contact->name !== '' ? $contact->name : ($fromName !== '' ? $fromName : (string) strstr($email, '@', true));
        $lead = new SaleSailLeadDTO(
            id: Ids::new('ssl'),
            tenantId: $tenantId,
            companyId: $company->id,
            contactId: $contact->id,
            companyName: $company->name,
            contactName: $contactName,
            email: $email,
            phone: $contact->phone,
            jobTitle: $contact->jobTitle,
            source: $source !== '' ? $source : 'inbound_email',
            status: 'new',
            rating: 'warm',
            ownerId: null,
            estimatedValue: 0.0,
            currency: $this->defaultCurrency(),
            notes: $subject !== '' ? 'Inbound enquiry: ' . mb_substr($subject, 0, 190) : 'Inbound email enquiry.',
            nextStep: 'Reply to inbound email and qualify the enquiry.',
            checklist: [],
            createdAt: $now,
            updatedAt: $now,
            teamId: $company->teamId,
        );
        $this->repo->saveLead($lead);
        return $lead;
    }

    private function findOrCreateCompany(string $tenantId, string $name, string $source, string $now): SaleSailCompanyDTO
    {
        foreach ($this->repo->companiesForTenant($tenantId) as $company) {
            if (strcasecmp(trim($company->name), trim($name)) === 0) {
                return $company;
            }
        }
        $company = new SaleSailCompanyDTO(Ids::new('ssc'), $tenantId, mb_substr($name, 0, 160), '', '', '', '', '', 'prospect', $source, '', null, null, $now, $now);
        $this->repo->saveCompany($company);
        return $company;
    }

    private function findOrCreateContact(string $tenantId, string $companyId, string $name, string $email, string $phone, string $jobTitle, string $source, string $now): SaleSailContactDTO
    {
        foreach ($this->repo->contactsForTenant($tenantId) as $contact) {
            if ($contact->email !== '' && strcasecmp($contact->email, $email) === 0) {
                if ($contact->companyId === null) {
                    $contact->companyId = $companyId;
                    $contact->updatedAt = $now;
                    $this->repo->saveContact($contact);
                }
                return $contact;
            }
        }
        $contactName = $name !== '' ? $name : (string) strstr($email, '@', true);
        $contact = new SaleSailContactDTO(Ids::new('ssp'), $tenantId, $companyId, mb_substr($contactName, 0, 120), strtolower(trim($email)), $phone, $jobTitle, '', $source, null, null, $now, $now);
        $this->repo->saveContact($contact);
        return $contact;
    }

    private function storeInboundAttachments(AuthContextDTO $ctx, string $messageId, mixed $rawAttachments): array
    {
        $errors = [];
        $rows = is_array($rawAttachments) ? $rawAttachments : [];
        $index = 0;
        foreach ($rows as $row) {
            $index++;
            if (!is_array($row)) {
                continue;
            }
            $filename = trim((string) ($row['filename'] ?? ($row['name'] ?? '')));
            $encoded = (string) ($row['contentBase64'] ?? ($row['content'] ?? ''));
            if ($encoded === '') {
                $errors[] = ['index' => $index, 'message' => 'Empty attachment content.'];
                continue;
            }
            $bytes = base64_decode($encoded, true);
            if ($bytes === false || $bytes === '') {
                $errors[] = ['index' => $index, 'filename' => $filename, 'message' => 'Attachment content is not valid base64.'];
                continue;
            }
            try {
                $this->attachments->storeBytes($ctx, 'sale_sail_mail_message', $messageId, $filename !== '' ? $filename : 'attachment', $bytes);
            } catch (HttpException $e) {
                $detail = is_array($e->details['fields'] ?? null) ? implode(' ', array_map('strval', $e->details['fields'])) : $e->getMessage();
                $errors[] = ['index' => $index, 'filename' => $filename, 'message' => $detail];
            }
        }
        return $errors;
    }

    private function resolveAccount(AuthContextDTO $ctx, string $accountId, array &$errors): MailQueueDTO
    {
        $tenantId = $ctx->tenant->id;
        if ($accountId !== '') {
            $account = $this->mailAccounts->find($tenantId, $accountId);
            if ($account === null || !$account->enabled || !$account->outboundEnabled) {
                $errors['accountId'] = 'Choose an enabled outbound mail account.';
            } else {
                return $account;
            }
        } else {
            $settings = $this->effectiveSettings($tenantId);
            if ($settings['defaultAccountId'] !== '') {
                $account = $this->mailAccounts->find($tenantId, $settings['defaultAccountId']);
                if ($account !== null && $account->enabled && $account->outboundEnabled) {
                    return $account;
                }
            }
            foreach ($this->mailAccounts->forTenant($tenantId) as $account) {
                if ($account->enabled && $account->outboundEnabled) {
                    return $account;
                }
            }
            $errors['accountId'] = 'Add and enable an outbound mail account under Administration -> Mail accounts.';
        }
        throw HttpException::validation($errors !== [] ? $errors : ['accountId' => 'Choose an enabled outbound mail account.']);
    }

    /** @return string[] */
    private function parseEmails(mixed $value, string $field, array &$errors, bool $required = false): array
    {
        $rows = [];
        if (is_array($value)) {
            foreach ($value as $entry) {
                foreach (preg_split('/[,;\s]+/', trim((string) $entry)) ?: [] as $part) {
                    if ($part !== '') {
                        $rows[] = $part;
                    }
                }
            }
        } elseif (is_string($value)) {
            foreach (preg_split('/[,;\s]+/', trim($value)) ?: [] as $part) {
                if ($part !== '') {
                    $rows[] = $part;
                }
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $candidate = trim($row, " \t<>\"'");
            if (preg_match('/^(.*)<([^<>]+)>$/', $row, $m) === 1) {
                $candidate = trim($m[2]);
            }
            $candidate = strtolower($candidate);
            if (filter_var($candidate, FILTER_VALIDATE_EMAIL) === false) {
                $errors[$field] = 'Enter valid email addresses, separated by commas.';
                continue;
            }
            $out[] = $candidate;
        }
        $out = array_values(array_unique($out));
        if ($required && $out === [] && !isset($errors[$field])) {
            $errors[$field] = 'Enter at least one recipient email address.';
        }
        return $out;
    }

    private function cleanSubject(string $subject): string
    {
        $subject = trim(preg_replace('/[\r\n\t]+/', ' ', $subject) ?? $subject);
        return mb_substr($subject, 0, 200);
    }

    private function cleanBody(string $body): string
    {
        $body = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $body);
        $max = (int) ($this->mailConfig()['maxBodyLength'] ?? 100000);
        $body = trim($body);
        return $max > 0 && mb_strlen($body) > $max ? mb_substr($body, 0, $max) : $body;
    }

    private function optionalId(mixed $value): ?string
    {
        $id = trim((string) ($value ?? ''));
        return $id !== '' ? $id : null;
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = ltrim($domain, '@');
        $domain = preg_replace('/^https?:\/\//', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0];
        $domain = explode(':', $domain)[0];
        $domain = rtrim($domain, '.');
        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain) === 1 ? $domain : '';
    }

    private function domainFromEmail(string $email): string
    {
        $at = strrpos(strtolower(trim($email)), '@');
        return $at === false ? '' : $this->normalizeDomain(substr($email, $at + 1));
    }

    private function domainFromWebsite(string $website): string
    {
        $website = trim($website);
        if ($website === '') {
            return '';
        }
        if (!preg_match('#^https?://#i', $website)) {
            $website = 'https://' . $website;
        }
        $host = parse_url($website, PHP_URL_HOST);
        return is_string($host) ? $this->normalizeDomain($host) : '';
    }

    private function defaultCurrency(): string
    {
        $sail = $this->config->get('saleSail', []);
        $currency = is_array($sail) ? strtoupper(trim((string) ($sail['defaultCurrency'] ?? 'EUR'))) : 'EUR';
        return $currency !== '' ? $currency : 'EUR';
    }

    private function findMessageOrFail(AuthContextDTO $ctx, string $id): SaleSailMailMessageDTO
    {
        $message = $this->repo->findMailMessage($ctx->tenant->id, $id);
        if ($message === null) {
            throw HttpException::notFound('Mail message not found.', 'sale_sail_mail_message_not_found');
        }
        return $message;
    }

    private function leasedMessageOrFail(AuthContextDTO $ctx, string $id, string $leaseToken): SaleSailMailMessageDTO
    {
        $message = $this->findMessageOrFail($ctx, $id);
        if ($message->status !== 'leased' || $message->leaseToken === null || $leaseToken === '' || !hash_equals($message->leaseToken, $leaseToken)) {
            throw new HttpException(409, 'mail_lease_invalid', 'The message lease is missing, expired or invalid.');
        }
        if ($message->leaseExpiresAt !== null && Dates::isPast($message->leaseExpiresAt)) {
            throw new HttpException(409, 'mail_lease_expired', 'The message lease has expired.');
        }
        return $message;
    }

    public function canAccessMessage(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): bool
    {
        return $this->messageVisibleTo($ctx, $message);
    }

    public function canManageMessage(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): bool
    {
        return $this->messageManageableBy($ctx, $message);
    }

    private function canViewAllMail(AuthContextDTO $ctx): bool
    {
        return $ctx->tenantCan('app:sale_sail:viewAll');
    }

    private function canManageSettings(AuthContextDTO $ctx): bool
    {
        return $ctx->isMasterAdmin() || $ctx->tenantCan('core:admin.tenant') || $ctx->tenantCan('app:sale_sail:mail.manage');
    }

    private function recordVisibleTo(AuthContextDTO $ctx, ?string $ownerId, ?string $teamId = null): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'sale_sail_mail_thread', 'read', [
                'id' => 'record', 'tenantId' => $ctx->tenant->id, 'ownerId' => $ownerId, 'teamId' => $teamId,
                'sharingMode' => 'team_shared', 'leadExists' => false, 'opportunityExists' => false,
            ]);
        }
        return SaleSailPolicies::recordVisible($ctx, ['ownerId' => $ownerId, 'teamId' => $teamId]);
    }

    private function recordManageableBy(AuthContextDTO $ctx, ?string $ownerId, ?string $teamId = null): bool
    {
        if (!$this->allows($ctx, 'app:sale_sail:mail.use') && !$this->allows($ctx, 'app:sale_sail:manage') && !$this->allows($ctx, 'app:sale_sail:mail.manage')) {
            return false;
        }
        if ($this->canViewAllMail($ctx)) {
            return true;
        }
        if ($ownerId !== null && $ownerId === $ctx->user?->id) {
            return true;
        }
        return SaleSailPolicies::teamAllowsManage($ctx, $teamId, 'app:sale_sail:manage')
            || SaleSailPolicies::teamAllowsManage($ctx, $teamId, 'app:sale_sail:mail.manage');
    }

    private function threadVisibleTo(AuthContextDTO $ctx, SaleSailMailThreadDTO $thread): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'sale_sail_mail_thread', 'read', $this->threadPolicyObject($thread));
        }
        return SaleSailPolicies::threadVisible($ctx, $this->threadPolicyObject($thread));
    }

    private function threadManageableBy(AuthContextDTO $ctx, SaleSailMailThreadDTO $thread): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'sale_sail_mail_thread', 'manage', $this->threadPolicyObject($thread));
        }
        return SaleSailPolicies::threadManageable($ctx, $this->threadPolicyObject($thread));
    }

    private function messageVisibleTo(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'sale_sail_mail_message', 'read', $this->messagePolicyObject($message));
        }
        return SaleSailPolicies::messageVisible($ctx, $this->messagePolicyObject($message));
    }

    private function messageManageableBy(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'sale_sail_mail_message', 'manage', $this->messagePolicyObject($message));
        }
        return SaleSailPolicies::messageManageable($ctx, $this->messagePolicyObject($message));
    }

    private function findMessageForWorkOrFail(AuthContextDTO $ctx, string $id): SaleSailMailMessageDTO
    {
        $message = $this->repo->findMailMessage($ctx->tenant->id, $id);
        if ($message === null || !$this->messageVisibleTo($ctx, $message)) {
            throw HttpException::notFound('Mail message not found.', 'sale_sail_mail_message_not_found');
        }
        if (!$this->messageManageableBy($ctx, $message)) {
            throw new HttpException(403, 'sale_sail_record_forbidden', 'This mail message belongs to another sales owner.');
        }
        return $message;
    }

    private function teamIdFor(?SaleSailLeadDTO $lead, ?SaleSailOpportunityDTO $opportunity, ?string $ownerId, string $tenantId): ?string
    {
        if ($lead !== null && $lead->teamId !== null && $lead->teamId !== '') {
            return $lead->teamId;
        }
        if ($opportunity !== null && $opportunity->teamId !== null && $opportunity->teamId !== '') {
            return $opportunity->teamId;
        }
        if ($ownerId !== null && $ownerId !== '' && $this->users !== null) {
            $owner = $this->users->findById($ownerId);
            if ($owner !== null && $owner->tenantId === $tenantId) {
                if ($this->groups !== null) {
                    $active = [];
                    foreach ($this->groups->forTenant($tenantId) as $group) {
                        if ($group->active) {
                            $active[$group->id] = true;
                        }
                    }
                    $teams = array_values(array_filter($owner->groupIds, static fn (string $id): bool => isset($active[$id])));
                    return count($teams) === 1 ? $teams[0] : null;
                }
                if ($owner->groupIds !== []) {
                    return (string) $owner->groupIds[0];
                }
            }
        }
        return null;
    }

    private function threadTeamId(SaleSailMailThreadDTO $thread): ?string
    {
        if ($thread->teamId !== null && $thread->teamId !== '') {
            return $thread->teamId;
        }
        $lead = $thread->leadId !== null ? $this->repo->findLead($thread->tenantId, $thread->leadId) : null;
        if ($lead !== null && $lead->teamId !== null && $lead->teamId !== '') {
            return $lead->teamId;
        }
        $opportunity = $thread->opportunityId !== null ? $this->repo->findOpportunity($thread->tenantId, $thread->opportunityId) : null;
        if ($opportunity !== null && $opportunity->teamId !== null && $opportunity->teamId !== '') {
            return $opportunity->teamId;
        }
        return $this->teamIdFor($lead, $opportunity, $thread->ownerId, $thread->tenantId);
    }

    private function threadOwnerId(SaleSailMailThreadDTO $thread): ?string
    {
        if ($thread->leadId !== null) {
            $lead = $this->repo->findLead($thread->tenantId, $thread->leadId);
            if ($lead !== null) {
                return $lead->ownerId;
            }
        }
        if ($thread->opportunityId !== null) {
            $opportunity = $this->repo->findOpportunity($thread->tenantId, $thread->opportunityId);
            if ($opportunity !== null) {
                return $opportunity->ownerId;
            }
        }
        return $thread->ownerId;
    }

    private function teamNameFor(?string $teamId, string $tenantId): string
    {
        if ($teamId === null || $teamId === '' || $this->groups === null) {
            return '';
        }
        return $this->groups->find($tenantId, $teamId)?->name ?? '';
    }

    private function userName(?string $userId, string $tenantId): ?string
    {
        if ($userId === null || $userId === '' || $this->users === null) {
            return null;
        }
        $user = $this->users->findById($userId);
        return $user !== null && $user->tenantId === $tenantId ? $user->name : null;
    }

    private function requireMailView(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'app:sale_sail:view') && !$this->allows($ctx, 'app:sale_sail:mail.use') && !$this->allows($ctx, 'app:sale_sail:manage') && !$this->allows($ctx, 'app:sale_sail:mail.manage')) {
            throw HttpException::forbidden('You do not have permission to view Sale Sail mail.', 'sale_sail_view_forbidden');
        }
    }

    private function requireMailUse(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'app:sale_sail:mail.use') && !$this->allows($ctx, 'app:sale_sail:manage') && !$this->allows($ctx, 'app:sale_sail:mail.manage')) {
            throw HttpException::forbidden('You do not have permission to compose Sale Sail mail.', 'sale_sail_mail_forbidden');
        }
    }

    private function requireMailManage(AuthContextDTO $ctx): void
    {
        if (!$this->canManageSettings($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage Sale Sail mail settings.', 'sale_sail_mail_manage_forbidden');
        }
    }

    private function requireInbound(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'app:sale_sail:inbound.receive') && !$this->allows($ctx, 'app:sale_sail:mail.agent') && !$this->allows($ctx, 'core:mail.agent')) {
            throw HttpException::forbidden('This endpoint requires a Sale Sail inbound mail gateway token.', 'sale_sail_inbound_forbidden');
        }
    }

    private function requireAgent(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'app:sale_sail:mail.agent') && !$this->allows($ctx, 'core:mail.agent')) {
            throw HttpException::forbidden('This endpoint requires a Sale Sail mail gateway token.', 'sale_sail_mail_agent_forbidden');
        }
    }
    private function hasRestrictedRecipient(SaleSailMailMessageDTO $message): bool
    {
        if ($this->privacy === null) {
            return false;
        }
        foreach (array_merge($message->toEmails, $message->ccEmails) as $email) {
            if ($this->privacy->isRestrictedEmail($message->tenantId, (string) $email)) {
                return true;
            }
        }
        return false;
    }

}
