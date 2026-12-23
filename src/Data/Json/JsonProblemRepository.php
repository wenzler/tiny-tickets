<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\StorageInterface; use TinyTickets\Dto\ProblemDTO; use TinyTickets\Support\JsonArchiveStore;
final class JsonProblemRepository implements ProblemRepositoryInterface
{
    private const FILE='problems.json'; private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly StorageInterface $store, private readonly ?JsonArchiveStore $archive = null) {}
    public function forTenant(string $tenantId): array {
        $out=[]; foreach(($this->store->readTenant($tenantId, self::FILE,self::DEFAULT_DOC)['items']??[]) as $i){ if(is_array($i)&&($i['tenantId']??null)===$tenantId) $out[]=ProblemDTO::fromArray($i); } return $out;
    }
    public function find(string $tenantId,string $id): ?ProblemDTO {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($tenantId, 'tiny_tickets'))) {
            $row = $this->store->findCollectionRow($tenantId, self::FILE, $id);
            if ($row !== null) return ProblemDTO::fromArray($row);
            $archived = $this->store->findArchivedRow($tenantId, 'problems', $id);
            if ($archived !== null) { $p = ProblemDTO::fromArray($archived); $p->archived = true; return $p; }
            return null;
        }
        foreach($this->forTenant($tenantId) as $p){ if($p->id===$id) return $p; } if($this->archive!==null){ $found=$this->archive->find('problems',$tenantId,$id); if($found!==null){ $p=ProblemDTO::fromArray($found); $p->archived=true; return $p; } } return null; }
    public function save(ProblemDTO $problem): void {
        if ($this->store instanceof RecordStoreInterface && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($problem->tenantId, 'tiny_tickets'))) { $this->store->saveCollectionRow($problem->tenantId, self::FILE, $problem->toArray()); return; }
        $this->store->mutateTenant($problem->tenantId, self::FILE,static function(array &$doc) use($problem): void {
            $doc['items']=$doc['items']??[]; foreach($doc['items'] as $idx=>$i){ if(is_array($i)&&($i['id']??null)===$problem->id){ $doc['items'][$idx]=$problem->toArray(); return; } }
            $doc['items'][]=$problem->toArray();
        },self::DEFAULT_DOC);
    }
}
