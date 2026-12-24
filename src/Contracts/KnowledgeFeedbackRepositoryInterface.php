<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\KnowledgeFeedbackDTO;
interface KnowledgeFeedbackRepositoryInterface
{
    /** @return KnowledgeFeedbackDTO[] */
    public function forTenant(string $tenantId): array;
    /** @return KnowledgeFeedbackDTO[] */
    public function forArticle(string $tenantId, string $articleId): array;
    public function save(KnowledgeFeedbackDTO $feedback): void;
}
