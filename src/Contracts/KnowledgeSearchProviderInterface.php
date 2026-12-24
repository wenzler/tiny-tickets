<?php
declare(strict_types=1);
namespace TinyTickets\Contracts;
use TinyTickets\Dto\KnowledgeArticleDTO;

/**
 * Pluggable knowledge ranking seam. The default local implementation ranks
 * tenant articles in memory; a future external search index can implement the
 * same contract without changing KnowledgeService or API shapes.
 */
interface KnowledgeSearchProviderInterface
{
    /**
     * Rank candidate articles for a free-text query and/or incident context.
     *
     * @param KnowledgeArticleDTO[] $articles
     * @param array{query?:string,title?:string,description?:string,category?:string,subcategory?:string,assetIds?:string[],tags?:string[],limit?:int} $criteria
     * @return array<int, array{article:KnowledgeArticleDTO,score:int,matched:string[]}>
     */
    public function rank(array $articles, array $criteria): array;
}
