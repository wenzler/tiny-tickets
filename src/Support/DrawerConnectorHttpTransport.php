<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\HttpTransportInterface;

/**
 * Dependency-free bounded HTTP transport for Doc Drawer external connectors.
 * No redirects, TLS verification on, response body capped, explicit timeout.
 */
final class DrawerConnectorHttpTransport implements HttpTransportInterface
{
    public function __construct(
        private readonly int $timeoutSeconds = 5,
        private readonly int $maxResponseBytes = 262144,
    ) {
    }

    /** @param string[] $headers @return array{status:int,body:string} */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $lines = $headers;
        if ($body !== null && !$this->hasHeader($lines, 'Content-Length')) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }
        $context = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $lines),
                'content' => $body ?? '',
                'timeout' => max(1, $this->timeoutSeconds),
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'user_agent' => 'TinyTickets-DocDrawerConnector/1.0',
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
                'peer_name' => (string) (parse_url($url, PHP_URL_HOST) ?? ''),
            ],
        ]);
        $handle = @fopen($url, 'rb', false, $context);
        if ($handle === false) {
            throw new RuntimeException('network_error');
        }
        $meta = stream_get_meta_data($handle);
        $wrapper = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
        $status = 0;
        foreach ($wrapper as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }
        $bodyOut = stream_get_contents($handle, $this->maxResponseBytes + 1);
        fclose($handle);
        if (!is_string($bodyOut)) {
            throw new RuntimeException('network_error');
        }
        if (strlen($bodyOut) > $this->maxResponseBytes) {
            throw new RuntimeException('response_too_large');
        }
        if ($status === 0) {
            throw new RuntimeException('network_error');
        }
        return ['status' => $status, 'body' => $bodyOut];
    }

    /** @param string[] $headers */
    private function hasHeader(array $headers, string $name): bool
    {
        foreach ($headers as $header) {
            if (stripos($header, $name . ':') === 0) {
                return true;
            }
        }
        return false;
    }
}
