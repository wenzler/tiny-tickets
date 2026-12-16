<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use RuntimeException;

/**
 * Pluggable per-account filter hook ("milter" style). Filters are external
 * commands receiving a JSON envelope on stdin and returning a JSON decision on
 * stdout:
 *
 *   {"action":"accept"|"drop"|"reject", "reason":"...", "message":{...}}
 *
 * `message` may replace the message object for the next filter/delivery.
 * Commands can be written in any language. On timeout/crash the configured
 * onError action (accept by default, or reject) is used.
 */
final class FilterRunner
{
    /**
     * @param array<int, array<string, mixed>> $filters
     * @param array<string, mixed> $payload
     * @return array{action:string, reason:?string, payload:array<string, mixed>, errors:string[]}
     */
    public static function run(array $filters, array $payload): array
    {
        $errors = [];
        $current = $payload;
        foreach ($filters as $filter) {
            if (!is_array($filter) || empty($filter['command'])) {
                continue;
            }
            $command = $filter['command'];
            if (is_array($command)) {
                $parts = [];
                foreach ($command as $part) {
                    $parts[] = escapeshellarg((string) $part);
                }
                $commandLine = implode(' ', $parts);
            } else {
                $commandLine = (string) $command;
            }
            $args = is_array($filter['args'] ?? null) ? $filter['args'] : [];
            foreach ($args as $arg) {
                $commandLine .= ' ' . escapeshellarg((string) $arg);
            }
            $timeout = max(1, (int) ($filter['timeout'] ?? 5));
            $onError = strtolower((string) ($filter['onError'] ?? 'accept')) === 'reject' ? 'reject' : 'accept';
            $env = is_array($filter['env'] ?? null) ? $filter['env'] : [];
            $result = self::execute($commandLine, $current, $timeout, $env);
            if ($result['error'] !== null) {
                $errors[] = $result['error'];
                if ($onError === 'reject') {
                    return ['action' => 'reject', 'reason' => 'filter_error', 'payload' => $current, 'errors' => $errors];
                }
                continue;
            }
            $decoded = $result['json'];
            if (!is_array($decoded)) {
                $errors[] = 'Filter returned invalid JSON.';
                if ($onError === 'reject') {
                    return ['action' => 'reject', 'reason' => 'invalid_filter_response', 'payload' => $current, 'errors' => $errors];
                }
                continue;
            }
            $action = strtolower((string) ($decoded['action'] ?? 'accept'));
            if (!in_array($action, ['accept', 'drop', 'reject'], true)) {
                $action = 'accept';
            }
            if (isset($decoded['message']) && is_array($decoded['message'])) {
                $current['message'] = $decoded['message'];
            }
            if ($action !== 'accept') {
                return [
                    'action' => $action,
                    'reason' => isset($decoded['reason']) ? mb_substr((string) $decoded['reason'], 0, 300) : null,
                    'payload' => $current,
                    'errors' => $errors,
                ];
            }
        }
        return ['action' => 'accept', 'reason' => null, 'payload' => $current, 'errors' => $errors];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $env
     * @return array{json:?array, error:?string}
     */
    private static function execute(string $commandLine, array $payload, int $timeout, array $env): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $environment = null;
        if ($env !== []) {
            $environment = array_merge(getenv() ?: [], $env);
        }
        $process = @proc_open($commandLine, $descriptors, $pipes, null, $environment);
        if (!is_resource($process)) {
            return ['json' => null, 'error' => 'Unable to start filter command.'];
        }
        $stdin = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        fwrite($pipes[0], ($stdin === false ? '{}' : $stdin) . "\n");
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $start = microtime(true);
        $timedOut = false;
        while (true) {
            $status = proc_get_status($process);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) - $start > $timeout) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
            usleep(20_000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($timedOut) {
            return ['json' => null, 'error' => 'Filter timed out after ' . $timeout . 's.'];
        }
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded)) {
            return ['json' => null, 'error' => 'Filter exited with code ' . $exit . ' and returned invalid JSON.'];
        }
        return ['json' => $decoded, 'error' => null];
    }
}
