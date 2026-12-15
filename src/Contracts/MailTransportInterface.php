<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\OutboxMessageDTO;

interface MailTransportInterface
{
    /**
     * Deliver one rendered outbox message.
     *
     * @param array{fromEmail:string, fromName:string} $from
     * @return array{ok:bool, transport:string, error:?string}
     */
    public function send(OutboxMessageDTO $message, array $from): array;
}
