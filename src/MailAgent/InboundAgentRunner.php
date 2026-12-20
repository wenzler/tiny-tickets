<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use RuntimeException;

/**
 * Skeleton, NOT RECOMMENDED inbound mail polling script. It isolates inbound
 * parsing/attacks from core and only forwards messages from whitelisted
 * sender domains that reference an existing outbound Message-ID; core then
 * appends a public reply only when the sender matches the incident requester.
 * It never creates new incidents.
 */
final class InboundAgentRunner
{
    /** @var array<string, array<string, mixed>> */
    private array $accounts = [];
    private ApiClient $api;
    private string $stateFile;
    private string $agentName;

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config, private readonly bool $logToStderr = true)
    {
        $accounts = is_array($config['accounts'] ?? null) ? $config['accounts'] : [];
        foreach ($accounts as $index => $account) {
            if (!is_array($account) || !is_array($account['imap'] ?? null)) {
                continue;
            }
            $email = strtolower(trim((string) ($account['email'] ?? '')));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('Inbound account #' . ($index + 1) . ' has an invalid email address.');
            }
            $this->accounts[$email] = $account;
        }
        if ($this->accounts === []) {
            throw new RuntimeException('No inbound accounts with imap configuration found.');
        }
        $this->api = new ApiClient($config);
        $stateFile = trim((string) ($config['inboundStateFile'] ?? ''));
        if ($stateFile === '') {
            $base = getenv('XDG_STATE_HOME');
            if (!is_string($base) || $base === '') {
                $home = getenv('HOME');
                $base = (is_string($home) && $home !== '' ? $home : sys_get_temp_dir()) . '/.local/state';
            }
            $stateFile = rtrim($base, '/') . '/tiny-tickets-mail-agent/state-inbound.json';
        }
        $this->stateFile = $stateFile;
        $this->agentName = trim((string) ($config['agentName'] ?? $config['name'] ?? 'inbound-agent')) ?: 'inbound-agent';
    }

    public function runOnce(): array
    {
        $state = $this->loadState();
        $stats = ['received' => 0, 'forwarded' => 0, 'ignored' => 0, 'saleSailForwarded' => 0];
        $saleSailPolicyDomains = [];
        $saleSailPolicyLoaded = false;
        foreach ($this->accounts as $email => $account) {
            $imapConfig = $account['imap'];
            $folder = (string) ($account['inboundFolder'] ?? $imapConfig['folder'] ?? 'INBOX');
            $saleSailInbound = !empty($account['saleSailInbound']) || !empty($this->config['saleSailInbound']);
            if ($saleSailInbound && !$saleSailPolicyLoaded) {
                $saleSailPolicyLoaded = true;
                try {
                    $policy = $this->api->saleSailInboundPolicy();
                    $saleSailPolicyDomains = array_values(array_unique(array_map(
                        static fn ($d): string => strtolower(ltrim(trim((string) $d), '@')),
                        array_merge(is_array($policy['knownDomains'] ?? null) ? $policy['knownDomains'] : [], is_array($policy['allowedDomains'] ?? null) ? $policy['allowedDomains'] : [])
                    )));
                } catch (\Throwable $e) {
                    $this->log('Sale Sail inbound policy could not be loaded: ' . $e->getMessage());
                }
            }
            $whitelist = $account['domainWhitelist'] ?? $this->config['domainWhitelist'] ?? [];
            $whitelist = array_values(array_filter(array_map(static fn ($d): string => strtolower(ltrim(trim((string) $d), '@')), is_array($whitelist) ? $whitelist : [])));
            if ($whitelist === [] && !$saleSailInbound) {
                $this->log('Inbound account ' . $email . ' has no domainWhitelist; skipping (skeleton is not recommended).');
                continue;
            }
            $stateKey = $email . '|' . $folder;
            $client = new ImapClient($imapConfig);
            try {
                $client->connect();
                $meta = $client->select($folder);
                $accountState = is_array($state[$stateKey] ?? null) ? $state[$stateKey] : null;
                if ($accountState === null || (int) ($accountState['uidValidity'] ?? 0) !== $meta['uidValidity']) {
                    $accountState = ['uidValidity' => $meta['uidValidity'], 'lastUid' => 0];
                    $criteria = 'UNSEEN';
                } else {
                    $lastUid = (int) ($accountState['lastUid'] ?? 0);
                    $criteria = $lastUid > 0 ? 'UID ' . ($lastUid + 1) . ':*' : 'UNSEEN';
                }
                $lastUid = (int) ($accountState['lastUid'] ?? 0);
                $uids = array_values(array_filter($client->uidSearch($criteria), static fn (int $uid): bool => $uid > $lastUid));
                foreach ($uids as $uid) {
                    $raw = $client->fetchRaw($uid);
                    $stats['received']++;
                    $parsed = MessageParser::parseMessage($raw);
                    $headers = $parsed['headers'];
                    $fromHeader = (string) ($headers['from'] ?? '');
                    $fromEmail = MessageParser::emailFromHeader($fromHeader);
                    $fromName = MessageParser::nameFromHeader($fromHeader);
                    $domain = $fromEmail !== '' ? strtolower(substr(strrchr($fromEmail, '@') ?: '', 1)) : '';
                    $allowedByStatic = $whitelist !== [] && in_array($domain, $whitelist, true);
                    $allowedBySaleSail = $saleSailInbound && in_array($domain, $saleSailPolicyDomains, true);
                    if ($domain === '' || (!$allowedByStatic && !$allowedBySaleSail)) {
                        $stats['ignored']++;
                        $this->markSeenAndState($client, $imapConfig, $uid, $state, $stateKey, $meta['uidValidity'], $lastUid);
                        continue;
                    }
                    $message = [
                        'accountEmail' => $email,
                        'from' => $fromEmail,
                        'fromName' => $fromName,
                        'subject' => (string) ($headers['subject'] ?? ''),
                        'messageId' => (string) ($headers['message-id'] ?? ''),
                        'inReplyTo' => (string) ($headers['in-reply-to'] ?? ''),
                        'references' => (string) ($headers['references'] ?? ''),
                        'to' => MessageParser::emailsFromHeader((string) ($headers['to'] ?? '')),
                        'cc' => MessageParser::emailsFromHeader((string) ($headers['cc'] ?? '')),
                        'date' => (string) ($headers['date'] ?? ''),
                        'body' => $parsed['textBody'],
                        'attachments' => $parsed['attachments'],
                    ];
                    $payload = [
                        'direction' => 'inbound',
                        'agent' => $this->agentName,
                        'account' => ['email' => $email],
                        'message' => $message,
                    ];
                    $filters = is_array($account['filters'] ?? null) ? $account['filters'] : [];
                    if ($filters !== []) {
                        $filtered = FilterRunner::run($filters, $payload);
                        foreach ($filtered['errors'] as $error) {
                            $this->log('Inbound filter: ' . $error);
                        }
                        $payload = $filtered['payload'];
                        if ($filtered['action'] !== 'accept') {
                            $stats['ignored']++;
                            $this->log('Inbound message dropped/rejected by filter: ' . ($filtered['reason'] ?? ''));
                            $this->markSeenAndState($client, $imapConfig, $uid, $state, $stateKey, $meta['uidValidity'], $lastUid);
                            continue;
                        }
                    }
                    $final = is_array($payload['message'] ?? null) ? $payload['message'] : $message;
                    if ($allowedByStatic) {
                        try {
                            $response = $this->api->inbound([
                                'accountEmail' => $final['accountEmail'] ?? $email,
                                'from' => $final['from'] ?? $fromEmail,
                                'subject' => $final['subject'] ?? '',
                                'messageId' => $final['messageId'] ?? '',
                                'inReplyTo' => $final['inReplyTo'] ?? '',
                                'references' => $final['references'] ?? '',
                                'body' => $final['body'] ?? '',
                            ]);
                            if (($response['status'] ?? '') === 'accepted') {
                                $stats['forwarded']++;
                                $this->log('Inbound reply accepted for ' . ($response['ticketNumber'] ?? 'ticket') . '.');
                            } else {
                                $stats['ignored']++;
                                $this->log('Inbound message ignored: ' . ($response['reason'] ?? 'unknown'));
                            }
                        } catch (\Throwable $e) {
                            $stats['ignored']++;
                            $this->log('Inbound forward failed: ' . $e->getMessage());
                        }
                    }
                    // Optional CRM capture: forward the same accepted message to
                    // Sale Sail, where it becomes a lead activity or a new lead.
                    if ($saleSailInbound) {
                        try {
                            $crm = $this->api->saleSailInbound([
                                'accountEmail' => $final['accountEmail'] ?? $email,
                                'from' => $final['from'] ?? $fromEmail,
                                'fromName' => $final['fromName'] ?? $fromName,
                                'toEmails' => is_array($final['to'] ?? null) ? $final['to'] : [],
                                'ccEmails' => is_array($final['cc'] ?? null) ? $final['cc'] : [],
                                'subject' => $final['subject'] ?? '',
                                'messageId' => $final['messageId'] ?? '',
                                'inReplyTo' => $final['inReplyTo'] ?? '',
                                'references' => $final['references'] ?? '',
                                'date' => $final['date'] ?? '',
                                'body' => $final['body'] ?? '',
                                'attachments' => is_array($final['attachments'] ?? null) ? $final['attachments'] : [],
                            ]);
                            if (($crm['status'] ?? '') === 'accepted') {
                                $stats['saleSailForwarded']++;
                                $this->log('Inbound email forwarded to Sale Sail (' . ($crm['createdLead'] ?? false ? 'new lead' : 'lead activity') . ').');
                            }
                        } catch (\Throwable $e) {
                            $this->log('Sale Sail inbound forward failed: ' . $e->getMessage());
                        }
                    }
                    $this->markSeenAndState($client, $imapConfig, $uid, $state, $stateKey, $meta['uidValidity'], $lastUid);
                }
            } catch (\Throwable $e) {
                $this->log('Inbound IMAP poll failed for ' . $email . ': ' . $e->getMessage());
            } finally {
                $client->close();
            }
        }
        return $stats;
    }

    public function run(): void
    {
        $interval = max(1, (int) ($this->config['pollInterval'] ?? 30));
        while (true) {
            try {
                $this->runOnce();
            } catch (\Throwable $e) {
                $this->log('Inbound poll cycle failed: ' . $e->getMessage());
            }
            sleep($interval);
        }
    }

    private function markSeenAndState(ImapClient $client, array $imapConfig, int $uid, array &$state, string $stateKey, int $uidValidity, int &$lastUid): void
    {
        if (($imapConfig['markSeen'] ?? true) !== false) {
            $client->markSeen($uid);
        }
        $lastUid = max($lastUid, $uid);
        $state[$stateKey] = ['uidValidity' => $uidValidity, 'lastUid' => $lastUid, 'updatedAt' => gmdate('c')];
        $this->saveState($state);
    }

    /** @return array<string, mixed> */
    private function loadState(): array
    {
        if (!is_file($this->stateFile)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($this->stateFile), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $state */
    private function saveState(array $state): void
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @file_put_contents($this->stateFile, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX);
        @chmod($this->stateFile, 0600);
    }

    private function log(string $message): void
    {
        $line = '[' . gmdate('c') . '] ' . $message;
        if ($this->logToStderr && defined('STDERR')) {
            @fwrite(STDERR, $line . "\n");
        }
        $logFile = trim((string) ($this->config['logFile'] ?? ''));
        if ($logFile !== '') {
            $dir = dirname($logFile);
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            @file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
        }
    }
}
