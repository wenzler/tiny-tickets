<?php
declare(strict_types=1);
namespace TinyTickets\Services;
use TinyTickets\Contracts\SlaLevelRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SlaLevelDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
final class SlaLevelService
{
    public function __construct(private readonly SlaLevelRepositoryInterface $repo, private readonly ItsmConfig $config, private readonly ?DataListService $lists = null) {}
    /** @return SlaLevelDTO[] */
    public function listForTenant(string $tenantId): array {
        $existing=$this->repo->forTenant($tenantId);
        $environmentRows = $this->lists !== null
            ? $this->lists->optionsFor($tenantId, DataListService::ENVIRONMENTS)
            : array_map(fn(array $e)=>['id'=>(string)$e['id'],'label'=>(string)$e['label']], $this->config->environments());
        $environments = array_map(fn(array $e)=>$e['id'], $environmentRows);
        $envLabels = []; foreach($environmentRows as $e) $envLabels[$e['id']]=$e['label'];
        $all=$this->config->all(); $base=$all['slaBaseMinutes']??[]; $factors=$all['slaEnvironmentFactors']??[];
        $criticalities=$this->config->criticalityIds(); $now=Dates::now();
        $known = []; foreach($existing as $l) $known[$l->criticality.'|'.$l->environment]=true;
        $created = false;
        foreach($criticalities as $crit){
            $b=$base[$crit]??['response'=>120,'resolution'=>1440];
            foreach($environments as $env){
                if (isset($known[$crit.'|'.$env])) continue;
                $f=(float)($factors[$env]??1.0);
                $resp=max(5,(int)round((int)$b['response']*$f));
                $res=max(30,(int)round((int)$b['resolution']*$f));
                $avail=$crit==='critical'&&$env==='production'?'99.95% monthly':($crit==='critical'||($crit==='high'&&$env==='production')?'99.9% monthly':null);
                $label=$envLabels[$env]??$this->config->environmentLabel($env);
                $level=new SlaLevelDTO(Ids::new('sla'),$tenantId,ucfirst($crit).' - '.$label,$crit,$env,$resp,$res,$avail,$now,$now);
                $this->repo->save($level); $known[$crit.'|'.$env]=true; $created=true;
            }
        }
        return $created ? $this->repo->forTenant($tenantId) : $existing;
    }
    public function listFor(AuthContextDTO $ctx): array { return array_map(fn($l)=>$l->toArray(),$this->listForTenant($ctx->tenant->id)); }
    public function findFor(string $tenantId,string $criticality,string $environment): ?SlaLevelDTO {
        foreach($this->listForTenant($tenantId) as $l){ if($l->criticality===$criticality&&$l->environment===$environment) return $l; }
        return null;
    }
    public function update(AuthContextDTO $ctx,string $id,array $input): SlaLevelDTO {
        if(!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'])) throw HttpException::forbidden('You do not have permission to manage SLA levels.');
        $this->listForTenant($ctx->tenant->id);
        $level=$this->repo->find($ctx->tenant->id,$id); if($level===null) throw HttpException::notFound('SLA level not found.','sla_level_not_found');
        $errors=[];
        if(Input::has($input,'name')){ $name=trim(Input::str($input,'name','')??''); if(mb_strlen($name)<2||mb_strlen($name)>100) $errors['name']='Name must be between 2 and 100 characters.'; else $level->name=$name; }
        if(Input::has($input,'responseMinutes')){ $v=Input::int($input['responseMinutes'],$level->responseMinutes); if($v===null||$v<1||$v>525600) $errors['responseMinutes']='Enter minutes between 1 and 525600.'; else $level->responseMinutes=$v; }
        if(Input::has($input,'resolutionMinutes')){ $v=Input::int($input['resolutionMinutes'],$level->resolutionMinutes); if($v===null||$v<1||$v>525600) $errors['resolutionMinutes']='Enter minutes between 1 and 525600.'; else $level->resolutionMinutes=$v; }
        if(array_key_exists('availabilityTarget',$input)){ $v=trim((string)($input['availabilityTarget']??'')); if($v==='') $level->availabilityTarget=null; elseif($this->lists!==null && !$this->lists->isValid($ctx->tenant->id,'availability_targets',$v) && $level->availabilityTarget!==$v) $errors['availabilityTarget']='Select a valid availability target from the managed list.'; else $level->availabilityTarget=$v; }
        if($errors!==[]) throw HttpException::validation($errors);
        $level->updatedAt=Dates::now(); $this->repo->save($level); return $level;
    }
}
