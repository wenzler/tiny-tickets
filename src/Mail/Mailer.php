<?php

declare(strict_types=1);

namespace TinyTickets\Mail;

use TinyTickets\Contracts\MailTransportInterface;
use TinyTickets\Dto\OutboxMessageDTO;

final class Mailer
{
    /**
     * @param array{fromEmail:string, fromName:string} $from
     */
    public function __construct(
        private readonly MailTransportInterface $transport,
        private readonly array $from,
    ) {
    }

    /** @return array{ok:bool, transport:string, error:?string} */
    public function send(OutboxMessageDTO $message): array
    {
        return $this->transport->send($message, $this->from);
    }
}
