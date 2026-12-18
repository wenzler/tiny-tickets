<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\SlaLevelRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SlaLevelDTO;
final class JsonSlaLevelRepository implements SlaLevelRepositoryInterface
{
    private const FILE='sla_levels.json'; private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly StorageInterface $store) {}
    public function forTenant(string $tenantId): array {
        $out=[]; foreach(($this->store->readTenant($tenantId, self::FILE,self::DEFAULT_DOC)['items']??[]) as $i){ if(is_array($i)&&($i['tenantId']??null)===$tenantId) $out[]=SlaLevelDTO::fromArray($i); }
        usort($out,fn($a,$b)=>[$a->criticality,$a->environment]<=>[$b->criticality,$b->environment]); return $out;
    }
    public function find(string $tenantId,string $id): ?SlaLevelDTO { foreach($this->forTenant($tenantId) as $l){ if($l->id===$id) return $l; } return null; }
    public function save(SlaLevelDTO $level): void {
        $this->store->mutateTenant($level->tenantId, self::FILE,static function(array &$doc) use($level): void {
            $doc['items']=$doc['items']??[]; foreach($doc['items'] as $idx=>$i){ if(is_array($i)&&($i['id']??null)===$level->id){ $doc['items'][$idx]=$level->toArray(); return; } }
            $doc['items'][]=$level->toArray();
        },self::DEFAULT_DOC);
    }
}
