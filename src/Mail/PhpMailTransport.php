<?php

declare(strict_types=1);

namespace TinyTickets\Mail;

use TinyTickets\Contracts\MailTransportInterface;
use TinyTickets\Dto\OutboxMessageDTO;

/**
 * Hands the message to PHP's mail() function (local sendmail or SMTP relay
 * configured in php.ini). Suitable for many shared hosts and simple servers.
 */
final class PhpMailTransport implements MailTransportInterface
{
    public function send(OutboxMessageDTO $message, array $from): array
    {
        if (!function_exists('mail')) {
            return ['ok' => false, 'transport' => 'mail', 'error' => 'PHP mail() is not available.'];
        }
        $composed = MimeMessage::compose($message, $from);
        $headers = array_values(array_filter(
            $composed['headers'],
            static fn (string $header): bool => !str_starts_with($header, 'To:') && !str_starts_with($header, 'Subject:')
        ));

        try {
            $ok = @mail($message->toEmail, $message->subject, $composed['body'], $headers);
        } catch (\Throwable $e) {
            return ['ok' => false, 'transport' => 'mail', 'error' => $e->getMessage()];
        }

        return [
            'ok' => (bool) $ok,
            'transport' => 'mail',
            'error' => $ok ? null : 'PHP mail() returned false. Check the local mail configuration.',
        ];
    }
}
