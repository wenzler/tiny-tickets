<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\KnowledgeArticleDTO;
interface KnowledgeRepositoryInterface {
    /** @return KnowledgeArticleDTO[] */ public function forTenant(string $tenantId): array;
    public function find(string $tenantId,string $id): ?KnowledgeArticleDTO;
    public function save(KnowledgeArticleDTO $article): void;
}
