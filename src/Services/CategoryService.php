<?php
declare(strict_types=1);
namespace TinyTickets\Services;
use TinyTickets\Contracts\CategoryRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CategoryDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
final class CategoryService
{
    public const OBJECT_TYPES=['incident','change','asset','problem','service_request','knowledge'];
    public function __construct(private readonly CategoryRepositoryInterface $repo, private readonly ItsmConfig $config) {}
    /** @return string[] */
    public function objectTypes(): array { return self::OBJECT_TYPES; }
    /** @return array<int, array{id:string,label:string,description:string,base:bool,active:bool}> */
    public function baseCategories(string $objectType): array {
        $all=$this->config->all();
        $raw = match($objectType){
            'incident' => array_map(fn($c)=>['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>'Incident category'],$all['categories']??[]),
            'change' => array_map(fn($c)=>['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>'Change category'],$all['changeCategories']??[]),
            'asset' => array_map(fn($c)=>['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>'CI category'],$all['assetCategories']??[]),
            'problem' => array_map(fn($c)=>['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>'Problem category'],$all['problemCategories']??[]),
            'service_request' => array_map(fn($c)=>['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>'Service request category'],$all['serviceRequestCategories']??[]),
            'knowledge' => array_map(fn($c)=>['id'=>(string)$c['id'],'label'=>(string)$c['label'],'description'=>'Knowledge category'],$all['knowledgeCategories']??[]),
            default => [],
        };
        return array_map(fn($r)=>$r+['base'=>true,'active'=>true],$raw);
    }
    /** @return array<int, array{id:string,label:string,description:string,base:bool,active:bool}> */
    public function listFor(AuthContextDTO $ctx, string $objectType, bool $includeInactive=false): array {
        if(!in_array($objectType,self::OBJECT_TYPES,true)) throw HttpException::validation(['objectType'=>'Select a valid object type.']);
        $rows=$this->baseCategories($objectType);
        foreach($this->repo->forTenant($ctx->tenant->id) as $c){
            if($c->objectType!==$objectType || (!$includeInactive && !$c->active)) continue;
            $rows[]=['id'=>$c->id,'label'=>$c->label,'description'=>$c->description,'base'=>false,'active'=>$c->active,'custom'=>true];
        }
        return $rows;
    }
    public function isValid(string $tenantId,string $objectType,string $id): bool {
        foreach($this->baseCategories($objectType) as $b){ if($b['id']===$id) return true; }
        foreach($this->repo->forTenant($tenantId) as $c){ if($c->objectType===$objectType&&$c->active&&$c->id===$id) return true; }
        return false;
    }
    /** @return array<int, array{id:string,label:string}> */
    public function optionsFor(string $tenantId,string $objectType): array {
        $rows=[]; foreach($this->baseCategories($objectType) as $b) $rows[$b['id']]=['id'=>$b['id'],'label'=>$b['label']];
        foreach($this->repo->forTenant($tenantId) as $c){ if($c->objectType===$objectType && $c->active) $rows[$c->id]=['id'=>$c->id,'label'=>$c->label]; }
        return array_values($rows);
    }
    public function labelFor(string $tenantId,string $objectType,string $id): string {
        foreach($this->baseCategories($objectType) as $b){ if($b['id']===$id) return $b['label']; }
        foreach($this->repo->forTenant($tenantId) as $c){ if($c->objectType===$objectType && $c->id===$id) return $c->label; }
        return $id;
    }
    public function create(AuthContextDTO $ctx,array $input): CategoryDTO {
        $this->requireManage($ctx);
        $now=Dates::now(); $errors=[];
        $objectType=trim(Input::str($input,'objectType','')??'');
        if(!in_array($objectType,self::OBJECT_TYPES,true)) $errors['objectType']='Select a valid object type.';
        $label=trim(Input::str($input,'label','')??'');
        if(mb_strlen($label)<2||mb_strlen($label)>80) $errors['label']='Label must be between 2 and 80 characters.';
        $rawId=strtolower(trim(Input::str($input,'id','')??''));
        $id=$rawId!==''?Input::slugify($rawId):Input::slugify($label);
        if($id==='') $id='cat_'.bin2hex(random_bytes(4));
        if(in_array($objectType,self::OBJECT_TYPES,true)){
            foreach($this->baseCategories($objectType) as $b){ if($b['id']===$id) $errors['id']='This id is reserved by the immutable base category set.'; }
            foreach($this->repo->forTenant($ctx->tenant->id) as $c){ if($c->objectType===$objectType && $c->id===$id) $errors['id']='A custom category with this id already exists for this object type.'; }
        }
        if($errors!==[]) throw HttpException::validation($errors);
        $cat=new CategoryDTO($id,$ctx->tenant->id,$objectType,$label,trim(Input::str($input,'description','')??''),true,false,$now,$now);
        $this->repo->save($cat); return $cat;
    }
    public function update(AuthContextDTO $ctx,string $id,array $input): CategoryDTO {
        $this->requireManage($ctx); $cat=$this->repo->find($ctx->tenant->id,$id);
        if($cat===null) throw HttpException::notFound('Category not found or belongs to the immutable base set.','category_not_found');
        $errors=[]; if(Input::has($input,'label')){ $label=trim(Input::str($input,'label','')??''); if(mb_strlen($label)<2||mb_strlen($label)>80) $errors['label']='Label must be between 2 and 80 characters.'; else $cat->label=$label; }
        if(Input::has($input,'description')) $cat->description=trim(Input::str($input,'description','')??'');
        if(Input::has($input,'active')) $cat->active=Input::bool($input['active'],$cat->active);
        if($errors!==[]) throw HttpException::validation($errors);
        $cat->updatedAt=Dates::now(); $this->repo->save($cat); return $cat;
    }
    public function deactivate(AuthContextDTO $ctx,string $id): CategoryDTO { return $this->update($ctx,$id,['active'=>false]); }
    private function requireManage(AuthContextDTO $ctx): void { if(!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'])) throw HttpException::forbidden('You do not have permission to manage categories.'); }
}
