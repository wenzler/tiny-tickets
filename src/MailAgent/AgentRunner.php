<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use RuntimeException;

/**
 * Outbound + bounce-checking mail agent runtime. CLI configuration supplies
 * API URL/token and one or more mailbox accounts with SMTP/IMAP credentials.
 * Core lease/ack/fail calls are transactional; run one agent per mailbox to
 * avoid unnecessary lease races (and never run the inbound skeleton on the
 * same mailbox folder as bounce checking).
 */
final class AgentRunner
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
            if (!is_array($account)) {
                continue;
            }
            $email = strtolower(trim((string) ($account['email'] ?? '')));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new RuntimeException('Account #' . ($index + 1) . ' has an invalid email address.');
            }
            if (isset($this->accounts[$email])) {
                throw new RuntimeException('Duplicate agent account email: ' . $email);
            }
            $this->accounts[$email] = $account;
        }
        if ($this->accounts === []) {
            throw new RuntimeException('No accounts configured in the mail agent config.');
        }
        $this->api = new ApiClient($config);
        $this->stateFile = $this->resolveStateFile((string) ($config['stateFile'] ?? ''), 'state.json');
        $this->agentName = trim((string) ($config['agentName'] ?? $config['name'] ?? ''));
        if ($this->agentName === '') {
            $this->agentName = gethostname() ?: 'mail-agent';
        }
    }

    public function validate(): void
    {
        foreach ($this->accounts as $email => $account) {
            if (!is_array($account['smtp'] ?? null)) {
                throw new RuntimeException('Account ' . $email . ' needs an smtp configuration block.');
            }
            $smtp = $account['smtp'];
            if (trim((string) ($smtp['host'] ?? '')) === '') {
                throw new RuntimeException('Account ' . $email . ' needs smtp.host.');
            }
        }
    }

    /** @return array<string, mixed> */
    public function runOnce(): array
    {
        $this->validate();
        $result = ['outbound' => 0, 'sent' => 0, 'failed' => 0, 'bounces' => 0, 'matchedBounces' => 0, 'errors' => []];
        try {
            $this->heartbeat();
        } catch (\Throwable $e) {
            $this->log('Heartbeat failed: ' . $e->getMessage());
        }
        try {
            $out = $this->pollOutbound();
            $result = array_merge($result, $out);
        } catch (\Throwable $e) {
            $result['errors'][] = $e->getMessage();
            $this->log('Outbound poll failed: ' . $e->getMessage());
        }
        try {
            $bounces = $this->pollBounces();
            $result['bounces'] = $bounces['processed'];
            $result['matchedBounces'] = $bounces['matched'];
        } catch (\Throwable $e) {
            $result['errors'][] = $e->getMessage();
            $this->log('Bounce poll failed: ' . $e->getMessage());
        }
        return $result;
    }

    public function run(): void
    {
        $interval = max(1, (int) ($this->config['pollInterval'] ?? 30));
        $this->log(sprintf('Starting mail agent "%s" with %d account(s); polling every %ds.', $this->agentName, count($this->accounts), $interval));
        while (true) {
            $started = microtime(true);
            try {
                $this->runOnce();
            } catch (\Throwable $e) {
                $this->log('Poll cycle failed: ' . $e->getMessage());
            }
            $elapsed = microtime(true) - $started;
            $sleep = max(1, (int) ceil($interval - $elapsed));
            sleep($sleep);
        }
    }

    private function heartbeat(): void
    {
        $this->api->heartbeat([
            'agentName' => $this->agentName,
            'version' => '1.0.0',
            'accounts' => array_keys($this->accounts),
        ]);
    }

    /**
     * @return array{outbound:int, sent:int, failed:int}
     */
    private function pollOutbound(): array
    {
        $limit = max(1, min(100, (int) ($this->config['leaseBatch'] ?? 20)));
        $leaseSeconds = max(30, min(3600, (int) ($this->config['leaseSeconds'] ?? 300)));
        $response = $this->api->lease([
            'accountEmails' => array_keys($this->accounts),
            'limit' => $limit,
            'leaseSeconds' => $leaseSeconds,
        ]);
        $messages = is_array($response['messages'] ?? null) ? $response['messages'] : [];
        $stats = ['outbound' => count($messages), 'sent' => 0, 'failed' => 0];

        foreach ($messages as $message) {
            if (!is_array($message)) {
                continue;
            }
            $queueEmail = strtolower(trim((string) ($message['queueEmail'] ?? '')));
            $account = $this->accounts[$queueEmail] ?? null;
            if ($account === null) {
                $this->log('Ignoring leased message for unconfigured account ' . $queueEmail . '.');
                continue;
            }
            $id = (string) ($message['id'] ?? '');
            $leaseToken = (string) ($message['leaseToken'] ?? '');
            if ($id === '' || $leaseToken === '') {
                continue;
            }

            $payload = [
                'direction' => 'outbound',
                'agent' => $this->agentName,
                'account' => ['email' => $queueEmail],
                'message' => $message,
            ];
            $filters = is_array($account['filters'] ?? null) ? $account['filters'] : [];
            if ($filters !== []) {
                $filtered = FilterRunner::run($filters, $payload);
                foreach ($filtered['errors'] as $filterError) {
                    $this->log('Outbound filter: ' . $filterError);
                }
                $payload = $filtered['payload'];
                if ($filtered['action'] === 'drop') {
                    try {
                        $this->api->ack($id, $leaseToken, 'filter-drop');
                        $stats['sent']++;
                        $this->log('Outbound ' . $id . ' dropped by filter.');
                    } catch (\Throwable $e) {
                        $this->log('Ack after filter drop failed: ' . $e->getMessage());
                    }
                    continue;
                }
                if ($filtered['action'] === 'reject') {
                    try {
                        $this->api->fail($id, $leaseToken, 'Rejected by filter: ' . ($filtered['reason'] ?? 'filter'), 'filter');
                        $stats['failed']++;
                        $this->log('Outbound ' . $id . ' rejected by filter.');
                    } catch (\Throwable $e) {
                        $this->log('Fail report after filter reject failed: ' . $e->getMessage());
                    }
                    continue;
                }
            }
            $finalMessage = is_array($payload['message'] ?? null) ? $payload['message'] : $message;
            $fromEmail = $queueEmail;
            $fromName = trim((string) ($account['fromName'] ?? $finalMessage['fromName'] ?? $this->config['fromName'] ?? ''));
            $maxAttempts = max(1, (int) ($this->config['maxAttempts'] ?? $this->config['retries'] ?? 3));
            $retryDelay = max(0, (int) ($this->config['retryDelaySeconds'] ?? 3));
            $lastError = '';
            $delivered = false;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    (new SmtpClient(is_array($account['smtp'] ?? null) ? $account['smtp'] : []))->send($finalMessage, $fromEmail, $fromName);
                    $delivered = true;
                    break;
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                    $this->log(sprintf('SMTP attempt %d/%d for %s failed: %s', $attempt, $maxAttempts, $id, $lastError));
                    if ($attempt < $maxAttempts && $retryDelay > 0) {
                        sleep(min(60, $retryDelay * $attempt));
                    }
                }
            }
            if ($delivered) {
                try {
                    $this->api->ack($id, $leaseToken, 'smtp');
                    $stats['sent']++;
                    $this->log('Delivered ' . $id . ' via ' . $fromEmail . '.');
                } catch (\Throwable $e) {
                    $this->log('Delivered ' . $id . ' but ack failed: ' . $e->getMessage());
                }
            } else {
                $stats['failed']++;
                try {
                    $this->api->fail($id, $leaseToken, $lastError !== '' ? $lastError : 'Delivery failed.', 'smtp');
                    $this->log('Reported failure for ' . $id . ': ' . $lastError);
                } catch (\Throwable $e) {
                    $this->log('Reporting failure for ' . $id . ' failed: ' . $e->getMessage());
                }
            }
        }
        return $stats;
    }

    /**
     * Poll IMAP exclusively for mail-daemon delivery-status notifications and
     * report matching Message-IDs back to core as bounces.
     *
     * @return array{processed:int, matched:int}
     */
    private function pollBounces(): array
    {
        $state = $this->loadState();
        $processed = 0;
        $matched = 0;
        foreach ($this->accounts as $email => $account) {
            $imapConfig = $account['imap'] ?? null;
            if (!is_array($imapConfig) || ($account['checkBounces'] ?? true) === false) {
                continue;
            }
            $folder = (string) ($imapConfig['folder'] ?? 'INBOX');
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
                    $bounce = MessageParser::parseBounce($raw);
                    $processed++;
                    $ids = array_slice($bounce['messageIds'], 0, 30);
                    if ($ids !== []) {
                        foreach ($ids as $messageId) {
                            try {
                                $response = $this->api->bounce($messageId, $bounce['recipient'], $bounce['diagnostic']);
                                if (($response['matched'] ?? false) === true) {
                                    $matched++;
                                    $this->log('Matched bounce for ' . $messageId . ' (' . $bounce['recipient'] . ').');
                                }
                            } catch (\Throwable $e) {
                                $this->log('Bounce report failed: ' . $e->getMessage());
                            }
                        }
                    }
                    if (($imapConfig['markSeen'] ?? true) !== false) {
                        $client->markSeen($uid);
                    }
                    $lastUid = max($lastUid, $uid);
                    $state[$stateKey] = ['uidValidity' => $meta['uidValidity'], 'lastUid' => $lastUid, 'updatedAt' => gmdate('c')];
                    $this->saveState($state);
                }
            } catch (\Throwable $e) {
                $this->log('IMAP bounce check failed for ' . $email . ': ' . $e->getMessage());
            } finally {
                $client->close();
            }
        }
        return ['processed' => $processed, 'matched' => $matched];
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

    private function resolveStateFile(string $configured, string $defaultName): string
    {
        if (trim($configured) !== '') {
            return $configured;
        }
        $base = getenv('XDG_STATE_HOME');
        if (!is_string($base) || $base === '') {
            $home = getenv('HOME');
            $base = (is_string($home) && $home !== '' ? $home : sys_get_temp_dir()) . '/.local/state';
        }
        return rtrim($base, '/') . '/tiny-tickets-mail-agent/' . $defaultName;
    }

    public function log(string $message): void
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
