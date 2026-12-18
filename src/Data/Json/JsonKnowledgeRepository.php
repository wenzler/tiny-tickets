<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\KnowledgeRepositoryInterface;
use TinyTickets\Contracts\StorageInterface; use TinyTickets\Dto\KnowledgeArticleDTO;
final class JsonKnowledgeRepository implements KnowledgeRepositoryInterface
{
    private const FILE='knowledge.json'; private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly StorageInterface $store) {}
    public function forTenant(string $tenantId): array { $o=[]; foreach(($this->store->readTenant($tenantId, self::FILE,self::DEFAULT_DOC)['items']??[]) as $i){ if(is_array($i)&&($i['tenantId']??null)===$tenantId) $o[]=KnowledgeArticleDTO::fromArray($i); } return $o; }
    public function find(string $tenantId,string $id): ?KnowledgeArticleDTO { foreach($this->forTenant($tenantId) as $a){ if($a->id===$id) return $a; } return null; }
    public function save(KnowledgeArticleDTO $article): void {
        $this->store->mutateTenant($article->tenantId, self::FILE,static function(array &$doc) use($article): void {
            $doc['items']=$doc['items']??[]; foreach($doc['items'] as $i=>$x){ if(is_array($x)&&($x['id']??null)===$article->id){ $doc['items'][$i]=$article->toArray(); return; } }
            $doc['items'][]=$article->toArray();
        },self::DEFAULT_DOC);
    }
}
