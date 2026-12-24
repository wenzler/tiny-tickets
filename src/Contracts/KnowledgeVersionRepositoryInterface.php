<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\KnowledgeVersionDTO;
interface KnowledgeVersionRepositoryInterface
{
    /** @return KnowledgeVersionDTO[] */
    public function forTenant(string $tenantId): array;
    /** @return KnowledgeVersionDTO[] */
    public function forArticle(string $tenantId, string $articleId): array;
    public function find(string $tenantId, string $articleId, int $version): ?KnowledgeVersionDTO;
    public function nextVersion(string $tenantId, string $articleId): int;
    public function save(KnowledgeVersionDTO $version): void;
}
