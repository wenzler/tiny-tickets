<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

/**
 * Small RFC 5322/MIME parser helpers for the skeleton inbound agent and DSN
 * bounce handling. Not a full MIME library: it extracts headers, sender email,
 * a rough text body and delivery-status hints.
 */
final class MessageParser
{
    /**
     * @return array{headers:array<string,string>, body:string, raw:string}
     */
    public static function parse(string $raw): array
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $parts = preg_split("/\n\n/", $raw, 2) ?: [$raw, ''];
        $headerBlock = $parts[0] ?? '';
        $body = $parts[1] ?? '';
        $headers = [];
        $last = null;
        foreach (explode("\n", $headerBlock) as $line) {
            if ($line === '') {
                continue;
            }
            if (($line[0] === ' ' || $line[0] === "\t") && $last !== null) {
                $headers[$last] .= ' ' . trim($line);
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if (function_exists('iconv_mime_decode')) {
                $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
                if (is_string($decoded) && $decoded !== '') {
                    $value = $decoded;
                }
            }
            $headers[$name] = $value;
            $last = $name;
        }
        return ['headers' => $headers, 'body' => $body, 'raw' => $raw];
    }

    public static function emailFromHeader(string $header): string
    {
        if (preg_match('/<([^<>\s]+@[^<>\s]+)>/', $header, $m) === 1) {
            return strtolower(trim($m[1]));
        }
        if (preg_match('/([^\s<>",]+@[^\s<>",]+)/', $header, $m) === 1) {
            return strtolower(trim($m[1]));
        }
        return '';
    }

    public static function textBody(string $raw): string
    {
        $parsed = self::parse($raw);
        $body = $parsed['body'];
        $contentType = strtolower($parsed['headers']['content-type'] ?? '');
        if (str_contains($contentType, 'multipart/')) {
            // Extract the first text/plain part when possible.
            if (preg_match('/Content-Type:\s*text\/plain[^\n]*\n(?:[^\n]+\n)*?\n(.*?)(?=\n--|\z)/is', "\n" . $body, $m) === 1) {
                $part = trim($m[1]);
                $encoding = preg_match('/Content-Transfer-Encoding:\s*([a-z0-9-]+)/i', $m[0], $e) === 1 ? strtolower($e[1]) : '';
                if ($encoding === 'base64') {
                    $decoded = base64_decode(preg_replace('/\s+/', '', $part) ?? '', true);
                    return $decoded !== false ? trim($decoded) : $part;
                }
                if ($encoding === 'quoted-printable') {
                    return trim(quoted_printable_decode($part));
                }
                return $part;
            }
            return trim(strip_tags($body));
        }
        $text = trim($body);
        if (($parsed['headers']['content-transfer-encoding'] ?? '') === 'base64') {
            $decoded = base64_decode(preg_replace('/\s+/', '', $text) ?? '', true);
            if ($decoded !== false) {
                $text = $decoded;
            }
        }
        if (str_contains($contentType, 'text/html')) {
            $text = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return trim($text);
    }

    /**
     * Extract Message-IDs and DSN metadata from a bounce/DSN message.
     *
     * @return array{messageIds:string[], recipient:string, diagnostic:string}
     */
    public static function parseBounce(string $raw): array
    {
        $ids = [];
        if (preg_match_all('/<[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+>/', $raw, $matches) > 0) {
            foreach ($matches[0] as $id) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        $recipient = '';
        if (preg_match('/Final-Recipient:\s*(?:rfc822;)?\s*([^\s\r\n]+)/i', $raw, $m) === 1) {
            $recipient = trim($m[1]);
        } elseif (preg_match('/X-Failed-Recipients:\s*([^\s,;]+)/i', $raw, $m) === 1) {
            $recipient = trim($m[1]);
        }
        $diagnostic = '';
        if (preg_match('/Diagnostic-Code:\s*([^\r\n]+)/i', $raw, $m) === 1) {
            $diagnostic = trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1]);
        } elseif (preg_match('/Status:\s*([0-9.]+)/i', $raw, $m) === 1) {
            $diagnostic = 'Status: ' . trim($m[1]);
        }
        if ($diagnostic === '') {
            $diagnostic = 'Mailer daemon reported undelivered mail.';
        }
        return ['messageIds' => $ids, 'recipient' => $recipient, 'diagnostic' => mb_substr($diagnostic, 0, 280)];
    }

    /** @return string[] */
    public static function messageIdsFromHeader(string $value): array
    {
        if (preg_match_all('/<[^<>\s]+>/', $value, $matches) > 0) {
            return $matches[0];
        }
        $value = trim($value);
        return $value !== '' ? [$value] : [];
    }
}
