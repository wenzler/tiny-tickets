<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface; use TinyTickets\Dto\ServiceRequestDTO;
final class JsonServiceRequestRepository implements ServiceRequestRepositoryInterface
{
    private const FILE='service_requests.json'; private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly JsonFileStore $store) {}
    public function forTenant(string $tenantId): array { $o=[]; foreach(($this->store->read(self::FILE,self::DEFAULT_DOC)['items']??[]) as $i){ if(is_array($i)&&($i['tenantId']??null)===$tenantId) $o[]=ServiceRequestDTO::fromArray($i); } return $o; }
    public function find(string $tenantId,string $id): ?ServiceRequestDTO { foreach($this->forTenant($tenantId) as $r){ if($r->id===$id) return $r; } return null; }
    public function save(ServiceRequestDTO $request): void {
        $this->store->mutate(self::FILE,static function(array &$doc) use($request): void {
            $doc['items']=$doc['items']??[]; foreach($doc['items'] as $i=>$x){ if(is_array($x)&&($x['id']??null)===$request->id){ $doc['items'][$i]=$request->toArray(); return; } }
            $doc['items'][]=$request->toArray();
        },self::DEFAULT_DOC);
    }
}
