<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\HttpTransportInterface;

/**
 * Dependency-free PHP stream-wrapper HTTP transport for JSON API calls from
 * standalone app backends/workers. Enforces outbound URL/SSRF policy, TLS
 * verification (configurable only explicitly), disabled redirects, bounded
 * timeout and bounded response size.
 */
final class StreamHttpTransport implements HttpTransportInterface
{
    /** @var array<string,mixed> */
    private readonly array $options;

    /** @param array<string,mixed> $options */
    public function __construct(
        private readonly int $timeoutSeconds = 10,
        private readonly int $maxResponseBytes = 0,
        array $options = [],
    ) {
        $defaults = [
            'timeoutSeconds' => max(1, $timeoutSeconds),
            'maxResponseBytes' => $maxResponseBytes > 0 ? $maxResponseBytes : 1_048_576,
        ];
        $this->options = ProviderHttpPolicy::normaliseOptions(array_replace($defaults, $options));
    }

    /** @param string[] $headers @return array{status:int,body:string} */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        ProviderHttpPolicy::assertUrlAllowed($url, $this->options);
        $headerLines = $headers;
        if ($body !== null && !$this->hasHeader($headerLines, 'Content-Length')) {
            $headerLines[] = 'Content-Length: ' . strlen($body);
        }
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $verified = (bool) $this->options['verifyTls'];
        $ssl = [
            'verify_peer' => $verified,
            'verify_peer_name' => $verified,
            'allow_self_signed' => false,
            'peer_name' => $host,
        ];
        if (($this->options['caFile'] ?? '') !== '') {
            $ssl['cafile'] = (string) $this->options['caFile'];
        }
        if (($this->options['clientCertPath'] ?? '') !== '') {
            $ssl['local_cert'] = (string) $this->options['clientCertPath'];
        }
        if (($this->options['clientKeyPath'] ?? '') !== '') {
            $ssl['local_pk'] = (string) $this->options['clientKeyPath'];
        }
        $context = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", $headerLines),
                'content' => $body ?? '',
                'timeout' => (int) $this->options['timeoutSeconds'],
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'user_agent' => 'TinyTickets-AppClient/1.0',
            ],
            'ssl' => $ssl,
        ]);
        $maxBytes = (int) $this->options['maxResponseBytes'];
        $maxLength = $maxBytes + 1;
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
            throw new RuntimeException('provider_transport_error: ' . (string) ($last['message'] ?? 'network error'));
        }
        $responseBody = (string) ($responseBody === false ? '' : $responseBody);
        if (strlen($responseBody) > $maxBytes) {
            throw new RuntimeException('provider_response_too_large: response exceeded ' . $maxBytes . ' bytes');
        }
        if ($status >= 300 && $status < 400) {
            throw new RuntimeException('provider_redirect_blocked: redirects are disabled');
        }
        return ['status' => $status ?: 500, 'body' => $responseBody];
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
