<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\CategoryRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\CategoryDTO;
final class JsonCategoryRepository implements CategoryRepositoryInterface
{
    private const FILE='tenant_categories.json'; private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly StorageInterface $store) {}
    public function forTenant(string $tenantId): array {
        $out=[]; foreach(($this->store->readTenant($tenantId, self::FILE,self::DEFAULT_DOC)['items']??[]) as $i){ if(is_array($i)&&($i['tenantId']??null)===$tenantId) $out[]=CategoryDTO::fromArray($i); } return $out;
    }
    public function find(string $tenantId,string $id): ?CategoryDTO { foreach($this->forTenant($tenantId) as $c){ if($c->id===$id) return $c; } return null; }
    public function save(CategoryDTO $category): void {
        $this->store->mutateTenant($category->tenantId, self::FILE,static function(array &$doc) use($category): void {
            $doc['items']=$doc['items']??[]; foreach($doc['items'] as $idx=>$i){ if(is_array($i)&&($i['id']??null)===$category->id&&($i['tenantId']??null)===$category->tenantId){ $doc['items'][$idx]=$category->toArray(); return; } }
            $doc['items'][]=$category->toArray();
        },self::DEFAULT_DOC);
    }
}
