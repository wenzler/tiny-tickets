<?php
declare(strict_types=1);
namespace TinyTickets\Dto;
final class ProblemDTO
{
    /** @param string[] $assetIds @param string[] $incidentIds @param string[] $changeIds @param TimelineEventDTO[] $events */
    public function __construct(
        public string $id, public string $tenantId, public string $reference,
        public string $title, public string $description, public string $category,
        public string $priority, public string $status, public ?string $ownerId,
        public ?string $supportGroupId, public array $assetIds, public array $incidentIds,
        public array $changeIds, public string $symptoms, public string $workaround,
        public string $rootCause, public string $resolutionNotes, public string $createdById,
        public ?string $knownErrorAt, public ?string $resolvedAt, public ?string $closedAt,
        public ?string $cancelledAt, public array $events, public string $createdAt, public string $updatedAt,
        public bool $archived = false,
        public ?string $customerOrganisationId = null, public ?string $contractId = null,
        public ?string $projectId = null, public ?string $workItemId = null,
    ) {}
    public static function fromArray(array $d): self {
        $ev=[]; foreach(($d['events']??[]) as $e){ if(is_array($e)) $ev[]=TimelineEventDTO::fromArray($e); }
        $list=static function($raw): array { $o=[]; foreach(($raw??[]) as $v){ if(is_string($v)&&$v!==''&&!in_array($v,$o,true)) $o[]=$v; } return $o; };
        $n=static fn($k)=>isset($d[$k])&&$d[$k]!==''?(string)$d[$k]:null;
        return new self((string)($d['id']??''),(string)($d['tenantId']??''),(string)($d['reference']??''),(string)($d['title']??''),(string)($d['description']??''),(string)($d['category']??'other'),(string)($d['priority']??'medium'),(string)($d['status']??'identified'),$n('ownerId'),$n('supportGroupId'),$list($d['assetIds']??[]),$list($d['incidentIds']??[]),$list($d['changeIds']??[]),(string)($d['symptoms']??''),(string)($d['workaround']??''),(string)($d['rootCause']??''),(string)($d['resolutionNotes']??''),(string)($d['createdById']??''),$n('knownErrorAt'),$n('resolvedAt'),$n('closedAt'),$n('cancelledAt'),$ev,(string)($d['createdAt']??''),(string)($d['updatedAt']??''),(bool)($d['archived']??false),
            isset($d['customerOrganisationId'])&&$d['customerOrganisationId']!==''?(string)$d['customerOrganisationId']:null,
            isset($d['contractId'])&&$d['contractId']!==''?(string)$d['contractId']:null,
            isset($d['projectId'])&&$d['projectId']!==''?(string)$d['projectId']:null,
            isset($d['workItemId'])&&$d['workItemId']!==''?(string)$d['workItemId']:null);
    }
    public function toArray(): array {
        return ['id'=>$this->id,'tenantId'=>$this->tenantId,'reference'=>$this->reference,'title'=>$this->title,'description'=>$this->description,'category'=>$this->category,'priority'=>$this->priority,'status'=>$this->status,'ownerId'=>$this->ownerId,'supportGroupId'=>$this->supportGroupId,'assetIds'=>array_values($this->assetIds),'incidentIds'=>array_values($this->incidentIds),'changeIds'=>array_values($this->changeIds),'symptoms'=>$this->symptoms,'workaround'=>$this->workaround,'rootCause'=>$this->rootCause,'resolutionNotes'=>$this->resolutionNotes,'createdById'=>$this->createdById,'knownErrorAt'=>$this->knownErrorAt,'resolvedAt'=>$this->resolvedAt,'closedAt'=>$this->closedAt,'cancelledAt'=>$this->cancelledAt,'events'=>array_map(fn($e)=>$e->toArray(),$this->events),'createdAt'=>$this->createdAt,'updatedAt'=>$this->updatedAt,'archived'=>$this->archived,
            'customerOrganisationId'=>$this->customerOrganisationId,'contractId'=>$this->contractId,
            'projectId'=>$this->projectId,'workItemId'=>$this->workItemId];
    }
}
