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
        $toEmail = (string) ($message['toEmail'] ?? '');
        $toName = (string) ($message['toName'] ?? '');
        $subject = (string) ($message['subject'] ?? '');
        $text = (string) ($message['textBody'] ?? '');
        $html = (string) ($message['htmlBody'] ?? '');
        $messageId = (string) ($message['messageId'] ?? '');
        if ($messageId === '') {
            $domain = substr(strrchr($from['fromEmail'], '@') ?: '@tiny-tickets.local', 1);
            $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        }
        $boundary = '=_tt_' . bin2hex(random_bytes(12));
        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s') . ' +0000',
            'Message-ID: ' . $messageId,
            'From: ' . self::formatAddress($from['fromName'] ?? '', $from['fromEmail']),
            'To: ' . self::formatAddress($toName, $toEmail),
            'Subject: ' . self::encodeHeader($subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'Auto-Submitted: auto-generated',
            'X-Auto-Response-Suppress: All',
        ];
        if (isset($message['replyTo']) && is_string($message['replyTo']) && filter_var($message['replyTo'], FILTER_VALIDATE_EMAIL) !== false) {
            $headers[] = 'Reply-To: ' . $message['replyTo'];
        }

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
