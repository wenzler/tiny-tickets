<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\ServiceRequestDTO;
interface ServiceRequestRepositoryInterface {
    /** @return ServiceRequestDTO[] */ public function forTenant(string $tenantId): array;
    public function find(string $tenantId,string $id): ?ServiceRequestDTO;
    public function save(ServiceRequestDTO $request): void;
}
