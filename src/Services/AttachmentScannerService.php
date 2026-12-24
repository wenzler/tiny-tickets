<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Support\ItsmConfig;

/**
 * Optional local malware scanner hook (for example ClamAV) for attachments.
 * Commands are executed without a shell, with a hard timeout and fail-closed
 * default. Core never installs or downloads scanner binaries.
 */
final class AttachmentScannerService
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly ?array $override = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function scannerConfig(): array
    {
        $cfg = $this->config->get('attachments', []);
        $scanner = is_array($cfg) && is_array($cfg['scanner'] ?? null) ? $cfg['scanner'] : [];
        $defaults = ['enabled' => false, 'command' => '', 'args' => ['{file}'], 'timeoutSeconds' => 10, 'failClosed' => true];
        return array_replace($defaults, $scanner, is_array($this->override) ? $this->override : []);
    }

    /** @return array{status:string,ok:bool,message:string} */
    public function scan(string $bytes, string $filename = 'attachment'): array
    {
        $cfg = $this->scannerConfig();
        if (empty($cfg['enabled'])) {
            return ['status' => 'skipped', 'ok' => true, 'message' => 'Attachment scanner is disabled.'];
        }
        $command = trim((string) ($cfg['command'] ?? ''));
        $failClosed = (bool) ($cfg['failClosed'] ?? true);
        if ($command === '') {
            return $this->failure('error', 'Attachment scanner is enabled but no command is configured.', $failClosed);
        }
        $tmp = @tempnam(sys_get_temp_dir(), 'tt-scan-');
        if ($tmp === false) {
            return $this->failure('error', 'Unable to create a temporary scan file.', $failClosed);
        }
        @chmod($tmp, 0600);
        if (@file_put_contents($tmp, $bytes) === false) {
            @unlink($tmp);
            return $this->failure('error', 'Unable to write a temporary scan file.', $failClosed);
        }
        $args = is_array($cfg['args'] ?? null) ? array_values(array_map('strval', $cfg['args'])) : ['{file}'];
        $replaced = false;
        foreach ($args as $index => $arg) {
            if (str_contains($arg, '{file}')) {
                $args[$index] = str_replace('{file}', $tmp, $arg);
                $replaced = true;
            }
        }
        if (!$replaced) {
            $args[] = $tmp;
        }
        $cmd = array_merge([$command], $args);
        $timeout = max(1, min(120, (int) ($cfg['timeoutSeconds'] ?? 10)));
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $proc = @proc_open($cmd, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            @unlink($tmp);
            return $this->failure('error', 'Unable to start the attachment scanner.', $failClosed);
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $error = '';
        $timedOut = false;
        $started = microtime(true);
        $exit = null;
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            $error .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                break;
            }
            if (microtime(true) - $started > $timeout) {
                $timedOut = true;
                @proc_terminate($proc, 9);
                break;
            }
            usleep(20000);
        }
        $output .= (string) stream_get_contents($pipes[1]);
        $error .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($proc);
        if ($exit === null || $exit < 0) {
            $exit = $closed;
        }
        @unlink($tmp);
        if ($timedOut) {
            return $this->failure('error', 'Attachment scanner timed out after ' . $timeout . ' seconds.', $failClosed);
        }
        $summary = trim(preg_replace('/\s+/', ' ', $output . ' ' . $error) ?? '');
        if (strlen($summary) > 300) {
            $summary = substr($summary, 0, 300);
        }
        if ($exit === 0) {
            return ['status' => 'clean', 'ok' => true, 'message' => $summary !== '' ? $summary : 'Clean'];
        }
        if ($exit === 1 && preg_match('/FOUND|infected|malware|virus/i', $summary) === 1) {
            return $this->failure('infected', 'Attachment was rejected by the malware scanner' . ($summary !== '' ? ': ' . $summary : '.'), true);
        }
        return $this->failure('error', 'Attachment scanner failed' . ($summary !== '' ? ': ' . $summary : ' with exit code ' . $exit . '.'), $failClosed);
    }

    /** @return array{status:string,ok:bool,message:string} */
    private function failure(string $status, string $message, bool $failClosed): array
    {
        if ($failClosed) {
            $code = $status === 'infected' ? 'attachment_infected' : 'attachment_scan_failed';
            throw new HttpException(422, $code, $message);
        }
        return ['status' => $status, 'ok' => false, 'message' => $message];
    }
}
