<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Contract for apps that own attachment entity types consumed by Tiny
 * Tickets' shared attachment service (currently Sale Sail mail offers/messages).
 */
interface AttachmentEntityContractInterface
{
    public function supports(string $entityType): bool;

    public function assertVisible(AuthContextDTO $ctx, string $entityType, string $entityId): void;

    public function assertUploadTarget(AuthContextDTO $ctx, string $entityType, string $entityId): void;

    public function assertStoreTarget(AuthContextDTO $ctx, string $entityType, string $entityId): void;

    public function assertDeleteTarget(AuthContextDTO $ctx, string $entityType, string $entityId): void;
}
