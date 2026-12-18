<?php
declare(strict_types=1);
namespace TinyTickets\Services;
use TinyTickets\Contracts\DataListRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DataListEntryDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
/**
 * Tenant-manageable option lists for data-driven forms (locations, service
 * hours, availability targets, environments, service catalogue, vendors, OS).
 * Base entries come from config/itsm/*.json and stay immutable; tenant data
 * administrators can add, relabel and deactivate custom entries per list.
 */
final class DataListService
{
    public const ENVIRONMENTS='environments';
    public const SERVICE_CATALOG='service_catalog';

    public function __construct(private readonly DataListRepositoryInterface $repo, private readonly ItsmConfig $config) {}

    /** @return array<string,array{key:string,label:string,description:string}> */
    public function descriptors(): array
    {
        $defs=$this->definitions(); $out=[];
        foreach ($defs as $key=>$def) $out[$key]=['key'=>$key,'label'=>(string)$def['label'],'description'=>(string)($def['description']??'')];
        return $out;
    }
    /** @return string[] */
    public function listKeys(): array { return array_keys($this->descriptors()); }
    /** @return array<string,array<string,mixed>> */
    private function definitions(): array
    {
        $lists=$this->config->get('optionLists',[]);
        $defs=[];
        if (is_array($lists)) foreach ($lists as $key=>$def) if (is_array($def)) $defs[(string)$key]=$def;
        $defs[self::ENVIRONMENTS]=[
            'label'=>'Environments',
            'description'=>'Deployment environments offered for configuration items and the SLA level matrix.',
            'base'=>array_map(static fn(array $e): array => ['id'=>(string)$e['id'],'label'=>(string)$e['label'],'description'=>'Deployment environment'], $this->config->environments()),
        ];
        $defs[self::SERVICE_CATALOG]=[
            'label'=>'Service catalogue items',
            'description'=>'Items offered on the service request form and catalogue.',
            'base'=>array_map(static fn(array $c): array => ['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>(string)($c['description']??'')], $this->config->get('serviceCatalog',[])),
        ];
        return $defs;
    }
    private function definition(string $listKey): array
    {
        $defs=$this->definitions();
        if (!isset($defs[$listKey])) throw HttpException::validation(['listKey'=>'Select a valid option list.']);
        return $defs[$listKey];
    }
    /** @return DataListEntryDTO[] */
    public function baseEntries(string $listKey): array
    {
        $def=$this->definition($listKey); $out=[];
        foreach (($def['base']??[]) as $raw) {
            if (!is_array($raw)) continue;
            $id=(string)($raw['id']??''); if ($id==='') continue;
            $out[]=new DataListEntryDTO($id,'',$listKey,(string)($raw['label']??$id),(string)($raw['description']??''),true,true);
        }
        return $out;
    }
    /** @return array<int,array<string,mixed>> */
    public function listFor(AuthContextDTO $ctx,string $listKey,bool $includeInactive=false): array
    {
        $this->definition($listKey);
        $rows=[]; foreach ($this->baseEntries($listKey) as $b) $rows[]=$b->toPublicArray();
        foreach ($this->repo->forTenant($ctx->tenant->id) as $entry) {
            if ($entry->listKey!==$listKey || (!$includeInactive && !$entry->active)) continue;
            $rows[]=$entry->toPublicArray();
        }
        return $rows;
    }
    /** @return array<int,array{id:string,label:string,description:string}> */
    public function optionsFor(string $tenantId,string $listKey): array
    {
        $options=[]; foreach ($this->baseEntries($listKey) as $b) $options[$b->id]=['id'=>$b->id,'label'=>$b->label,'description'=>$b->description];
        foreach ($this->repo->forTenant($tenantId) as $entry) {
            if ($entry->listKey===$listKey && $entry->active) $options[$entry->id]=['id'=>$entry->id,'label'=>$entry->label,'description'=>$entry->description];
        }
        return array_values($options);
    }
    /** @return array<string,array<int,array{id:string,label:string,description:string}>> */
    public function optionsAll(string $tenantId): array
    {
        $out=[]; foreach ($this->listKeys() as $key) $out[$key]=$this->optionsFor($tenantId,$key);
        return $out;
    }
    public function isValid(string $tenantId,string $listKey,string $id): bool
    {
        if (!isset($this->definitions()[$listKey])) return false;
        foreach ($this->optionsFor($tenantId,$listKey) as $opt) if ($opt['id']===$id) return true;
        return false;
    }
    public function labelFor(string $tenantId,string $listKey,string $id): string
    {
        foreach ($this->optionsFor($tenantId,$listKey) as $opt) if ($opt['id']===$id) return $opt['label'];
        foreach ($this->baseEntries($listKey) as $base) if ($base->id===$id) return $base->label;
        return $id;
    }
    public function create(AuthContextDTO $ctx,array $input): DataListEntryDTO
    {
        $this->requireManage($ctx);
        $now=Dates::now(); $errors=[];
        $listKey=trim(Input::str($input,'listKey','')??'');
        if (!isset($this->definitions()[$listKey])) $errors['listKey']='Select a valid option list.';
        $label=trim(Input::str($input,'label','')??'');
        if (mb_strlen($label)<1||mb_strlen($label)>100) $errors['label']='Label must be between 1 and 100 characters.';
        $rawId=trim(Input::str($input,'id','')??'');
        $id=$rawId!==''?Input::slugify($rawId):Input::slugify($label);
        if ($id==='') $id='item_'.bin2hex(random_bytes(3));
        if (!isset($errors['listKey'])) {
            foreach ($this->baseEntries($listKey) as $base) if ($base->id===$id) $errors['id']='This id is reserved by the immutable base list.';
            foreach ($this->repo->forTenant($ctx->tenant->id) as $entry) {
                if ($entry->listKey===$listKey && $entry->id===$id) $errors['id']='A custom entry with this id already exists for this list.';
            }
        }
        if ($errors!==[]) throw HttpException::validation($errors);
        $entry=new DataListEntryDTO($id,$ctx->tenant->id,$listKey,$label,trim(Input::str($input,'description','')??''),true,false,$now,$now);
        $this->repo->save($entry); return $entry;
    }
    public function update(AuthContextDTO $ctx,string $listKey,string $id,array $input): DataListEntryDTO
    {
        $this->requireManage($ctx); $this->definition($listKey);
        $entry=$this->repo->find($ctx->tenant->id,$listKey,$id);
        if ($entry===null) throw HttpException::notFound('List entry not found or belongs to the immutable base list.','list_entry_not_found');
        $errors=[];
        if (Input::has($input,'label')) { $label=trim(Input::str($input,'label','')??''); if (mb_strlen($label)<1||mb_strlen($label)>100) $errors['label']='Label must be between 1 and 100 characters.'; else $entry->label=$label; }
        if (Input::has($input,'description')) $entry->description=trim(Input::str($input,'description','')??'');
        if (Input::has($input,'active')) $entry->active=Input::bool($input['active'],$entry->active);
        if ($errors!==[]) throw HttpException::validation($errors);
        $entry->updatedAt=Dates::now(); $this->repo->save($entry); return $entry;
    }
    public function deactivate(AuthContextDTO $ctx,string $listKey,string $id): DataListEntryDTO
    {
        return $this->update($ctx,$listKey,$id,['active'=>false]);
    }
    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'])) throw HttpException::forbidden('You do not have permission to manage option lists.');
    }
}
