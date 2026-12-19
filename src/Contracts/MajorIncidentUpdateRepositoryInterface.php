<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;

use TinyTickets\Dto\MajorIncidentUpdateDTO;

interface MajorIncidentUpdateRepositoryInterface
{
    /** @return MajorIncidentUpdateDTO[] */
    public function forTenant(string $tenantId): array;
    /** @return MajorIncidentUpdateDTO[] */
    public function forTicket(string $tenantId, string $ticketId): array;
    public function find(string $tenantId, string $id): ?MajorIncidentUpdateDTO;
    public function save(MajorIncidentUpdateDTO $update): void;
}
