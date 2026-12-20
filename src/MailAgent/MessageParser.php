<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

use TinyTickets\Support\HtmlToText;

/**
 * Dependency-free RFC 5322/MIME helpers used by mail agents. Extracts headers,
 * sender email, a plain-text body (preferring text/plain and converting HTML
 * with HtmlToText when needed), decoded attachments and delivery-status hints.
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

    public static function nameFromHeader(string $header): string
    {
        $name = trim($header);
        if (preg_match('/^(.*)<[^<>]+>$/', $name, $m) === 1) {
            $name = trim($m[1], " \t\"'");
        } else {
            $name = '';
        }
        return $name;
    }

    /** @return string[] */
    public static function emailsFromHeader(string $header): array
    {
        $out = [];
        foreach (preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $header) ?: [] as $chunk) {
            $email = self::emailFromHeader(trim($chunk));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $out[] = $email;
            }
        }
        return array_values(array_unique($out));
    }

    public static function textBody(string $raw): string
    {
        return self::parseMessage($raw)['textBody'];
    }

    /**
     * Parse a raw message into headers, plain-text body and decoded attachments.
     *
     * @return array{headers:array<string,string>, textBody:string, attachments:array<int,array{filename:string,mime:string,contentBase64:string,sizeBytes:int}>, hasHtml:bool}
     */
    public static function parseMessage(string $raw, int $maxAttachmentBytes = 20971520): array
    {
        $parsed = self::parse($raw);
        $texts = [];
        $htmls = [];
        $attachments = [];
        self::collectParts($parsed['headers'], $parsed['body'], $texts, $htmls, $attachments, $maxAttachmentBytes);

        $body = '';
        foreach ($texts as $candidate) {
            if (trim($candidate) !== '') {
                $body = trim($candidate);
                break;
            }
        }
        $hasHtml = $htmls !== [];
        if ($body === '' && $htmls !== []) {
            foreach ($htmls as $html) {
                $converted = HtmlToText::convert($html);
                if ($converted !== '') {
                    $body = $converted;
                    break;
                }
            }
        }
        if ($body === '') {
            $body = trim(strip_tags($parsed['body']));
        }
        return [
            'headers' => $parsed['headers'],
            'textBody' => $body,
            'attachments' => $attachments,
            'hasHtml' => $hasHtml,
        ];
    }

    /**
     * @param array<string,string> $headers
     * @param string[] $texts
     * @param string[] $htmls
     * @param array<int,array{filename:string,mime:string,contentBase64:string,sizeBytes:int}> $attachments
     */
    private static function collectParts(array $headers, string $body, array &$texts, array &$htmls, array &$attachments, int $maxAttachmentBytes): void
    {
        $contentType = self::headerParams($headers['content-type'] ?? 'text/plain');
        $mime = strtolower($contentType['value'] ?: 'text/plain');
        if (str_starts_with($mime, 'multipart/')) {
            $boundary = (string) ($contentType['params']['boundary'] ?? '');
            if ($boundary !== '') {
                $segments = explode('--' . $boundary, $body);
                foreach ($segments as $index => $segment) {
                    if ($index === 0) {
                        continue;
                    }
                    if (str_starts_with(ltrim($segment), '--')) {
                        break;
                    }
                    $segment = preg_replace('/^\n/', '', $segment) ?? $segment;
                    $part = self::parse($segment);
                    self::collectParts($part['headers'], $part['body'], $texts, $htmls, $attachments, $maxAttachmentBytes);
                }
                return;
            }
        }

        $dispositionHeader = $headers['content-disposition'] ?? '';
        $disposition = self::headerParams($dispositionHeader);
        $dispositionType = strtolower($disposition['value']);
        $filename = (string) ($disposition['params']['filename*'] ?? $disposition['params']['filename'] ?? $contentType['params']['name'] ?? '');
        if (str_starts_with($filename, "UTF-8''")) {
            $filename = rawurldecode(substr($filename, 7));
        } elseif (str_starts_with($filename, 'utf-8\'\'')) {
            $filename = rawurldecode(substr($filename, 7));
        }
        $filename = trim(str_replace(['/', '\\', "\0"], '_', $filename));

        $transfer = strtolower(trim((string) ($headers['content-transfer-encoding'] ?? '')));
        $rawBytes = $body;
        if ($transfer === 'base64') {
            $decoded = base64_decode(preg_replace('/\s+/', '', $rawBytes) ?? '', true);
            if ($decoded !== false) {
                $rawBytes = $decoded;
            }
        } elseif ($transfer === 'quoted-printable') {
            $rawBytes = quoted_printable_decode($rawBytes);
        }

        if ($dispositionType === 'attachment' || $filename !== '') {
            if (!in_array($mime, ['text/plain', 'text/html'], true) || $dispositionType === 'attachment' || $filename !== '') {
                $bytes = $rawBytes;
                if (strlen($bytes) <= $maxAttachmentBytes && $bytes !== '') {
                    $attachments[] = [
                        'filename' => $filename !== '' ? $filename : 'attachment',
                        'mime' => $mime !== '' ? $mime : 'application/octet-stream',
                        'contentBase64' => base64_encode($bytes),
                        'sizeBytes' => strlen($bytes),
                    ];
                }
                return;
            }
        }

        $charset = strtolower(trim((string) ($contentType['params']['charset'] ?? 'utf-8')));
        $text = self::convertCharset($rawBytes, $charset);
        if ($mime === 'text/html') {
            $htmls[] = $text;
        } elseif ($mime === 'text/plain' || $mime === '') {
            $texts[] = $text;
        }
    }

    /** @return array{value:string,params:array<string,string>} */
    private static function headerParams(string $value): array
    {
        $parts = explode(';', $value);
        $main = strtolower(trim((string) array_shift($parts)));
        $params = [];
        foreach ($parts as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) {
                continue;
            }
            $key = strtolower(trim($pair[0]));
            $val = trim($pair[1]);
            if (strlen($val) >= 2 && (($val[0] === '"' && str_ends_with($val, '"')) || ($val[0] === "'" && str_ends_with($val, "'")))) {
                $val = substr($val, 1, -1);
            }
            if ($key !== '') {
                $params[$key] = $val;
            }
        }
        return ['value' => $main, 'params' => $params];
    }

    private static function convertCharset(string $bytes, string $charset): string
    {
        if ($charset === '' || $charset === 'utf-8' || $charset === 'utf8' || $charset === 'us-ascii') {
            return $bytes;
        }
        $source = match ($charset) {
            'iso-8859-1', 'latin1', 'latin-1' => 'ISO-8859-1',
            'windows-1252', 'cp1252', 'win-1252' => 'Windows-1252',
            default => $charset,
        };
        if (function_exists('mb_convert_encoding')) {
            try {
                $converted = @mb_convert_encoding($bytes, 'UTF-8', $source);
                if (is_string($converted)) {
                    return $converted;
                }
            } catch (\Throwable) {
            }
            if (!in_array(strtolower($source), ['utf-8', 'iso-8859-1', 'windows-1252'], true)) {
                $converted = @mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
                if (is_string($converted)) {
                    return $converted;
                }
            }
        }
        if (function_exists('iconv')) {
            $converted = @iconv($source, 'UTF-8//IGNORE', $bytes);
            if (is_string($converted)) {
                return $converted;
            }
        }
        return $bytes;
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
