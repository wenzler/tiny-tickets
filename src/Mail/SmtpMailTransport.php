<?php

declare(strict_types=1);

namespace TinyTickets\Mail;

use TinyTickets\Contracts\MailTransportInterface;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Support\Input;

/**
 * Dependency-free SMTP client supporting implicit TLS (ssl), STARTTLS (tls),
 * unauthenticated relays and AUTH LOGIN. Intended for transactional mailboxes
 * and local relays (e.g. Postfix on 127.0.0.1:25 with encryption "none").
 */
final class SmtpMailTransport implements MailTransportInterface
{
    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    public function send(OutboxMessageDTO $message, array $from): array
    {
        $socket = null;
        try {
            $host = (string) ($this->config['host'] ?? '127.0.0.1');
            $port = (int) ($this->config['port'] ?? 587);
            $encryption = strtolower((string) ($this->config['encryption'] ?? 'tls'));
            $timeout = max(1, (int) ($this->config['timeout'] ?? 10));
            $username = (string) ($this->config['username'] ?? '');
            $password = (string) ($this->config['password'] ?? '');

            if (!Input::isEmail($from['fromEmail']) || !Input::isEmail($message->toEmail)) {
                throw new \RuntimeException('Invalid sender or recipient address.');
            }

            $prefix = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
            $errno = 0;
            $errstr = '';
            $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT);
            if (!is_resource($socket)) {
                throw new \RuntimeException('SMTP connection failed: ' . ($errstr !== '' ? $errstr : 'error ' . $errno));
            }
            stream_set_timeout($socket, $timeout);
            $this->expect($socket, [220], 'greeting');

            $hostname = gethostname() ?: 'localhost';
            $this->command($socket, 'EHLO ' . $hostname, [250]);

            if ($encryption === 'tls') {
                $this->command($socket, 'STARTTLS', [220]);
                $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
                if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                    $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                }
                if (@stream_socket_enable_crypto($socket, true, $method) !== true) {
                    throw new \RuntimeException('Unable to negotiate TLS with the SMTP server.');
                }
                $this->command($socket, 'EHLO ' . $hostname, [250]);
            } elseif ($encryption !== 'ssl' && $encryption !== 'none') {
                throw new \RuntimeException('Unsupported SMTP encryption setting.');
            }

            if ($username !== '') {
                $this->command($socket, 'AUTH LOGIN', [334]);
                $this->command($socket, base64_encode($username), [334]);
                $this->command($socket, base64_encode($password), [235]);
            }

            $this->command($socket, 'MAIL FROM:<' . $from['fromEmail'] . '>', [250]);
            $this->command($socket, 'RCPT TO:<' . $message->toEmail . '>', [250, 251]);
            $this->command($socket, 'DATA', [354]);

            $raw = MimeMessage::compose($message, $from)['raw'];
            $raw = preg_replace('/^\./m', '..', $raw) ?? $raw;
            $this->writeAll($socket, $raw . "\r\n.\r\n");
            $this->expect($socket, [250], 'message body');

            try {
                $this->command($socket, 'QUIT', [221]);
            } catch (\Throwable) {
                // The message was accepted; a failed QUIT is not a delivery failure.
            }
            fclose($socket);

            return ['ok' => true, 'transport' => 'smtp', 'error' => null];
        } catch (\Throwable $e) {
            if (is_resource($socket)) {
                @fclose($socket);
            }
            return ['ok' => false, 'transport' => 'smtp', 'error' => mb_substr($e->getMessage(), 0, 300)];
        }
    }

    /** @param resource $socket */
    private function command($socket, string $command, array $expectedCodes): void
    {
        $this->writeAll($socket, $command . "\r\n");
        $this->expect($socket, $expectedCodes, $command);
    }

    /** @param resource $socket */
    private function writeAll($socket, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            $chunk = @fwrite($socket, substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                throw new \RuntimeException('SMTP write failed.');
            }
            $written += $chunk;
        }
    }

    /** @param resource $socket */
    private function expect($socket, array $expectedCodes, string $context): void
    {
        $response = '';
        $code = 0;
        while (true) {
            $line = @fgets($socket, 515);
            if ($line === false) {
                throw new \RuntimeException('SMTP read timed out or connection closed during ' . $context . '.');
            }
            $response .= $line;
            $code = (int) substr($line, 0, 3);
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        if (!in_array($code, $expectedCodes, true)) {
            // Avoid leaking credentials in an error message.
            $label = str_starts_with(strtoupper($context), 'AUTH') || $context === base64_encode((string) ($this->config['username'] ?? '')) || $context === base64_encode((string) ($this->config['password'] ?? ''))
                ? 'authentication'
                : $context;
            throw new \RuntimeException(sprintf('SMTP %s failed (%d): %s', $label, $code, trim($response)));
        }
    }
}
