<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\KnowledgeVersionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Offline migration for the knowledge quality generation: backfills article
 * owner/review fields and creates an initial version snapshot for legacy
 * articles. Idempotent and safe to run while the application is stopped.
 */
final class KnowledgeQualityMigrationService
{
    /** @return array{tenantsScanned:int,articlesScanned:int,articlesUpdated:int,versionsCreated:int,tenantsUpdated:int,tenants:array<string,array{articles:int,updated:int,versions:int}>} */
    public function run(StorageInterface $store, bool $dryRun = false): array
    {
        $summary = [
            'tenantsScanned' => 0,
            'articlesScanned' => 0,
            'articlesUpdated' => 0,
            'versionsCreated' => 0,
            'tenantsUpdated' => 0,
            'tenants' => [],
        ];
        foreach ($store->tenantIds() as $tenantId) {
            if (!$store->tenantFileExists($tenantId, 'knowledge.json')) {
                continue;
            }
            $summary['tenantsScanned']++;
            $doc = $store->readTenant($tenantId, 'knowledge.json', ['version' => 1, 'items' => []]);
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $changed = false;
            $articleIds = [];
            $articles = [];
            foreach ($items as $i => $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $summary['articlesScanned']++;
                $article = KnowledgeArticleDTO::fromArray($raw);
                $articleIds[] = $article->id;
                $before = $raw;
                if (!isset($raw['ownerId']) || !is_string($raw['ownerId']) || trim($raw['ownerId']) === '') {
                    $raw['ownerId'] = $article->authorId;
                }
                if (!array_key_exists('reviewIntervalDays', $raw) || !is_numeric($raw['reviewIntervalDays'])) {
                    $raw['reviewIntervalDays'] = 90;
                }
                if (!array_key_exists('lastReviewedAt', $raw)) {
                    $raw['lastReviewedAt'] = null;
                }
                if (!array_key_exists('reviewDueAt', $raw)) {
                    $raw['reviewDueAt'] = null;
                }
                $interval = (int) $raw['reviewIntervalDays'];
                if ($article->status === 'published' && ($raw['reviewDueAt'] === null || $raw['reviewDueAt'] === '') && $interval > 0) {
                    $base = is_string($raw['lastReviewedAt'] ?? null) && $raw['lastReviewedAt'] !== ''
                        ? (string) $raw['lastReviewedAt']
                        : (is_string($raw['publishedAt'] ?? null) && $raw['publishedAt'] !== ''
                            ? (string) $raw['publishedAt']
                            : (is_string($raw['updatedAt'] ?? null) && $raw['updatedAt'] !== '' ? (string) $raw['updatedAt'] : Dates::now()));
                    $raw['reviewDueAt'] = Dates::addDays($base, $interval);
                }
                if ($raw !== $before) {
                    $items[$i] = $raw;
                    $changed = true;
                    $summary['articlesUpdated']++;
                }
                $articles[$article->id] = KnowledgeArticleDTO::fromArray($raw);
            }
            if ($changed) {
                $summary['tenantsUpdated']++;
                if (!$dryRun) {
                    $store->mutateTenant($tenantId, 'knowledge.json', static function (array &$target) use ($items): void {
                        $target['version'] = 1;
                        $target['items'] = array_values($items);
                    }, ['version' => 1, 'items' => []]);
                }
            }
            $versionsDoc = $store->readTenant($tenantId, 'knowledge_versions.json', ['version' => 1, 'items' => []]);
            $versionItems = is_array($versionsDoc['items'] ?? null) ? $versionsDoc['items'] : [];
            $haveVersion = [];
            foreach ($versionItems as $row) {
                if (is_array($row) && is_string($row['articleId'] ?? null)) {
                    $haveVersion[$row['articleId']] = true;
                }
            }
            $created = 0;
            foreach ($articleIds as $articleId) {
                if (isset($haveVersion[$articleId]) || !isset($articles[$articleId])) {
                    continue;
                }
                $article = $articles[$articleId];
                $version = new KnowledgeVersionDTO(
                    Ids::new('kbv'),
                    $tenantId,
                    $articleId,
                    1,
                    $article->title,
                    $article->summary,
                    $article->body,
                    $article->category,
                    $article->audience,
                    $article->assetIds,
                    $article->tags,
                    $article->ownerId,
                    $article->reviewIntervalDays,
                    $article->reviewDueAt,
                    $article->status,
                    'migrated',
                    'Initial snapshot created by bin/migrate-knowledge-quality',
                    $article->authorId,
                    $article->updatedAt !== '' ? $article->updatedAt : Dates::now(),
                );
                $versionItems[] = $version->toArray();
                $created++;
            }
            if ($created > 0) {
                $summary['versionsCreated'] += $created;
                $summary['tenantsUpdated']++;
                if (!$dryRun) {
                    $store->mutateTenant($tenantId, 'knowledge_versions.json', static function (array &$target) use ($versionItems): void {
                        $target['version'] = 1;
                        $target['items'] = array_values($versionItems);
                    }, ['version' => 1, 'items' => []]);
                }
            }
            $summary['tenants'][$tenantId] = [
                'articles' => count($articleIds),
                'updated' => $changed ? 1 : 0,
                'versions' => $created,
            ];
        }
        return $summary;
    }
}
