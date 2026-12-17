<?php
declare(strict_types=1);
namespace TinyTickets\Services;
use TinyTickets\Contracts\AssetRepositoryInterface; use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\KnowledgeRepositoryInterface; use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface; use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO; use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Support\Dates;
final class ReportingService
{
    public function __construct(
        private readonly AssetRepositoryInterface $assets, private readonly TicketRepositoryInterface $tickets,
        private readonly ChangeRepositoryInterface $changes, private readonly ProblemRepositoryInterface $problems,
        private readonly ServiceRequestRepositoryInterface $serviceRequests, private readonly KnowledgeRepositoryInterface $knowledge,
        private readonly SlaLevelService $slaLevels,
        private readonly ?VulnerabilityService $vulnerabilities = null,
        private readonly ?FeedbackRepositoryInterface $feedback = null,
    ) {}

    /** @param array<int,\TinyTickets\Dto\FeedbackDTO> $items */
    private function summarizeFeedback(array $items): array {
        $scores=[]; $byScore=[1=>0,2=>0,3=>0,4=>0,5=>0]; $pending=0; $responses=0;
        foreach($items as $f){
            if($f->status==='submitted' && $f->score!==null){ $scores[]=$f->score; $byScore[$f->score]=($byScore[$f->score]??0)+1; $responses++; }
            else { $pending++; }
        }
        $count=count($scores);
        return ['total'=>count($items),'responses'=>$responses,'pending'=>$pending,'averageScore'=>$count>0?round(array_sum($scores)/$count,2):null,'satisfactionPercent'=>$count>0?(int)round((($byScore[4]+$byScore[5])/$count)*100):null,'byScore'=>$byScore];
    }
    public function serviceOwnerReport(AuthContextDTO $ctx): array {
        $tenantId=$ctx->tenant->id; $userId=$ctx->user->id;
        $allAssets=$this->assets->forTenant($tenantId);
        $owned=array_values(array_filter($allAssets,fn($a)=>$a->ownerId===$userId));
        $ownedById=[]; foreach($owned as $a) $ownedById[$a->id]=$a;
        $now=Dates::now(); $today=substr($now,0,10); $in90=gmdate('Y-m-d',strtotime($today.' +90 days'));
        $health=['refreshDue'=>[],'eol'=>[],'vendorSupport'=>[],'compliance'=>[]];
        $soon=static function(?string $date) use($today,$in90): ?array { if($date===null||$date==='') return null; $days=(int)floor((strtotime($date.' 00:00:00 UTC')-strtotime($today.' 00:00:00 UTC'))/86400); if($days<=90) return ['daysUntil'=>$days,'overdue'=>$days<0,'dueSoon'=>$days>=0]; return null; };
        foreach($owned as $a){
            $base=['id'=>$a->id,'ciNumber'=>$a->ciNumber,'name'=>$a->name,'type'=>$a->type,'criticality'=>$a->criticality,'environment'=>$a->environment];
            foreach(['refreshDate'=>'refreshDue','endOfSupportDate'=>'eol','vendorSupportEndDate'=>'vendorSupport','complianceExpiry'=>'compliance'] as $field=>$bucket){ $d=$a->$field; $info=$d!==null?$soon($d):null; if($info!==null) $health[$bucket][]=$base+['date'=>$d]+$info; }
            if($a->complianceStatus==='non_compliant') $health['compliance'][]=$base+['date'=>$a->complianceExpiry,'daysUntil'=>null,'overdue'=>true,'status'=>$a->complianceStatus];
        }
        foreach($health as &$rows){ usort($rows,fn($x,$y)=>strcmp((string)($x['date']??'9999'),(string)($y['date']??'9999'))); } unset($rows);
        $ticketResult=$this->tickets->search(new TicketFilterDTO(tenantId:$tenantId,scope:'all',archiveScope:'include'),0,1_000_000);
        $allTickets=$ticketResult->items;
        $allFeedback=$this->feedback!==null ? $this->feedback->forTenant($tenantId) : [];
        $ticketAssetIds=[]; foreach($allTickets as $t) $ticketAssetIds[$t->id]=$t->assetIds;
        $allChanges=$this->changes->forTenant($tenantId); $allProblems=$this->problems->forTenant($tenantId); $allRequests=$this->serviceRequests->forTenant($tenantId); $allKnowledge=$this->knowledge->forTenant($tenantId);
        $currentYear=(int)gmdate('Y',strtotime($now)); $lastYear=$currentYear-1;
        $services=[]; $ownedServiceIds=[]; $backlog=['incidents'=>[],'changes'=>[],'problems'=>[],'serviceRequests'=>[]]; $backlogSeen=['incidents'=>[],'changes'=>[],'problems'=>[],'serviceRequests'=>[]];
        $addBacklog = static function(string $key, array $row) use (&$backlog, &$backlogSeen): void { if (isset($backlogSeen[$key][$row['id']])) return; $backlogSeen[$key][$row['id']]=true; $backlog[$key][]=$row; };
        $assetById=[]; foreach($allAssets as $a) $assetById[$a->id]=$a;
        $dependencyClosure=static function(array $startIds) use($assetById): array { $ids=[]; $queue=$startIds; while($queue){ $id=array_shift($queue); if(!is_string($id)||isset($ids[$id])||!isset($assetById[$id])) continue; $ids[$id]=true; foreach($assetById[$id]->dependsOnIds as $dep) $queue[]=$dep; } return $ids; };
        $allFindings=$this->vulnerabilities!==null ? $this->vulnerabilities->findingsForTenant($tenantId) : [];
        $ownedClosure=$dependencyClosure(array_map(static fn($a)=>$a->id,$owned));
        $scopedFindings=array_values(array_filter($allFindings,static fn(array $f): bool => isset($ownedClosure[$f['asset']['id']])));
        $openTicketStatuses=['new','assigned','in_progress','on_hold'];
        foreach($owned as $asset){
            if($asset->type==='service'){
                $ownedServiceIds[]=$asset->id;
                $sla=$this->slaLevels->findFor($tenantId,$asset->criticality,$asset->environment);
                $linked=array_values(array_filter($allTickets,fn($t)=>in_array($asset->id,$t->assetIds,true)));
                $stats=[];
                foreach([$lastYear,$currentYear] as $year){
                    $rows=array_values(array_filter($linked,fn($t)=>(int)substr($t->createdAt,0,4)===$year));
                    $responseTotal=0;$responseMet=0;$resolutionTotal=0;$resolutionMet=0;$resolved=0;$breached=0;
                    foreach($rows as $t){
                        if($t->sla->firstResponseAt!==null){ $responseTotal++; if($t->sla->firstResponseAt<=$t->sla->responseDueAt) $responseMet++; }
                        if($t->resolvedAt!==null){ $resolved++; $resolutionTotal++; if($t->resolvedAt<=$t->sla->resolutionDueAt) $resolutionMet++; } elseif(Dates::isPast($t->sla->resolutionDueAt,$now)) $breached++;
                    }
                    $stats[(string)$year]=['total'=>count($rows),'open'=>count(array_filter($rows,fn($t)=>in_array($t->status,$openTicketStatuses,true))),'resolved'=>$resolved,'breached'=>$breached,'responseCompliance'=>$responseTotal>0?(int)round($responseMet/$responseTotal*100):null,'resolutionCompliance'=>$resolutionTotal>0?(int)round($resolutionMet/$resolutionTotal*100):null,'responseMet'=>$responseMet,'responseTotal'=>$responseTotal,'resolutionMet'=>$resolutionMet,'resolutionTotal'=>$resolutionTotal];
                }
                $publishedKb=array_values(array_filter($allKnowledge,fn($k)=>$k->status==='published'&&in_array($asset->id,$k->assetIds,true)));
                $draftKb=array_values(array_filter($allKnowledge,fn($k)=>in_array($k->status,['draft','in_review'],true)&&in_array($asset->id,$k->assetIds,true)));
                $serviceChanges=array_values(array_filter($allChanges,fn($c)=>in_array($asset->id,$c->assetIds,true)));
                $activeChanges=array_values(array_filter($serviceChanges,fn($c)=>in_array($c->status,['draft','submitted','approved','in_progress'],true)));
                $problemsAffecting=array_values(array_filter($allProblems,fn($p)=>in_array($asset->id,$p->assetIds,true)&&!in_array($p->status,['closed','cancelled'],true)));
                $requestsAffecting=array_values(array_filter($allRequests,fn($r)=>in_array($asset->id,$r->assetIds,true)&&!in_array($r->status,['fulfilled','rejected','cancelled'],true)));
                $openIncidents=array_values(array_filter($linked,fn($t)=>in_array($t->status,$openTicketStatuses,true)));
                $serviceClosure=$dependencyClosure([$asset->id]);
                $serviceFindings=array_values(array_filter($allFindings,static fn(array $f): bool => isset($serviceClosure[$f['asset']['id']])));
                $linkedTicketIds=[]; foreach($linked as $t) $linkedTicketIds[$t->id]=true;
                $serviceFeedback=array_values(array_filter($allFeedback,static fn($f): bool => isset($linkedTicketIds[$f->ticketId])));
                $services[]=['id'=>$asset->id,'satisfaction'=>$this->summarizeFeedback($serviceFeedback),'ciNumber'=>$asset->ciNumber,'name'=>$asset->name,'criticality'=>$asset->criticality,'environment'=>$asset->environment,'slaLevel'=>$sla?->toArray(),'years'=>$stats,'trend'=>['lastYear'=>$lastYear,'currentYear'=>$currentYear,'totalDelta'=>$stats[(string)$currentYear]['total']-$stats[(string)$lastYear]['total'],'resolutionComplianceDelta'=>($stats[(string)$currentYear]['resolutionCompliance']??0)-($stats[(string)$lastYear]['resolutionCompliance']??0)],'kcs'=>['publishedCount'=>count($publishedKb),'published'=>array_map(fn($k)=>['id'=>$k->id,'reference'=>$k->reference,'title'=>$k->title],$publishedKb),'missingCoverage'=>count($publishedKb)===0,'draftCount'=>count($draftKb)],'counts'=>['incidents'=>$linked,'openIncidents'=>count($openIncidents),'activeChanges'=>count($activeChanges),'openProblems'=>count($problemsAffecting),'openServiceRequests'=>count($requestsAffecting)],'vulnerabilities'=>['summary'=>$this->vulnerabilities!==null?$this->vulnerabilities->summarize($serviceFindings):['total'=>0,'bySeverity'=>['critical'=>0,'high'=>0,'medium'=>0,'low'=>0,'unknown'=>0],'affectedCiCount'=>0],'findings'=>$serviceFindings]];
                foreach($openIncidents as $t) $addBacklog('incidents',['id'=>$t->id,'reference'=>$t->number,'title'=>$t->title,'status'=>$t->status,'service'=>$asset->ciNumber]);
                foreach($activeChanges as $c) $addBacklog('changes',['id'=>$c->id,'reference'=>$c->reference,'title'=>$c->title,'status'=>$c->status,'service'=>$asset->ciNumber]);
                foreach($problemsAffecting as $p) $addBacklog('problems',['id'=>$p->id,'reference'=>$p->reference,'title'=>$p->title,'status'=>$p->status,'service'=>$asset->ciNumber]);
                foreach($requestsAffecting as $r) $addBacklog('serviceRequests',['id'=>$r->id,'reference'=>$r->reference,'title'=>$r->title,'status'=>$r->status,'service'=>$asset->ciNumber]);
            }
        }
        $ownedAssetIds=[]; foreach($owned as $a) $ownedAssetIds[$a->id]=true;
        $ownedFeedback=array_values(array_filter($allFeedback,static function($f) use ($ownedAssetIds,$ticketAssetIds): bool {
            foreach(($ticketAssetIds[$f->ticketId]??[]) as $aid) if(isset($ownedAssetIds[$aid])) return true;
            return false;
        }));
        return [
            'generatedAt'=>$now,'owner'=>['id'=>$ctx->user->id,'name'=>$ctx->user->name],
            'satisfaction'=>$this->summarizeFeedback($ownedFeedback),
            'ownedCiCount'=>count($owned),'ownedServiceCount'=>count($services),
            'ownedStuff'=>array_map(fn($a)=>['id'=>$a->id,'ciNumber'=>$a->ciNumber,'name'=>$a->name,'type'=>$a->type,'criticality'=>$a->criticality,'environment'=>$a->environment,'lifecycleStatus'=>$a->lifecycleStatus],$owned),
            'cmdbHealth'=>$health,
            'services'=>$services,
            'kcsMissingCoverage'=>array_values(array_map(fn($s)=>['id'=>$s['id'],'ciNumber'=>$s['ciNumber'],'name'=>$s['name']],array_filter($services,fn($s)=>$s['kcs']['missingCoverage']))),
            'backlog'=>array_merge(['counts'=>['incidents'=>count($backlog['incidents']),'changes'=>count($backlog['changes']),'problems'=>count($backlog['problems']),'serviceRequests'=>count($backlog['serviceRequests'])]],$backlog),
            'vulnerabilities'=>['summary'=>$this->vulnerabilities!==null?$this->vulnerabilities->summarize($scopedFindings):['total'=>0,'bySeverity'=>['critical'=>0,'high'=>0,'medium'=>0,'low'=>0,'unknown'=>0],'affectedCiCount'=>0],'findings'=>$scopedFindings,'importedCount'=>$this->vulnerabilities!==null?$this->vulnerabilities->countForTenant($tenantId):0],
        ];
    }
}
