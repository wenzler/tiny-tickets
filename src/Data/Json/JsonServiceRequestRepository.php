<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\StorageInterface; use TinyTickets\Dto\ServiceRequestDTO; use TinyTickets\Support\JsonArchiveStore;
final class JsonServiceRequestRepository implements ServiceRequestRepositoryInterface
{
    private const FILE='service_requests.json'; private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly StorageInterface $store, private readonly ?JsonArchiveStore $archive = null) {}
    public function forTenant(string $tenantId): array { $o=[]; foreach(($this->store->readTenant($tenantId, self::FILE,self::DEFAULT_DOC)['items']??[]) as $i){ if(is_array($i)&&($i['tenantId']??null)===$tenantId) $o[]=ServiceRequestDTO::fromArray($i); } return $o; }
    public function find(string $tenantId,string $id): ?ServiceRequestDTO {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($tenantId, 'tiny_tickets'))) {
            $row = $this->store->findCollectionRow($tenantId, self::FILE, $id);
            if ($row !== null) return ServiceRequestDTO::fromArray($row);
            $archived = $this->store->findArchivedRow($tenantId, 'service_requests', $id);
            if ($archived !== null) { $r = ServiceRequestDTO::fromArray($archived); $r->archived = true; return $r; }
            return null;
        }
        foreach($this->forTenant($tenantId) as $r){ if($r->id===$id) return $r; } if($this->archive!==null){ $found=$this->archive->find('service_requests',$tenantId,$id); if($found!==null){ $r=ServiceRequestDTO::fromArray($found); $r->archived=true; return $r; } } return null; }
    public function save(ServiceRequestDTO $request): void {
        if ($this->store instanceof RecordStoreInterface && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($request->tenantId, 'tiny_tickets'))) { $this->store->saveCollectionRow($request->tenantId, self::FILE, $request->toArray()); return; }
        $this->store->mutateTenant($request->tenantId, self::FILE,static function(array &$doc) use($request): void {
            $doc['items']=$doc['items']??[]; foreach($doc['items'] as $i=>$x){ if(is_array($x)&&($x['id']??null)===$request->id){ $doc['items'][$i]=$request->toArray(); return; } }
            $doc['items'][]=$request->toArray();
        },self::DEFAULT_DOC);
    }
}
