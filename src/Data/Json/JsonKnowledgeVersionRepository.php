<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\KnowledgeVersionRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\KnowledgeVersionDTO;
final class JsonKnowledgeVersionRepository implements KnowledgeVersionRepositoryInterface
{
    public const FILE = 'knowledge_versions.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    public function __construct(private readonly StorageInterface $store) {}
    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = KnowledgeVersionDTO::fromArray($row);
            }
        }
        return $out;
    }
    public function forArticle(string $tenantId, string $articleId): array
    {
        $rows = array_values(array_filter(
            $this->forTenant($tenantId),
            static fn (KnowledgeVersionDTO $v): bool => $v->articleId === $articleId
        ));
        usort($rows, static fn (KnowledgeVersionDTO $a, KnowledgeVersionDTO $b): int => $b->version <=> $a->version);
        return $rows;
    }
    public function find(string $tenantId, string $articleId, int $version): ?KnowledgeVersionDTO
    {
        foreach ($this->forArticle($tenantId, $articleId) as $row) {
            if ($row->version === $version) {
                return $row;
            }
        }
        return null;
    }
    public function nextVersion(string $tenantId, string $articleId): int
    {
        $max = 0;
        foreach ($this->forArticle($tenantId, $articleId) as $row) {
            $max = max($max, $row->version);
        }
        return $max + 1;
    }
    public function save(KnowledgeVersionDTO $version): void
    {
        $this->store->mutateTenant($version->tenantId, self::FILE, static function (array &$doc) use ($version): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $i => $row) {
                if (is_array($row) && ($row['articleId'] ?? null) === $version->articleId && (int) ($row['version'] ?? 0) === $version->version) {
                    $items[$i] = $version->toArray();
                    $doc['items'] = array_values($items);
                    return;
                }
            }
            $items[] = $version->toArray();
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }
}
