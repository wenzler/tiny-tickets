<?php
declare(strict_types=1);
namespace TinyTickets\Services;
use TinyTickets\Contracts\AssetRepositoryInterface; use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface; use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface; use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface; use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO; use TinyTickets\Dto\ProblemDTO; use TinyTickets\Contracts\ProjectRepositoryInterface; use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates; use TinyTickets\Support\Ids; use TinyTickets\Support\Input; use TinyTickets\Support\ItsmConfig; use TinyTickets\Support\TableQuery;
final class ProblemService
{
    public function __construct(
        private readonly ProblemRepositoryInterface $problems, private readonly SequenceRepositoryInterface $sequences,
        private readonly AssetRepositoryInterface $assets, private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups, private readonly TicketRepositoryInterface $tickets,
        private readonly ChangeRepositoryInterface $changes, private readonly ItsmConfig $config,
        private readonly ?CategoryService $categories = null,
        private readonly ?CustomerService $customers = null,
        private readonly ?ProjectRepositoryInterface $projects = null,
        private readonly ?WorkItemRepositoryInterface $workItems = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
    ) {}

    private function allows(AuthContextDTO $ctx, string $operation, ?ProblemDTO $problem = null): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        return $this->authorization->can($ctx, 'problem', $operation, $problem !== null ? ProblemPolicies::problemObject($problem) : null);
    }

    private function problemVisible(AuthContextDTO $ctx, ProblemDTO $problem): bool
    {
        if ($this->authorization === null) {
            return true;
        }
        return $this->authorization->isVisible($ctx, 'problem', ProblemPolicies::problemObject($problem), 'read');
    }
    public function overview(AuthContextDTO $ctx, array $params = []): array {
        if(!$this->allows($ctx, 'read')) throw HttpException::forbidden('You do not have permission to view problems.');
        $openedByMe = ($params['openedBy'] ?? '') === 'me';
        $refs=$this->refs($ctx->tenant->id); $buckets=['open'=>[],'knownErrors'=>[],'past'=>[]];
        foreach($this->problems->forTenant($ctx->tenant->id) as $p){
            if($openedByMe && $p->createdById!==$ctx->user->id) continue;
            if (!$this->problemVisible($ctx, $p)) continue;
            $item=$this->transform($p,$refs,false,$ctx);
            if(in_array($p->status,['identified','investigating'],true)) $buckets['open'][]=$item;
            elseif($p->status==='known_error'){ $buckets['open'][]=$item; $buckets['knownErrors'][]=$item; }
            else $buckets['past'][]=$item;
        }
        $counts=['open'=>count($buckets['open']),'knownErrors'=>count($buckets['knownErrors']),'past'=>count($buckets['past'])];
        if(TableQuery::isTableRequest($params)){
            $bucket=(string)($params['bucket']??$params['tab']??'open');
            if($bucket==='known_errors') $bucket='knownErrors';
            if(!in_array($bucket,['open','knownErrors','past'],true)) $bucket='open';
            $page=TableQuery::apply($buckets[$bucket],$params,['reference','title','description','workaround','symptoms','priority','ownerName','status','assets'],['reference','title','priority','status','updatedAt','createdAt'],'updatedAt','desc');
            return ['counts'=>$counts,'bucket'=>$bucket,'total'=>$page['total'],'rows'=>$page['rows']];
        }
        return ['open'=>$buckets['open'],'knownErrors'=>$buckets['knownErrors'],'past'=>$buckets['past'],'counts'=>$counts];
    }
    public function show(AuthContextDTO $ctx,string $id): array {
        if(!$this->allows($ctx, 'read')) throw HttpException::forbidden('You do not have permission to view problems.');
        $p=$this->findOrFail($ctx,$id);
        if (!$this->problemVisible($ctx, $p)) throw HttpException::notFound('Problem not found.','problem_not_found');
        $data=$this->transform($p,$this->refs($ctx->tenant->id),true,$ctx);
        $data['linkedIncidents']=[]; foreach($p->incidentIds as $tid){ $t=$this->tickets->find($ctx->tenant->id,$tid); if($t!==null) $data['linkedIncidents'][]=['id'=>$t->id,'reference'=>$t->number,'title'=>$t->title,'status'=>$t->status]; }
        $data['linkedChanges']=[]; foreach($p->changeIds as $cid){ $c=$this->changes->find($ctx->tenant->id,$cid); if($c!==null) $data['linkedChanges'][]=['id'=>$c->id,'reference'=>$c->reference,'title'=>$c->title,'status'=>$c->status]; }
        return $data;
    }
    public function create(AuthContextDTO $ctx,array $input): ProblemDTO {
        if(!$this->allows($ctx, 'create')) throw HttpException::forbidden('You do not have permission to create problems.');
        $now=Dates::now(); $errors=[]; $clean=$this->validate($ctx,$input,null,$errors); if($errors!==[]) throw HttpException::validation($errors);
        $p=new ProblemDTO(Ids::new('prb'),$ctx->tenant->id,$this->sequences->nextProblemNumber($ctx->tenant->id),$clean['title'],$clean['description'],$clean['category'],$clean['priority'],'identified',$clean['ownerId'],$clean['supportGroupId'],$clean['assetIds'],$clean['incidentIds'],$clean['changeIds'],$clean['symptoms'],$clean['workaround'],$clean['rootCause'],$clean['resolutionNotes'],$ctx->user->id,null,null,null,null,[],$now,$now,false,$clean['customerOrganisationId'],$clean['contractId'],$clean['projectId'],$clean['workItemId']);
        $this->event($p,'problem_created',$ctx,'Problem created.',$now); $this->problems->save($p);
        $this->events?->emit($ctx, 'tiny_tickets', 'problem.created', ['problemId' => $p->id, 'reference' => $p->reference, 'status' => $p->status, 'priority' => $p->priority, 'category' => $p->category, 'assetIds' => $p->assetIds], 'problem.created:' . $p->id);
        return $p;
    }
    public function update(AuthContextDTO $ctx,string $id,array $input): ProblemDTO {
        if(!$this->allows($ctx, 'manage')) throw HttpException::forbidden('You do not have permission to manage problems.');
        $p=$this->findOrFail($ctx,$id); if($p->archived) throw HttpException::conflict('Archived problems are read-only.','record_archived'); if(in_array($p->status,['closed','cancelled'],true)) throw HttpException::conflict('Closed or cancelled problems cannot be edited.','problem_not_editable');
        $raw=array_merge($p->toArray(),$input); $errors=[]; $clean=$this->validate($ctx,$raw,$p,$errors); if($errors!==[]) throw HttpException::validation($errors);
        $p->title=$clean['title']; $p->description=$clean['description']; $p->category=$clean['category']; $p->priority=$clean['priority']; $p->ownerId=$clean['ownerId']; $p->supportGroupId=$clean['supportGroupId']; $p->assetIds=$clean['assetIds']; $p->incidentIds=$clean['incidentIds']; $p->changeIds=$clean['changeIds']; $p->symptoms=$clean['symptoms']; $p->workaround=$clean['workaround']; $p->rootCause=$clean['rootCause']; $p->resolutionNotes=$clean['resolutionNotes']; $p->customerOrganisationId=$clean['customerOrganisationId']; $p->contractId=$clean['contractId']; $p->projectId=$clean['projectId']; $p->workItemId=$clean['workItemId'];
        $now=Dates::now(); $p->updatedAt=$now; $this->event($p,'problem_updated',$ctx,'Problem updated.',$now); $this->problems->save($p);
        $this->events?->emit($ctx, 'tiny_tickets', 'problem.updated', ['problemId' => $p->id, 'reference' => $p->reference, 'status' => $p->status, 'priority' => $p->priority, 'category' => $p->category, 'assetIds' => $p->assetIds], 'problem.updated:' . $p->id . ':' . $p->updatedAt);
        return $p;
    }
    public function transition(AuthContextDTO $ctx,string $id,array $input): ProblemDTO {
        if(!$this->allows($ctx, 'manage')) throw HttpException::forbidden('You do not have permission to manage problems.');
        $p=$this->findOrFail($ctx,$id); if($p->archived) throw HttpException::conflict('Archived problems are read-only.','record_archived'); $action=strtolower(trim((string)($input['action']??''))); $now=Dates::now(); $reason=trim((string)($input['reason']??''));
        $set = function(string $status,string $msg,string $type='problem_transitioned') use (&$p,$ctx,$now): void { $p->status=$status; $p->updatedAt=$now; $this->event($p,$type,$ctx,$msg,$now); };
        switch($action){
            case 'investigate': if($p->status!=='identified') throw HttpException::conflict('Only identified problems can start investigation.','problem_invalid_transition'); $set('investigating','Problem investigation started.'); break;
            case 'known_error':
                if(!in_array($p->status,['identified','investigating'],true)) throw HttpException::conflict('Known error can only be declared during investigation.','problem_invalid_transition');
                if(trim((string)($input['workaround']??$p->workaround))==='') throw HttpException::validation(['workaround'=>'A workaround is required to declare a known error.']);
                if(isset($input['workaround'])) $p->workaround=trim((string)$input['workaround']); $p->knownErrorAt=$now; $set('known_error','Declared a known error with a published workaround.','problem_known_error'); break;
            case 'resolve':
                if(!in_array($p->status,['investigating','known_error'],true)) throw HttpException::conflict('Only investigating or known-error problems can be resolved.','problem_invalid_transition');
                if(isset($input['rootCause'])) $p->rootCause=trim((string)$input['rootCause']); if(isset($input['resolutionNotes'])) $p->resolutionNotes=trim((string)$input['resolutionNotes']);
                if($p->rootCause==='' || $p->resolutionNotes==='') throw HttpException::validation(['rootCause'=>'Root cause and resolution notes are required to resolve a problem.','resolutionNotes'=>'Enter resolution notes.']);
                $p->resolvedAt=$now; $set('resolved','Problem resolved.','problem_resolved'); break;
            case 'close':
                if(!$this->allows($ctx, 'close_capability')) throw HttpException::forbidden('Only problem managers can close problems.');
                if($p->status!=='resolved') throw HttpException::conflict('Only resolved problems can be closed.','problem_invalid_transition');
                $p->closedAt=$now; $set('closed','Problem closed.','problem_closed'); break;
            case 'reopen':
                if(!in_array($p->status,['resolved','closed','known_error'],true)) throw HttpException::conflict('This problem cannot be reopened.','problem_invalid_transition');
                $p->resolvedAt=null; $p->closedAt=null; $set('investigating','Problem reopened for further investigation.','problem_reopened'); break;
            case 'cancel':
                if(in_array($p->status,['closed','cancelled'],true)) throw HttpException::conflict('This problem cannot be cancelled.','problem_invalid_transition');
                if(mb_strlen($reason)<3) throw HttpException::validation(['reason'=>'Enter a cancellation reason (at least 3 characters).']);
                $p->cancelledAt=$now; $set('cancelled','Problem cancelled. Reason: '.$reason,'problem_cancelled'); break;
            default: throw HttpException::validation(['action'=>'Select a valid problem action.']);
        }
        $this->problems->save($p);
        $this->events?->emit($ctx, 'tiny_tickets', 'problem.updated', ['problemId' => $p->id, 'reference' => $p->reference, 'status' => $p->status, 'priority' => $p->priority, 'category' => $p->category, 'assetIds' => $p->assetIds], 'problem.updated:' . $p->id . ':' . $p->updatedAt);
        return $p;
    }
    private function findOrFail(AuthContextDTO $ctx,string $id): ProblemDTO { $p=$this->problems->find($ctx->tenant->id,$id); if($p===null) throw HttpException::notFound('Problem not found.','problem_not_found'); return $p; }
    private function validate(AuthContextDTO $ctx,array $raw,?ProblemDTO $existing,array &$errors): array {
        $str=function(string $k,int $min,int $max,bool $req=false) use(&$raw,&$errors): string { $v=trim((string)($raw[$k]??'')); if($req&&$v==='') $errors[$k]='This field is required.'; elseif($v!==''&&(mb_strlen($v)<$min||mb_strlen($v)>$max)) $errors[$k]="Must be between {$min} and {$max} characters."; return $v; };
        $title=$str('title',5,160,true); $description=$str('description',10,5000,true);
        $category=trim((string)($raw['category']??'other')); if($this->categories!==null ? !$this->categories->isValid($ctx->tenant->id,'problem',$category) : !in_array($category,array_column($this->config->all()['problemCategories']??[],'id'),true)) $category='other';
        $priority=trim((string)($raw['priority']??'medium')); if($this->config->priority($priority)===null) $errors['priority']='Select a valid priority.';
        $ownerId=trim((string)($raw['ownerId']??'')); if($ownerId!==''){ $u=$this->users->findById($ownerId); if($u===null||$u->tenantId!==$ctx->tenant->id) $errors['ownerId']='Select a user from this tenant.'; }
        $groupId=trim((string)($raw['supportGroupId']??'')); if($groupId!==''&&$this->groups->find($ctx->tenant->id,$groupId)===null) $errors['supportGroupId']='Select a support group from this tenant.';
        $assetIds=Input::stringList($raw['assetIds']??[]); foreach($assetIds as $id){ if($this->assets->find($ctx->tenant->id,$id)===null){ $errors['assetIds']='One or more configuration items do not exist in this tenant.'; break; } }
        $incidentIds=Input::stringList($raw['incidentIds']??[]); foreach($incidentIds as $id){ if($this->tickets->find($ctx->tenant->id,$id)===null){ $errors['incidentIds']='One or more incidents do not exist in this tenant.'; break; } }
        $changeIds=Input::stringList($raw['changeIds']??[]); foreach($changeIds as $id){ if($this->changes->find($ctx->tenant->id,$id)===null){ $errors['changeIds']='One or more changes do not exist in this tenant.'; break; } }
        $customerOrgId=trim((string)($raw['customerOrganisationId']??''))?:null; $contractId=trim((string)($raw['contractId']??''))?:null;
        if($this->customers!==null){ if($customerOrgId!==null&&$this->customers->findOrganisation($ctx->tenant->id,$customerOrgId)===null) $errors['customerOrganisationId']='Select a customer organisation in this tenant.'; if($contractId!==null){ $c=$this->customers->findContract($ctx->tenant->id,$contractId); if($c===null) $errors['contractId']='Select a contract in this tenant.'; elseif($customerOrgId!==null&&$c->organisationId!==$customerOrgId) $errors['contractId']='The selected contract does not belong to the selected customer organisation.'; elseif($customerOrgId===null) $customerOrgId=$c->organisationId; } } else { $customerOrgId=null; $contractId=null; }
        $projectId=trim((string)($raw['projectId']??''))?:null; $workItemId=trim((string)($raw['workItemId']??''))?:null;
        if($projectId!==null && $this->projects!==null && $this->projects->find($ctx->tenant->id,$projectId)===null){ $errors['projectId']='Select a project from this tenant.'; $projectId=null; }
        if($workItemId!==null && $this->workItems!==null){ $wi=$this->workItems->find($ctx->tenant->id,$workItemId); if($wi===null){ $errors['workItemId']='Select a project work item from this tenant.'; $workItemId=null; } elseif($projectId!==null && $wi->projectId!==$projectId){ $errors['workItemId']='The selected work item does not belong to the selected project.'; $workItemId=null; } elseif($projectId===null){ $projectId=$wi->projectId; } }
        if($projectId===null) $workItemId=null;
        return ['title'=>$title,'description'=>$description,'category'=>$category,'priority'=>$priority,'ownerId'=>$ownerId!==''?$ownerId:null,'supportGroupId'=>$groupId!==''?$groupId:null,'assetIds'=>$assetIds,'incidentIds'=>$incidentIds,'changeIds'=>$changeIds,'symptoms'=>$str('symptoms',0,4000),'workaround'=>$str('workaround',0,4000),'rootCause'=>$str('rootCause',0,4000),'resolutionNotes'=>$str('resolutionNotes',0,4000),'customerOrganisationId'=>$customerOrgId,'contractId'=>$contractId,'projectId'=>$projectId,'workItemId'=>$workItemId];
    }
    private function refs(string $tenantId): array { $u=[]; foreach($this->users->forTenant($tenantId) as $x) $u[$x->id]=$x; $a=[]; foreach($this->assets->forTenant($tenantId) as $x) $a[$x->id]=$x; return ['usersById'=>$u,'assetsById'=>$a]; }
    private function transform(ProblemDTO $p,array $refs,bool $detail=false,?AuthContextDTO $ctx=null): array {
        $assets=[]; foreach($p->assetIds as $id){ $a=$refs['assetsById'][$id]??null; if($a!==null) $assets[]=['id'=>$a->id,'ciNumber'=>$a->ciNumber,'name'=>$a->name]; }
        $data=['id'=>$p->id,'reference'=>$p->reference,'title'=>$p->title,'description'=>$p->description,'category'=>$p->category,'priority'=>$p->priority,'status'=>$p->status,'ownerId'=>$p->ownerId,'ownerName'=>$p->ownerId!==null?($refs['usersById'][$p->ownerId]?->name??null):null,'supportGroupId'=>$p->supportGroupId,'assetIds'=>$p->assetIds,'assets'=>$assets,'incidentIds'=>$p->incidentIds,'changeIds'=>$p->changeIds,'isKnownError'=>$p->status==='known_error','workaround'=>$p->workaround,'symptoms'=>$p->symptoms,'knownErrorAt'=>$p->knownErrorAt,'resolvedAt'=>$p->resolvedAt,'closedAt'=>$p->closedAt,'createdAt'=>$p->createdAt,'updatedAt'=>$p->updatedAt,'archived'=>$p->archived,'customerOrganisationId'=>$p->customerOrganisationId,'contractId'=>$p->contractId,'projectId'=>$p->projectId,'workItemId'=>$p->workItemId];
        if ($ctx !== null) {
            $access = $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'problem', ProblemPolicies::problemObject($p), ProblemPolicies::ACCESS_OPERATIONS)
                : ['read' => true, 'create' => false, 'update' => false, 'close' => false, 'upload_attachment' => false, 'delete_attachment' => false];
            $data['access'] = $access;
            if ($detail) {
                $data['permissions'] = [
                    'canEdit' => (bool) ($access['update'] ?? false),
                    'canClose' => (bool) ($access['close'] ?? false),
                    'canTransition' => $this->allows($ctx, 'manage'),
                ];
            }
        }
        if($detail){ $data['rootCause']=$p->rootCause; $data['resolutionNotes']=$p->resolutionNotes; $data['events']=array_map(fn($e)=>$e->toArray(),$p->events); }
        return $data;
    }
    private function event(ProblemDTO $p,string $type,AuthContextDTO $ctx,string $msg,string $at): void { $p->events[]=new TimelineEventDTO(Ids::new('evt'),$type,$at,$ctx->user->id,$ctx->user->name,TimelineEventDTO::VISIBILITY_INTERNAL,$msg,[]); }
}
