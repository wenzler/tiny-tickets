<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

final class TicketSearchResultDTO
{
    /**
     * @param TicketDTO[] $items
     */
    public function __construct(
        public array $items,
        public int $total,
    ) {
    }
}
