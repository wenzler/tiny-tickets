<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\KnowledgeSearchProviderInterface;
use TinyTickets\Dto\KnowledgeArticleDTO;

/** Deterministic in-memory relevance ranking for the current tenant throughput. */
final class LocalKnowledgeSearchProvider implements KnowledgeSearchProviderInterface
{
    private const STOPWORDS = [
        'the', 'and', 'for', 'with', 'from', 'that', 'this', 'into', 'when', 'what', 'how', 'why',
        'are', 'was', 'were', 'has', 'have', 'had', 'not', 'but', 'you', 'your', 'our', 'can',
        'after', 'before', 'does', 'did', 'about', 'error', 'issue', 'problem', 'incident', 'please',
    ];

    public function rank(array $articles, array $criteria): array
    {
        $queryParts = [];
        foreach (['query', 'title', 'description'] as $key) {
            if (isset($criteria[$key]) && is_string($criteria[$key]) && trim($criteria[$key]) !== '') {
                $queryParts[] = trim($criteria[$key]);
            }
        }
        $query = mb_strtolower(implode(' ', $queryParts));
        $tokens = $this->tokens($query);
        $category = mb_strtolower(trim((string) ($criteria['category'] ?? '')));
        $subcategory = mb_strtolower(trim((string) ($criteria['subcategory'] ?? '')));
        $assetIds = array_values(array_filter(array_map('strval', is_array($criteria['assetIds'] ?? null) ? $criteria['assetIds'] : [])));
        $filterTags = array_map('mb_strtolower', array_values(array_filter(array_map('strval', is_array($criteria['tags'] ?? null) ? $criteria['tags'] : []))));
        if ($tokens === [] && $category === '' && $assetIds === [] && $filterTags === []) {
            return [];
        }
        $rows = [];
        foreach ($articles as $article) {
            $title = mb_strtolower($article->title);
            $summary = mb_strtolower($article->summary);
            $body = mb_strtolower($article->body);
            $tags = array_map('mb_strtolower', $article->tags);
            $score = 0;
            $matched = [];
            if ($category !== '' && mb_strtolower($article->category) === $category) {
                $score += 5;
                $matched[] = 'category';
            }
            if ($subcategory !== '' && (in_array($subcategory, $tags, true) || str_contains($title . ' ' . $summary, $subcategory))) {
                $score += 3;
                $matched[] = 'subcategory';
            }
            if ($assetIds !== []) {
                $shared = array_values(array_intersect($assetIds, $article->assetIds));
                if ($shared !== []) {
                    $score += min(8, 4 * count($shared));
                    $matched[] = 'ci';
                }
            }
            if ($filterTags !== []) {
                if (array_intersect($filterTags, $tags) !== []) {
                    $score += 4;
                    $matched[] = 'tag';
                }
            }
            $tokenMatched = false;
            foreach ($tokens as $token) {
                $hit = false;
                if (str_contains($title, $token)) {
                    $score += 6;
                    $hit = true;
                }
                if (str_contains($summary, $token)) {
                    $score += 3;
                    $hit = true;
                }
                if (in_array($token, $tags, true) || str_contains(implode(' ', $tags), $token)) {
                    $score += 4;
                    $hit = true;
                }
                if (str_contains($body, $token)) {
                    $score += 1;
                    $hit = true;
                }
                if (str_contains(mb_strtolower($article->category), $token)) {
                    $score += 2;
                    $hit = true;
                }
                if ($hit) {
                    $tokenMatched = true;
                }
            }
            if ($tokenMatched) {
                $matched[] = 'keywords';
            }
            if ($query !== '' && mb_strlen($query) >= 4 && str_contains($title, $query)) {
                $score += 4;
                $matched[] = 'title_phrase';
            }
            if ($score <= 0) {
                continue;
            }
            $rows[] = ['article' => $article, 'score' => $score, 'matched' => array_values(array_unique($matched))];
        }
        usort($rows, static fn (array $a, array $b): int => [$b['score'], $b['article']->updatedAt] <=> [$a['score'], $a['article']->updatedAt]);
        $limit = max(0, (int) ($criteria['limit'] ?? 0));
        if ($limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }
        return $rows;
    }

    /** @return string[] */
    private function tokens(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $parts = preg_split('/[^\p{L}\p{N}_-]+/u', $text) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $part = trim($part, "-_ \t\n\r\0\x0B");
            if (mb_strlen($part) < 2 && !ctype_digit($part)) {
                continue;
            }
            if (in_array($part, self::STOPWORDS, true)) {
                continue;
            }
            if (!in_array($part, $out, true)) {
                $out[] = $part;
            }
            if (count($out) >= 24) {
                break;
            }
        }
        return $out;
    }
}
