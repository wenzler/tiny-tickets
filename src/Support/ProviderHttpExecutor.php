<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Core\HttpException;

/**
 * Bounded remote provider request executor shared by HTTP app clients.
 * Enforces URL/SSRF policy, TLS verification options, no redirects, response
 * size limits, correlation/idempotency headers and bounded retry/backoff for
 * idempotent operations with structured error mapping.
 */
final class ProviderHttpExecutor
{
    /**
     * @param string[] $headers
     * @param array<string,mixed> $options
     * @return array{status:int,body:string,correlationId:string}
     */
    public static function request(
        HttpTransportInterface $transport,
        string $method,
        string $url,
        array $headers = [],
        ?string $body = null,
        array $options = [],
    ): array {
        $options = ProviderHttpPolicy::normaliseOptions($options);
        $method = strtoupper(trim($method));
        try {
            ProviderHttpPolicy::assertUrlAllowed($url, $options);
        } catch (\Throwable $e) {
            throw self::policyException($e);
        }
        $correlationId = is_string($options['correlationId'] ?? null) && trim((string) $options['correlationId']) !== ''
            ? trim((string) $options['correlationId'])
            : 'corr_' . bin2hex(random_bytes(8));
        $headers = self::withHeader($headers, 'X-Correlation-Id', $correlationId);
        $idempotencyKey = is_string($options['idempotencyKey'] ?? null) && trim((string) $options['idempotencyKey']) !== ''
            ? trim((string) $options['idempotencyKey'])
            : null;
        if ($idempotencyKey !== null) {
            $headers = self::withHeader($headers, 'X-Idempotency-Key', $idempotencyKey);
        }
        $idempotent = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) || (bool) $options['idempotent'] || $idempotencyKey !== null;
        $maxRetries = $idempotent ? (int) $options['maxRetries'] : 0;
        $retryableStatuses = [429, 502, 503, 504];
        $lastError = null;
        $lastStatus = 0;
        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                $response = $transport->request($method, $url, $headers, $body);
            } catch (\Throwable $e) {
                $lastError = $e;
                if ($attempt < $maxRetries) {
                    self::sleepBeforeRetry($options, $attempt);
                    continue;
                }
                throw new HttpException(502, 'provider_transport_error', 'The remote provider could not be reached.', [
                    'correlationId' => $correlationId,
                    'attempts' => $attempt + 1,
                ]);
            }
            $status = (int) ($response['status'] ?? 0);
            $responseBody = (string) ($response['body'] ?? '');
            $lastStatus = $status;
            if ($status >= 300 && $status < 400) {
                throw new HttpException(502, 'provider_redirect_blocked', 'Remote provider redirects are not allowed.', [
                    'correlationId' => $correlationId,
                    'status' => $status,
                ]);
            }
            if (strlen($responseBody) > (int) $options['maxResponseBytes']) {
                throw new HttpException(502, 'provider_response_too_large', 'The remote provider response exceeded the configured size limit.', [
                    'correlationId' => $correlationId,
                    'maxResponseBytes' => (int) $options['maxResponseBytes'],
                ]);
            }
            if (in_array($status, $retryableStatuses, true) && $attempt < $maxRetries) {
                self::sleepBeforeRetry($options, $attempt);
                continue;
            }
            return ['status' => $status, 'body' => $responseBody, 'correlationId' => $correlationId];
        }
        throw new HttpException(502, 'provider_transport_error', 'The remote provider request failed.', [
            'correlationId' => $correlationId,
            'status' => $lastStatus,
            'attempts' => $maxRetries + 1,
        ]);
    }

    /** @param array<string,mixed> $options */
    private static function sleepBeforeRetry(array $options, int $attempt): void
    {
        $delayMs = min(5000, (int) $options['retryBackoffMs'] * (2 ** $attempt));
        if ($delayMs <= 0) {
            return;
        }
        $sleeper = $options['sleeper'] ?? null;
        if (is_callable($sleeper)) {
            $sleeper($delayMs);
            return;
        }
        usleep($delayMs * 1000);
    }

    /** @param string[] $headers @return string[] */
    public static function withHeader(array $headers, string $name, string $value): array
    {
        foreach ($headers as $index => $header) {
            if (stripos((string) $header, $name . ':') === 0) {
                $headers[$index] = $name . ': ' . $value;
                return $headers;
            }
        }
        $headers[] = $name . ': ' . $value;
        return $headers;
    }

    private static function policyException(\Throwable $e): HttpException
    {
        $message = $e->getMessage();
        $code = 'provider_url_blocked';
        if (str_contains($message, 'provider_host_not_allowed')) {
            $code = 'provider_host_not_allowed';
        } elseif (str_contains($message, 'HTTPS')) {
            $code = 'provider_https_required';
        } elseif (str_contains($message, 'private-network') || str_contains($message, 'private, loopback')) {
            $code = 'provider_ssrf_blocked';
        }
        return new HttpException(502, $code, 'The remote provider endpoint is not allowed by outbound security policy.', [
            'reason' => str_contains($message, 'provider_url_blocked: ') ? substr($message, strlen('provider_url_blocked: ')) : $message,
        ]);
    }
}
