<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use RuntimeException;

/**
 * Dependency-free SMTP submission client with implicit TLS, STARTTLS and
 * SASL PLAIN/LOGIN authentication. Lives entirely inside the agent process.
 */
final class SmtpClient
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    /** @param array<string, mixed> $message */
    public function send(array $message, string $fromEmail, string $fromName = ''): void
    {
        $host = trim((string) ($this->config['host'] ?? ''));
        $port = (int) ($this->config['port'] ?? 587);
        $encryption = strtolower((string) ($this->config['encryption'] ?? 'tls'));
        $timeout = max(1, (int) ($this->config['timeout'] ?? 10));
        $username = (string) ($this->config['username'] ?? '');
        $password = (string) ($this->config['password'] ?? '');
        $tlsVerify = (bool) ($this->config['tlsVerify'] ?? true);
        $recipients = [];
        foreach ([$message['toEmails'] ?? [], $message['ccEmails'] ?? [], [$message['toEmail'] ?? '']] as $group) {
            foreach ((is_array($group) ? $group : [$group]) as $candidate) {
                $candidate = strtolower(trim((string) $candidate));
                if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_EMAIL) !== false) {
                    $recipients[] = $candidate;
                }
            }
        }
        $recipients = array_values(array_unique($recipients));
        $toEmail = (string) ($message['toEmail'] ?? ($recipients[0] ?? ''));

        if ($host === '' || $port < 1 || $port > 65535) {
            throw new RuntimeException('SMTP host/port is not configured.');
        }
        if (filter_var($fromEmail, FILTER_VALIDATE_EMAIL) === false || $recipients === []) {
            throw new RuntimeException('Invalid sender or recipient address.');
        }
        if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) {
            throw new RuntimeException('Unsupported SMTP encryption setting.');
        }

        $ssl = ['verify_peer' => $tlsVerify, 'verify_peer_name' => $tlsVerify, 'allow_self_signed' => !$tlsVerify];
        $context = stream_context_create(['ssl' => $ssl]);
        $prefix = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException('SMTP connection failed: ' . ($errstr !== '' ? $errstr : 'error ' . $errno));
        }
        stream_set_timeout($socket, $timeout);
        try {
            $this->expect($socket, [220], 'greeting');
            $hostname = gethostname() ?: 'localhost';
            $ehlo = $this->command($socket, 'EHLO ' . $hostname, [250]);
            if ($encryption === 'tls') {
                $this->command($socket, 'STARTTLS', [220]);
                $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (@stream_socket_enable_crypto($socket, true, $method) !== true) {
                    throw new RuntimeException('Unable to negotiate TLS with the SMTP server.');
                }
                $ehlo = $this->command($socket, 'EHLO ' . $hostname, [250]);
            }

            if ($username !== '') {
                $authModes = [];
                if (preg_match('/^250[ -]AUTH[ =](.*)$/im', $ehlo, $m) === 1) {
                    $authModes = preg_split('/\s+/', trim($m[1])) ?: [];
                }
                if (in_array('PLAIN', $authModes, true) || $authModes === []) {
                    // Prefer PLAIN when advertised; fall back to LOGIN if the server rejects it.
                    try {
                        $this->command($socket, 'AUTH PLAIN ' . base64_encode("\0" . $username . "\0" . $password), [235]);
                    } catch (\Throwable $plainError) {
                        if (!in_array('LOGIN', $authModes, true)) {
                            throw $plainError;
                        }
                        $this->authLogin($socket, $username, $password);
                    }
                } else {
                    $this->authLogin($socket, $username, $password);
                }
            }

            $this->command($socket, 'MAIL FROM:<' . $fromEmail . '>', [250]);
            foreach ($recipients as $recipient) {
                $this->command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251]);
            }
            $this->command($socket, 'DATA', [354]);
            $raw = MimeBuilder::build($message, ['fromEmail' => $fromEmail, 'fromName' => $fromName]);
            $raw = preg_replace('/^\./m', '..', $raw) ?? $raw;
            $this->writeAll($socket, $raw . "\r\n.\r\n");
            $this->expect($socket, [250], 'message body');
            try {
                $this->command($socket, 'QUIT', [221]);
            } catch (\Throwable) {
                // Accepted message; failed QUIT is not a delivery failure.
            }
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    /** @param resource $socket */
    private function authLogin($socket, string $username, string $password): void
    {
        $this->command($socket, 'AUTH LOGIN', [334]);
        $this->command($socket, base64_encode($username), [334]);
        $this->command($socket, base64_encode($password), [235]);
    }

    /** @param resource $socket */
    private function command($socket, string $command, array $expectedCodes): string
    {
        $this->writeAll($socket, $command . "\r\n");
        return $this->expect($socket, $expectedCodes, str_starts_with(strtoupper($command), 'AUTH ') || $command === base64_encode('') ? 'authentication' : $command);
    }

    /** @param resource $socket */
    private function writeAll($socket, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $chunk = @fwrite($socket, substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('SMTP write failed.');
            }
            $written += $chunk;
        }
    }

    /**
     * @param resource $socket
     * @return string
     */
    private function expect($socket, array $expectedCodes, string $context): string
    {
        $response = '';
        $code = 0;
        while (true) {
            $line = @fgets($socket, 515);
            if ($line === false) {
                throw new RuntimeException('SMTP read timed out or connection closed during ' . $context . '.');
            }
            $response .= $line;
            $code = (int) substr($line, 0, 3);
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if (!in_array($code, $expectedCodes, true)) {
            $label = str_starts_with(strtoupper($context), 'AUTH') ? 'authentication' : $context;
            throw new RuntimeException(sprintf('SMTP %s failed (%d): %s', $label, $code, trim(substr($response, 0, 300))));
        }
        return $response;
    }
}
