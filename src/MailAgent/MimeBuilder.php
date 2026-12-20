<?php

declare(strict_types=1);

namespace TinyTickets\MailAgent;

/**
 * Builds a minimal multipart/alternative message for an outbox payload. The
 * Message-ID supplied by core is preserved so delivery-status notifications
 * (DSNs) can be matched back to the queued message.
 */
final class MimeBuilder
{
    /**
     * @param array<string, mixed> $message
     * @param array{fromEmail:string, fromName:string} $from
     */
    public static function build(array $message, array $from): string
    {
        $textOnly = !empty($message['textOnly']) || !empty($message['plainTextOnly']);
        $toList = is_array($message['toEmails'] ?? null) ? array_values(array_filter(array_map('strval', $message['toEmails']))) : [];
        $toEmail = (string) ($message['toEmail'] ?? ($toList[0] ?? ''));
        $toName = (string) ($message['toName'] ?? '');
        $subject = (string) ($message['subject'] ?? '');
        $text = (string) ($message['textBody'] ?? '');
        $html = (string) ($message['htmlBody'] ?? '');
        $messageId = (string) ($message['messageId'] ?? '');
        if ($messageId === '') {
            $domain = substr(strrchr($from['fromEmail'], '@') ?: '@tiny-tickets.local', 1);
            $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        }
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'Message-ID: ' . $messageId,
            'From: ' . self::formatAddress($from['fromName'] ?? '', $from['fromEmail']),
            'To: ' . ($toList !== []
                ? implode(', ', array_map(static fn (string $email): string => self::formatAddress('', $email), $toList))
                : self::formatAddress($toName, $toEmail)),
            'Subject: ' . self::encodeHeader($subject),
            'MIME-Version: 1.0',
        ];
        $ccList = is_array($message['ccEmails'] ?? null) ? array_values(array_filter(array_map('strval', $message['ccEmails']))) : [];
        if ($ccList !== []) {
            $headers[] = 'Cc: ' . implode(', ', array_map(static fn (string $email): string => self::formatAddress('', $email), $ccList));
        }
        if (isset($message['replyTo']) && is_string($message['replyTo']) && filter_var($message['replyTo'], FILTER_VALIDATE_EMAIL) !== false) {
            $headers[] = 'Reply-To: ' . $message['replyTo'];
        }
        foreach (['inReplyTo' => 'In-Reply-To', 'references' => 'References'] as $key => $headerName) {
            $value = trim((string) ($message[$key] ?? ''));
            if ($value !== '') {
                $headers[] = $headerName . ': ' . str_replace(["\r", "\n"], '', $value);
            }
        }

        $attachments = is_array($message['attachments'] ?? null) ? array_values(array_filter($message['attachments'], 'is_array')) : [];
        if ($textOnly) {
            $boundary = '=_tt_' . bin2hex(random_bytes(12));
            $plainBody = str_replace(["\r\n", "\r"], "\n", $text);
            $plainPart = "Content-Type: text/plain; charset=UTF-8\r\n"
                . "Content-Transfer-Encoding: base64\r\n\r\n"
                . chunk_split(base64_encode($plainBody), 76, "\r\n");
            if ($attachments === []) {
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headers[] = 'Content-Transfer-Encoding: base64';
                $body = chunk_split(base64_encode($plainBody), 76, "\r\n");
                return implode("\r\n", $headers) . "\r\n\r\n" . $body;
            }
            $headers[] = 'Content-Type: multipart/mixed; boundary="' . $boundary . '"';
            $body = 'This is a multi-part message in MIME format.' . "\r\n\r\n";
            $body .= '--' . $boundary . "\r\n" . $plainPart;
            foreach ($attachments as $attachment) {
                $filename = self::sanitiseFilename((string) ($attachment['filename'] ?? 'attachment'));
                $mime = self::safeMime((string) ($attachment['mime'] ?? 'application/octet-stream'));
                $contentBase64 = (string) ($attachment['contentBase64'] ?? base64_encode((string) ($attachment['content'] ?? '')));
                $body .= "--" . $boundary . "\r\n";
                $body .= 'Content-Type: ' . $mime . '; name="' . self::encodeHeader($filename) . "\"\r\n";
                $body .= "Content-Transfer-Encoding: base64\r\n";
                $body .= "Content-Disposition: attachment; filename=\"" . self::encodeHeader($filename) . "\"; filename*=UTF-8''" . rawurlencode($filename) . "\r\n\r\n";
                $body .= chunk_split(preg_replace('/\s+/', '', $contentBase64) ?? '', 76, "\r\n");
                $body .= "\r\n";
            }
            $body .= '--' . $boundary . "--\r\n";
            return implode("\r\n", $headers) . "\r\n\r\n" . $body;
        }

        $boundary = '=_tt_' . bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        $headers[] = 'Auto-Submitted: auto-generated';
        $headers[] = 'X-Auto-Response-Suppress: All';

        $body = 'This is a multi-part message in MIME format.' . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $text)), 76, "\r\n");
        $body .= "\r\n--" . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode(str_replace(["\r\n", "\r"], "\n", $html)), 76, "\r\n");
        $body .= "\r\n--" . $boundary . "--\r\n";

        return implode("\r\n", $headers) . "\r\n\r\n" . $body;
    }

    private static function sanitiseFilename(string $filename): string
    {
        $filename = str_replace(['\\', '/', "\0"], '_', trim($filename));
        $filename = preg_replace('/[\r\n]+/', ' ', $filename) ?? $filename;
        return $filename !== '' ? mb_substr($filename, 0, 180) : 'attachment';
    }

    private static function safeMime(string $mime): string
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        return preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) === 1 ? $mime : 'application/octet-stream';
    }

    public static function formatAddress(string $name, string $email): string
    {
        $email = str_replace(["\r", "\n", '<', '>'], '', trim($email));
        $name = trim(preg_replace('/[\r\n]+/', ' ', $name) ?? '');
        if ($name === '') {
            return '<' . $email . '>';
        }
        return self::encodeHeader($name) . ' <' . $email . '>';
    }

    public static function encodeHeader(string $value): string
    {
        $value = trim(preg_replace('/[\r\n\t]+/', ' ', $value) ?? '');
        if ($value === '') {
            return '';
        }
        if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return '=?UTF-8?B?' . base64_encode($value) . '?=';
        }
        return $value;
    }
}
