<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use RuntimeException;

/**
 * Minimal IMAP4rev1 client over TLS/StartTLS: LOGIN, SELECT, UID SEARCH,
 * UID FETCH (BODY.PEEK[]) and UID STORE. Enough for DSN/bounce checks and the
 * optional skeleton inbound agent without the PHP imap extension.
 */
final class ImapClient
{
    /** @var resource|null */
    private $socket = null;
    private string $tagPrefix = 'T';
    private int $tagCounter = 0;

    /** @param array<string, mixed> $config */
    public function __construct(private readonly array $config)
    {
    }

    public function connect(): void
    {
        $host = trim((string) ($this->config['host'] ?? ''));
        $port = (int) ($this->config['port'] ?? (($this->config['encryption'] ?? 'ssl') === 'ssl' ? 993 : 143));
        $encryption = strtolower((string) ($this->config['encryption'] ?? 'ssl'));
        $timeout = max(1, (int) ($this->config['timeout'] ?? 10));
        $tlsVerify = (bool) ($this->config['tlsVerify'] ?? true);
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new RuntimeException('IMAP host/port is not configured.');
        }
        if (!in_array($encryption, ['ssl', 'starttls', 'none'], true)) {
            throw new RuntimeException('Unsupported IMAP encryption setting.');
        }
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $tlsVerify,
            'verify_peer_name' => $tlsVerify,
            'allow_self_signed' => !$tlsVerify,
        ]]);
        $prefix = $encryption === 'ssl' ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($prefix . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException('IMAP connection failed: ' . ($errstr !== '' ? $errstr : 'error ' . $errno));
        }
        stream_set_timeout($socket, $timeout);
        $this->socket = $socket;
        $this->readLine($socket); // greeting
        if ($encryption === 'starttls') {
            $this->command('STARTTLS');
            $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (@stream_socket_enable_crypto($socket, true, $method) !== true) {
                throw new RuntimeException('Unable to negotiate TLS with the IMAP server.');
            }
        }
        $username = (string) ($this->config['username'] ?? '');
        $password = (string) ($this->config['password'] ?? '');
        $this->command('LOGIN ' . self::quote($username) . ' ' . self::quote($password));
    }

    /**
     * @return array{uidValidity:int, uidNext:int}
     */
    public function select(string $folder = 'INBOX'): array
    {
        $response = $this->command('SELECT ' . self::quote($folder));
        $text = implode("\n", $response['lines']);
        $uidValidity = preg_match('/\[UIDVALIDITY (\d+)\]/i', $text, $m) === 1 ? (int) $m[1] : 0;
        $uidNext = preg_match('/\[UIDNEXT (\d+)\]/i', $text, $m) === 1 ? (int) $m[1] : 0;
        return ['uidValidity' => $uidValidity, 'uidNext' => $uidNext];
    }

    /** @return int[] */
    public function uidSearch(string $criteria = 'UNSEEN'): array
    {
        $response = $this->command('UID SEARCH ' . $criteria);
        $uids = [];
        foreach ($response['lines'] as $line) {
            if (preg_match('/^\* SEARCH\b(.*)$/i', $line, $m) === 1) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $token) {
                    if ($token !== '' && ctype_digit($token)) {
                        $uids[] = (int) $token;
                    }
                }
            }
        }
        sort($uids);
        return array_values(array_unique($uids));
    }

    public function fetchRaw(int $uid): string
    {
        $response = $this->command('UID FETCH ' . $uid . ' (BODY.PEEK[])');
        if ($response['literals'] === []) {
            throw new RuntimeException('IMAP FETCH returned no message body for UID ' . $uid . '.');
        }
        return $response['literals'][0];
    }

    public function markSeen(int $uid): void
    {
        $this->command('UID STORE ' . $uid . ' +FLAGS (\\Seen)');
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            try {
                $this->command('LOGOUT');
            } catch (\Throwable) {
                // Ignore logout errors on close.
            }
            @fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** @return array{lines:string[], literals:string[], status:string} */
    private function command(string $command): array
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('IMAP client is not connected.');
        }
        $tag = $this->tagPrefix . (++$this->tagCounter);
        $this->writeAll($this->socket, $tag . ' ' . $command . "\r\n");
        $result = $this->readResponse($this->socket, $tag);
        if (preg_match('/^' . preg_quote($tag, '/') . '\s+OK\b/i', $result['status']) !== 1) {
            $message = $result['status'] !== '' ? $result['status'] : 'command failed';
            throw new RuntimeException('IMAP command failed: ' . $message);
        }
        return $result;
    }

    /**
     * @param resource $socket
     * @return array{lines:string[], literals:string[], status:string}
     */
    private function readResponse($socket, string $tag): array
    {
        $lines = [];
        $literals = [];
        $status = '';
        while (true) {
            $line = $this->readLine($socket);
            $trim = rtrim($line, "\r\n");
            if (preg_match('/\{(\d+)\}$/', $trim, $m) === 1) {
                $length = (int) $m[1];
                $literals[] = $this->readBytes($socket, $length);
                $lines[] = $trim . '<literal>';
                $after = $this->readLine($socket);
                $afterTrim = rtrim($after, "\r\n");
                $lines[] = $afterTrim;
                if (str_starts_with($afterTrim, $tag . ' ')) {
                    $status = $afterTrim;
                    break;
                }
                continue;
            }
            $lines[] = $trim;
            if (str_starts_with($trim, $tag . ' ')) {
                $status = $trim;
                break;
            }
        }
        return ['lines' => $lines, 'literals' => $literals, 'status' => $status];
    }

    /** @param resource $socket */
    private function readLine($socket): string
    {
        $line = @fgets($socket, 8192);
        if ($line === false) {
            $meta = stream_get_meta_data($socket);
            throw new RuntimeException(!empty($meta['timed_out']) ? 'IMAP read timed out.' : 'IMAP connection closed unexpectedly.');
        }
        return $line;
    }

    /** @param resource $socket */
    private function readBytes($socket, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = @fread($socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('IMAP read failed while reading a message body.');
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /** @param resource $socket */
    private function writeAll($socket, string $data): void
    {
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            $chunk = @fwrite($socket, substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('IMAP write failed.');
            }
            $written += $chunk;
        }
    }

    private static function quote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }
}
