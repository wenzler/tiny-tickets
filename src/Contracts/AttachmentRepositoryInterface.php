<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\AttachmentDTO;

interface AttachmentRepositoryInterface
{
    /** @return AttachmentDTO[] */
    public function forTenant(string $tenantId): array;
    /** @return AttachmentDTO[] */
    public function forEntity(string $tenantId, string $entityType, string $entityId): array;
    public function find(string $tenantId, string $id): ?AttachmentDTO;
    public function save(AttachmentDTO $attachment): void;
    public function delete(string $tenantId, string $id): void;
}
