<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\KnowledgeFeedbackRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\KnowledgeFeedbackDTO;
final class JsonKnowledgeFeedbackRepository implements KnowledgeFeedbackRepositoryInterface
{
    public const FILE = 'knowledge_feedback.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    public function __construct(private readonly StorageInterface $store) {}
    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId) {
                $out[] = KnowledgeFeedbackDTO::fromArray($row);
            }
        }
        return $out;
    }
    public function forArticle(string $tenantId, string $articleId): array
    {
        return array_values(array_filter(
            $this->forTenant($tenantId),
            static fn (KnowledgeFeedbackDTO $f): bool => $f->articleId === $articleId
        ));
    }
    public function save(KnowledgeFeedbackDTO $feedback): void
    {
        $this->store->mutateTenant($feedback->tenantId, self::FILE, static function (array &$doc) use ($feedback): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $replaced = false;
            foreach ($items as $i => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $feedback->id) {
                    $items[$i] = $feedback->toArray();
                    $replaced = true;
                    break;
                }
            }
            if (!$replaced) {
                $items[] = $feedback->toArray();
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }
}
