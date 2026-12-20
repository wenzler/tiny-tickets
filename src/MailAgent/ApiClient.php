<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use RuntimeException;

/**
 * Tiny REST client for the core message-gateway API. Uses PHP streams so the
 * agent only needs openssl for HTTPS. Authenticates with a Bearer API token.
 */
final class ApiClient
{
    private string $baseUrl;
    private string $token;
    private int $timeout;
    private string $mailPrefix = '/agent/mail';

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $token = trim((string) ($config['token'] ?? getenv('TINY_TICKETS_TOKEN') ?: ''));
        if ($token === '') {
            throw new RuntimeException('No API token configured (config.token or TINY_TICKETS_TOKEN).');
        }
        $apiUrl = trim((string) ($config['apiUrl'] ?? ''));
        if ($apiUrl === '') {
            $baseUrl = rtrim(trim((string) ($config['baseUrl'] ?? getenv('TINY_TICKETS_URL') ?: '')), '/');
            if ($baseUrl === '') {
                throw new RuntimeException('No apiUrl/baseUrl configured.');
            }
            $basePath = '/' . trim((string) ($config['basePath'] ?? ''), '/');
            if ($basePath === '/') {
                $basePath = '';
            }
            $apiUrl = $baseUrl . $basePath . '/api';
        }
        $this->baseUrl = rtrim($apiUrl, '/');
        $this->token = $token;
        $this->timeout = max(5, (int) ($config['timeout'] ?? 20));
        $profile = strtolower(trim((string) ($config['mailProfile'] ?? $config['profile'] ?? '')));
        if ($profile === 'sale_sail' || $profile === 'sale-sail' || !empty($config['saleSailMail'])) {
            $this->mailPrefix = '/sale-sail/agent/mail';
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function queues(): array
    {
        $data = $this->request('GET', $this->mailPrefix . '/queues');
        return is_array($data['queues'] ?? null) ? $data['queues'] : [];
    }

    /** @return array<string, mixed> */
    public function lease(array $body): array
    {
        return $this->request('POST', $this->mailPrefix . '/lease', $body);
    }

    /** @return array<string, mixed> */
    public function ack(string $id, string $leaseToken, string $transport = 'smtp'): array
    {
        return $this->request('POST', $this->mailPrefix . '/messages/' . rawurlencode($id) . '/ack', [
            'leaseToken' => $leaseToken,
            'transport' => $transport,
        ]);
    }

    /** @return array<string, mixed> */
    public function fail(string $id, string $leaseToken, string $error, string $transport = 'smtp'): array
    {
        return $this->request('POST', $this->mailPrefix . '/messages/' . rawurlencode($id) . '/fail', [
            'leaseToken' => $leaseToken,
            'transport' => $transport,
            'error' => mb_substr($error, 0, 280),
        ]);
    }

    /** @return array<string, mixed> */
    public function bounce(string $messageId, string $recipient = '', string $diagnostic = ''): array
    {
        return $this->request('POST', $this->mailPrefix . '/bounce', [
            'messageId' => $messageId,
            'recipient' => $recipient,
            'diagnostic' => mb_substr($diagnostic, 0, 280),
        ]);
    }

    /** @return array<string, mixed> */
    public function heartbeat(array $body): array
    {
        return $this->request('POST', $this->mailPrefix . '/heartbeat', $body);
    }

    /** @return array<string, mixed> */
    public function inbound(array $body): array
    {
        return $this->request('POST', '/agent/mail/inbound', $body);
    }

    /** @return array<string, mixed> */
    public function saleSailInboundPolicy(): array
    {
        return $this->request('GET', '/sale-sail/inbound-policy');
    }

    /**
     * Forward an inbound email to the Sale Sail CRM app. The token must hold
     * the message-gateway role and the Sale Sail inbound permission (or
     * core:mail.agent).
     *
     * @return array<string, mixed>
     */
    public function saleSailInbound(array $body): array
    {
        return $this->request('POST', '/sale-sail/inbound', $body);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, ?array $body = null): array
    {
        $url = $this->baseUrl . $path;
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
            'User-Agent: TinyTickets-MailAgent/1.0',
        ];
        $content = null;
        if ($body !== null) {
            $content = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }
        $http = [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'timeout' => $this->timeout,
        ];
        if ($content !== null) {
            $http['content'] = $content;
        }
        $context = stream_context_create([
            'http' => $http,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $response = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        if ($response === false && $status === 0) {
            throw new RuntimeException('Unable to reach Tiny Tickets API at ' . $url . '.');
        }
        $decoded = json_decode((string) $response, true);
        if ($status >= 400 || !is_array($decoded)) {
            $message = is_array($decoded) && isset($decoded['error']['message']) ? (string) $decoded['error']['message'] : 'API request failed (HTTP ' . $status . ').';
            throw new RuntimeException($message . ' [HTTP ' . $status . ']');
        }
        return is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
    }
}
