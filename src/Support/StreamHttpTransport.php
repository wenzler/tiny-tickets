<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\HttpTransportInterface;

/**
 * Dependency-free PHP stream-wrapper HTTP transport for JSON API calls from
 * standalone app backends/workers. Bounded timeout; returns non-2xx responses
 * as status/body pairs so API clients can translate the JSON error envelope.
 */
final class StreamHttpTransport implements HttpTransportInterface
{
    public function __construct(
        private readonly int $timeoutSeconds = 10,
        private readonly int $maxResponseBytes = 0,
    ) {
    }

    /** @param string[] $headers @return array{status:int,body:string} */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $headerLines = $headers;
        if ($body !== null && !$this->hasHeader($headerLines, 'Content-Length')) {
            $headerLines[] = 'Content-Length: ' . strlen($body);
        }
        $context = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headerLines),
                'content' => $body ?? '',
                'timeout' => max(1, $this->timeoutSeconds),
                'ignore_errors' => true,
                'follow_location' => 0,
                'user_agent' => 'TinyTickets-AppClient/1.0',
            ],
        ]);
        $maxLength = $this->maxResponseBytes > 0 ? $this->maxResponseBytes + 1 : null;
        $responseBody = @file_get_contents($url, false, $context, 0, $maxLength);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        foreach ($responseHeaders as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }
        if ($responseBody === false && $status === 0) {
            $last = error_get_last();
            throw new RuntimeException('Unable to reach the provider API: ' . (string) ($last['message'] ?? 'network error'));
        }
        return ['status' => $status ?: 500, 'body' => (string) ($responseBody === false ? '' : $responseBody)];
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
