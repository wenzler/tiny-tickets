<?php
declare(strict_types=1);
namespace TinyTickets\Data\Json;
use TinyTickets\Contracts\DataListRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\DataListEntryDTO;
final class JsonDataListRepository implements DataListRepositoryInterface
{
    private const FILE='tenant_value_lists.json';
    private const DEFAULT_DOC=['version'=>1,'items'=>[]];
    public function __construct(private readonly StorageInterface $store) {}
    public function forTenant(string $tenantId): array
    {
        $out=[];
        foreach (($this->store->readTenant($tenantId, self::FILE,self::DEFAULT_DOC)['items']??[]) as $item) {
            if (is_array($item) && ($item['tenantId']??null)===$tenantId) $out[]=DataListEntryDTO::fromArray($item);
        }
        return $out;
    }
    public function find(string $tenantId,string $listKey,string $id): ?DataListEntryDTO
    {
        foreach ($this->forTenant($tenantId) as $entry) {
            if ($entry->listKey===$listKey && $entry->id===$id) return $entry;
        }
        return null;
    }
    public function save(DataListEntryDTO $entry): void
    {
        $this->store->mutateTenant($entry->tenantId, self::FILE,static function(array &$doc) use($entry): void {
            $doc['items']=$doc['items']??[];
            foreach ($doc['items'] as $idx=>$item) {
                if (is_array($item) && ($item['tenantId']??null)===$entry->tenantId && ($item['listKey']??null)===$entry->listKey && ($item['id']??null)===$entry->id) {
                    $doc['items'][$idx]=$entry->toArray();
                    return;
                }
            }
            $doc['items'][]=$entry->toArray();
        },self::DEFAULT_DOC);
    }
}
