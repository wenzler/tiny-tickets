<?php

declare(strict_types=1);

namespace TinyTickets\Mail;

use TinyTickets\Dto\OutboxMessageDTO;

/**
 * Builds a minimal, standards-friendly multipart/alternative email (plain text
 * + HTML). No remote resources, tracking pixels or attachments are included.
 */
final class MimeMessage
{
    /**
     * @param array{fromEmail:string, fromName:string} $from
     * @return array{to:string, subject:string, body:string, headers:string[], raw:string, boundary:string}
     */
    public static function compose(OutboxMessageDTO $message, array $from): array
    {
        $boundary = '=_tt_' . bin2hex(random_bytes(12));
        $domain = substr(strrchr($from['fromEmail'], '@') ?: '@tiny-tickets.local', 1);
        $messageId = '<' . bin2hex(random_bytes(12)) . '@' . $domain . '>';
        $date = gmdate('D, d M Y H:i:s') . ' +0000';

        $headers = [
            'Date: ' . $date,
            'Message-ID: ' . $messageId,
            'From: ' . self::formatAddress($from['fromName'], $from['fromEmail']),
            'To: ' . self::formatAddress($message->toName, $message->toEmail),
            'Subject: ' . self::encodeHeader($message->subject),
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        if ($message->replyTo !== null && filter_var($message->replyTo, FILTER_VALIDATE_EMAIL) !== false) {
            $headers[] = 'Reply-To: ' . self::formatAddress('', $message->replyTo);
        }
        $headers[] = 'Auto-Submitted: auto-generated';
        $headers[] = 'X-Auto-Response-Suppress: All';

        $body = 'This is a multi-part message in MIME format.' . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode(self::normalizeNewlines($message->textBody)), 76, "\r\n");
        $body .= "\r\n--" . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode(self::normalizeNewlines($message->htmlBody)), 76, "\r\n");
        $body .= "\r\n--" . $boundary . "--\r\n";

        $raw = implode("\r\n", $headers) . "\r\n\r\n" . $body;

        return [
            'to' => $message->toEmail,
            'subject' => $message->subject,
            'body' => $body,
            'headers' => $headers,
            'raw' => $raw,
            'boundary' => $boundary,
        ];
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
        $value = trim(preg_replace('/[\r\n]+/', ' ', $value) ?? '');
        if ($value === '') {
            return '';
        }
        if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return '=?UTF-8?B?' . base64_encode($value) . '?=';
        }
        return $value;
    }

    private static function normalizeNewlines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
