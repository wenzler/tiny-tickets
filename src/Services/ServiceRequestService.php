<?php
declare(strict_types=1);
namespace TinyTickets\Services;
use TinyTickets\Contracts\ApprovalRepositoryInterface; use TinyTickets\Contracts\AssetRepositoryInterface; use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface; use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface; use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ApprovalDTO; use TinyTickets\Dto\AuthContextDTO; use TinyTickets\Dto\ServiceRequestDTO; use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates; use TinyTickets\Support\Ids; use TinyTickets\Support\Input; use TinyTickets\Support\ItsmConfig; use TinyTickets\Support\TableQuery;
final class ServiceRequestService
{
    public function __construct(
        private readonly ServiceRequestRepositoryInterface $requests, private readonly SequenceRepositoryInterface $sequences,
        private readonly AssetRepositoryInterface $assets, private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups, private readonly ItsmConfig $config,
        private readonly ?CategoryService $categories = null,
        private readonly ?DataListService $lists = null,
        private readonly ?CustomerService $customers = null,
        private readonly ?DirectoryProvisioningService $directoryProvisioning = null,
        private readonly ?ServiceCatalogService $catalogue = null,
        private readonly ?ApprovalRepositoryInterface $approvals = null,
        private readonly ?SlaService $sla = null,
        private readonly ?FulfilmentHookRegistry $fulfilmentHooks = null,
        private readonly ?ApprovalPolicyService $approvalPolicy = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
        private readonly ?FieldAccessService $fields = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?DomainEventPipeline $domainEvents = null,
    ) {}
    private function allows(AuthContextDTO $ctx, string $permission): bool { return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission); }
    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool { return $this->authorization !== null ? $this->authorization->allowsAnyCapability($ctx, $permissions) : $ctx->canAny($permissions); }
    private function canView(AuthContextDTO $ctx,ServiceRequestDTO $r): bool {
        if ($this->authorization !== null) { return $this->authorization->can($ctx, 'service_request', 'read', IncidentPolicies::serviceRequestObject($r)); }
        return false;
    }
    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function withRequestAccess(array $data, AuthContextDTO $ctx, ServiceRequestDTO $r): array {
        $object = IncidentPolicies::serviceRequestObject($r);
        $can = fn (string $operation): bool => $this->authorization !== null ? $this->authorization->can($ctx, 'service_request', $operation, $object) : false;
        $data['access'] = [
            'read' => true,
            'approve' => $r->status === 'new' && $can('approve'),
            'reject' => $r->status === 'new' && $can('reject'),
            'start' => in_array($r->status, ['new', 'approved'], true) && $can('start'),
            'fulfill' => in_array($r->status, ['approved', 'in_progress'], true) && $can('fulfill'),
            'cancel' => !in_array($r->status, ['fulfilled', 'rejected', 'cancelled'], true) && $can('cancel'),
            'reopen' => in_array($r->status, ['rejected', 'cancelled'], true) && $can('reopen'),
        ];
        return $data;
    }
    private function defaultSupportGroupId(string $tenantId): string {
        $fallback = '';
        foreach($this->groups->forTenant($tenantId) as $g){
            if(!$g->active) continue;
            if($fallback==='') $fallback=$g->id;
            if(strtoupper($g->code)==='SERVICE-DESK' || strtoupper($g->code)==='SERVICEDESK') return $g->id;
        }
        return $fallback;
    }
    public function overview(AuthContextDTO $ctx, array $params = []): array {
        $openedByMe = ($params['openedBy'] ?? '') === 'me';
        $queueFilter = trim((string)($params['supportGroupId'] ?? ''));
        $rows=[]; foreach($this->requests->forTenant($ctx->tenant->id) as $r){
            if(!$this->canView($ctx,$r)) continue;
            if($openedByMe && $r->requestedById!==$ctx->user->id && strtolower($r->requesterEmail)!==strtolower($ctx->user->email)) continue;
            if($queueFilter!=='' && $r->supportGroupId!==$queueFilter) continue;
            $rows[]=$this->transform($ctx,$r);
        }
        usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt']));
        $counts=['total'=>count($rows)]; foreach(['new','approved','in_progress','fulfilled','rejected','cancelled'] as $s){ $counts[$s]=count(array_filter($rows,fn($x)=>$x['status']===$s)); }
        $catalog = $this->lists !== null ? $this->lists->optionsFor($ctx->tenant->id, DataListService::SERVICE_CATALOG) : ($this->config->all()['serviceCatalog']??[]);
        if(TableQuery::isTableRequest($params)){
            $page=TableQuery::apply($rows,$params,['reference','title','description','catalogueItemName','requesterName','requesterEmail','supportGroupName','assigneeName','status','priority','assets'],['reference','title','status','priority','updatedAt','createdAt','requesterName'],'createdAt','desc');
            return ['type'=>'service_requests','counts'=>$counts,'total'=>$page['total'],'rows'=>$page['rows'],'catalog'=>$catalog];
        }
        return ['type'=>'service_requests','items'=>$rows,'counts'=>$counts,'catalog'=>$catalog];
    }
    public function show(AuthContextDTO $ctx,string $id): array { $r=$this->findOrFail($ctx,$id); if(!$this->canView($ctx,$r)) throw HttpException::notFound('Service request not found.','service_request_not_found'); return $this->transform($ctx,$r,true); }
    public function create(AuthContextDTO $ctx,array $input): ServiceRequestDTO {
        if(!$this->allowsAny($ctx,['app:tiny_tickets:service_requests.create','app:tiny_tickets:service_requests.manage'])) throw HttpException::forbidden('You do not have permission to create service requests.');
        $errors=[];
        $catalogueItem=null; $formValues=[]; $formErrors=[]; $snapshot=[];
        $productAction=strtolower(trim((string)($input['productAction']??'add')));
        if(!in_array($productAction,['add','change','remove'],true)){ $errors['productAction']='Select add, change or remove.'; $productAction='add'; }
        $productId=trim((string)($input['productId']??''))?:null;
        $catalogueInput=trim((string)($input['catalogueItemId']??$input['catalogItemId']??''));
        if($catalogueInput==='' && $this->catalogue!==null){
            $maybe=trim((string)($input['catalogItem']??''));
            if($maybe!=='' && $this->catalogue->find($ctx->tenant->id,$maybe)!==null) $catalogueInput=$maybe;
        }
        if($catalogueInput!=='' && $this->catalogue!==null){
            $catalogueItem=$this->catalogue->find($ctx->tenant->id,$catalogueInput);
            if($catalogueItem===null){
                $errors['catalogueItemId']='Select a valid catalogue item.';
            } else {
                $staff=$this->allowsAny($ctx,['app:tiny_tickets:service_requests.viewAll','app:tiny_tickets:service_requests.manage','app:tiny_tickets:service_catalog.manage']);
                if(!$catalogueItem->active || $catalogueItem->visibility==='hidden' || ($catalogueItem->visibility==='internal' && !$staff)){
                    $errors['catalogueItemId']='This catalogue item is not available.';
                } else {
                    $eligibilityContext=[
                        'customerOrganisationId'=>trim((string)($input['customerOrganisationId']??'')) ?: null,
                        'contractId'=>trim((string)($input['contractId']??'')) ?: null,
                        'assetIds'=>Input::stringList($input['assetIds']??[]),
                        'requesterLocation'=>trim((string)($input['requesterLocation']??($ctx->user->location??''))),
                    ];
                    if(!$this->catalogue->eligibleFor($ctx,$catalogueItem,$eligibilityContext)){
                        $errors['catalogueItemId']='You are not eligible to request this catalogue item.';
                    }
                    $validated=$this->catalogue->validateFormData($catalogueItem,$input['formData']??[]);
                    $formValues=$validated['values']; $formErrors=$validated['errors'];
                    if($formErrors!==[]){ $errors=array_merge($errors,$formErrors); $errors['formData']='Complete the required catalogue request fields.'; }
                }
            }
        }
        if($catalogueItem!==null){
            $title=trim((string)($input['title']??'')) ?: trim((string)($formValues['title']??$formValues['summary']??'')) ?: $catalogueItem->name;
            $desc=trim((string)($input['description']??'')) ?: trim((string)($formValues['description']??$formValues['details']??'')) ?: ($catalogueItem->description!==''?$catalogueItem->description:$catalogueItem->name);
            $catalog=$catalogueItem->id;
            $category=$catalogueItem->category; $priority=trim((string)($input['priority']??'')) ?: $catalogueItem->defaultPriority;
            $snapshot=[
                'catalogueItemId'=>$catalogueItem->id,'catalogueItemVersion'=>$catalogueItem->version,'catalogueItemName'=>$catalogueItem->name,
                'estimatedCost'=>$catalogueItem->cost,'currency'=>$catalogueItem->currency,
                'approvalPolicy'=>[
                    'required'=>$catalogueItem->approvalRequired,
                    'approverType'=>$catalogueItem->approverType,
                    'approverOwnerId'=>$catalogueItem->ownerId,
                    'thresholdCost'=>$catalogueItem->approvalThresholdCost,
                    'linkedChangeTemplateId'=>$catalogueItem->linkedChangeTemplateId,
                    'fulfilmentChecklist'=>$catalogueItem->fulfilmentChecklist,
                    'fulfilmentDurationMinutes'=>$catalogueItem->fulfilmentDurationMinutes,
                    'referenceKnowledgeArticleId'=>$catalogueItem->referenceKnowledgeArticleId,
                ],
            ];
        } else {
            $title=trim((string)($input['title']??'')); $desc=trim((string)($input['description']??''));
            $catalog=trim((string)($input['catalogItem']??'other')); $catalogRow=null;
            if($this->lists!==null){ if($this->lists->isValid($ctx->tenant->id,DataListService::SERVICE_CATALOG,$catalog)) $catalogRow=['id'=>$catalog]; }
            else { foreach(($this->config->all()['serviceCatalog']??[]) as $c){ if((string)$c['id']===$catalog){ $catalogRow=$c; break; } } }
            if($catalogRow===null) $errors['catalogItem']='Select a valid catalogue item.';
            $category=trim((string)($input['category']??($catalogRow['category']??'other')));
            $priority=trim((string)($input['priority']??'medium'));
        }
        if(mb_strlen($title)<5||mb_strlen($title)>160) $errors['title']='Title must be between 5 and 160 characters.';
        if(mb_strlen($desc)<10||mb_strlen($desc)>5000) $errors['description']='Description must be between 10 and 5000 characters.';
        if($this->categories!==null ? !$this->categories->isValid($ctx->tenant->id,'service_request',$category) : !in_array($category,array_column($this->config->all()['serviceRequestCategories']??[],'id'),true)) $category='other';
        if($this->config->priority($priority)===null) $errors['priority']='Select a valid priority.';
        $assetIds=Input::stringList($input['assetIds']??[]); foreach($assetIds as $aid){ if($this->assets->find($ctx->tenant->id,$aid)===null){ $errors['assetIds']='One or more configuration items do not exist in this tenant.'; break; } }
        $canOnBehalf=$this->allows($ctx,'app:tiny_tickets:service_requests.createOnBehalf');
        $reqName=$ctx->user->name; $reqEmail=$ctx->user->email; $reqPhone=$ctx->user->phone; $reqLocation=$ctx->user->location; $reqJobTitle=$ctx->user->title!==''?$ctx->user->title:null;
        if($canOnBehalf){
            $rn=trim((string)($input['requesterName']??'')); $re=strtolower(trim((string)($input['requesterEmail']??''))); if($rn!=='') $reqName=$rn; if($re!=='') $reqEmail=$re;
            if(array_key_exists('requesterPhone',$input)){ $v=trim((string)($input['requesterPhone']??'')); $reqPhone=$v!==''?$v:null; }
            if(array_key_exists('requesterLocation',$input)){ $v=trim((string)($input['requesterLocation']??'')); $reqLocation=$v!==''?$v:null; }
            if(array_key_exists('requesterJobTitle',$input)){ $v=trim((string)($input['requesterJobTitle']??'')); $reqJobTitle=$v!==''?$v:null; }
        }
        if(mb_strlen($reqName)<2||mb_strlen($reqName)>100) $errors['requesterName']='Enter a requester name.';
        if(!Input::isEmail($reqEmail)) $errors['requesterEmail']='Enter a valid requester email.';
        if($reqPhone!==null&&mb_strlen($reqPhone)>60) $errors['requesterPhone']='Requester phone must be 60 characters or fewer.';
        if($reqLocation!==null&&mb_strlen($reqLocation)>120) $errors['requesterLocation']='Requester location must be 120 characters or fewer.';
        if($reqJobTitle!==null&&mb_strlen($reqJobTitle)>100) $errors['requesterJobTitle']='Requester job title must be 100 characters or fewer.';
        if($catalogueItem!==null){
            $groupId=trim((string)($catalogueItem->supportGroupId ?? ''));
            if($groupId==='') $groupId=trim((string)($input['supportGroupId']??''));
        } else {
            $groupId=trim((string)($input['supportGroupId']??''));
        }
        if($groupId==='') $groupId=$this->defaultSupportGroupId($ctx->tenant->id);
        if($groupId===''||$this->groups->find($ctx->tenant->id,$groupId)===null) $errors['supportGroupId']='Select a support group from this tenant.';
        if($errors!==[]) throw HttpException::validation($errors);
        if($this->directoryProvisioning!==null && $canOnBehalf && strcasecmp($reqEmail,$ctx->user->email)!==0){ $this->directoryProvisioning->ensureRequesterFromDirectory($ctx,$reqEmail); }
        $orgId=null; $contactId=null; $siteId=null; $contractId=null;
        if($this->customers!==null && $canOnBehalf){
            $links=$this->customers->resolveLinks($ctx,[
                'customerOrganisationId'=>trim((string)($input['customerOrganisationId']??''))?:null,
                'customerContactId'=>trim((string)($input['customerContactId']??''))?:null,
                'siteId'=>trim((string)($input['siteId']??''))?:null,
                'contractId'=>trim((string)($input['contractId']??''))?:null,
            ],$assetIds);
            $orgId=$links['values']['customerOrganisationId']; $contactId=$links['values']['customerContactId']; $siteId=$links['values']['siteId']; $contractId=$links['values']['contractId'];
            if($contactId!==null && trim((string)($input['requesterEmail']??''))==='' && trim((string)($input['requesterName']??''))===''){
                $contact=$this->customers->findContact($ctx->tenant->id,$contactId);
                if($contact!==null){ $reqName=$contact->name; $reqEmail=$contact->email; $reqPhone=$contact->phone; $reqLocation=$contact->location; $reqJobTitle=$contact->jobTitle; }
            }
        }
        $now=Dates::now();
        $clock=$this->sla?->initialRequest($ctx->tenant->id,$priority,$now,$contractId,$assetIds,$groupId!==''?$groupId:null);
        $pricing=$catalogueItem!==null && $this->catalogue!==null ? $this->catalogue->pricingFor($catalogueItem) : [];
        $billingModel=$catalogueItem?->billingModel ?? 'one_time';
        $quantity=1;
        if($catalogueItem!==null && $catalogueItem->quantityField!==null && $catalogueItem->quantityField!==''){
            $rawQty=$formValues[$catalogueItem->quantityField]??null;
            if(is_numeric($rawQty) && (int)$rawQty>0){ $quantity=min(100000,(int)$rawQty); }
        }
        $r=new ServiceRequestDTO(Ids::new('srv'),$ctx->tenant->id,$this->sequences->nextServiceRequestNumber($ctx->tenant->id),$title,$desc,$catalog,$category,'new',$priority,$reqName,$reqEmail,$ctx->user->id,$groupId!==''?$groupId:null,null,$assetIds,'','',null,null,[],$now,$now,$reqPhone,$reqLocation,$reqJobTitle,false,$orgId,$contactId,$siteId,$contractId,
            catalogueItemId: $catalogueItem?->id,
            catalogueItemVersion: $catalogueItem?->version,
            catalogueItemName: $catalogueItem?->name,
            formData: $formValues,
            estimatedCost: $catalogueItem?->cost,
            currency: $catalogueItem?->currency,
            approvalPolicy: $snapshot['approvalPolicy'] ?? [],
            sla: $clock,
            pricing: $pricing,
            billingModel: $billingModel,
            quantity: $quantity,
            productKey: $catalogueItem?->productKey,
            productId: $productId,
            productAction: $productAction,
        );
        $eventMessage=$catalogueItem!==null
            ? sprintf('Service request created from catalogue item "%s" (v%d).', $catalogueItem->name, $catalogueItem->version)
            : 'Service request created.';
        $this->event($r,'service_request_created',$ctx,$eventMessage,$catalogueItem!==null?['catalogueItemName'=>$catalogueItem->name,'version'=>$catalogueItem->version]:[]);
        if($catalogueItem!==null && $catalogueItem->approvalRequired){
            $this->createApprovalChain($ctx,$r,$catalogueItem->name,$catalogueItem->approverType,$catalogueItem->ownerId);
            $this->event($r,'service_request_approval_requested',$ctx,'Submitted for manager approval.');
        }
        $this->requests->save($r);
        $this->publishDomainEvent($ctx, 'tiny_tickets', 'service_request.created', [
            'serviceRequestId' => $r->id,
            'reference' => $r->reference,
            'status' => $r->status,
            'priority' => $r->priority,
            'catalogueItemId' => $r->catalogueItemId,
        ], 'service_request.created:' . $r->id);
        return $r;
    }
    private function createApprovalChain(AuthContextDTO $ctx, ServiceRequestDTO $request, string $itemName, string $approverType, ?string $ownerId): void {
        if($this->approvals===null) return;
        $stepType='role'; $stepId='app:tiny_tickets:service_request_manager';
        if($approverType==='owner' && $ownerId!==null && $ownerId!==''){
            $owner=$this->users->findById($ownerId);
            if($owner!==null && $owner->tenantId===$ctx->tenant->id && $owner->active){ $stepType='user'; $stepId=$owner->id; }
        }
        $now=Dates::now();
        $title=mb_substr($request->reference.' - '.($itemName!==''?$itemName:$request->title),0,200);
        $steps=[[
            'id'=>Ids::new('ast'), 'name'=>'Service request approval', 'order'=>1,
            'approverType'=>$stepType, 'approverId'=>$stepId, 'status'=>'pending', 'decidedById'=>null, 'decidedByName'=>null, 'decidedAt'=>null,
            'decisionNote'=>'', 'delegatedFromId'=>null,
        ]];
        $approval=new ApprovalDTO(
            Ids::new('apr'), $ctx->tenant->id, 'service_request', $request->id, $title,
            'Service request approval', 'single', 'pending', $ctx->user->id, $now, null, $steps,
            [new TimelineEventDTO(Ids::new('evt'),'approval_requested',$now,$ctx->user->id,$ctx->user->name,TimelineEventDTO::VISIBILITY_INTERNAL,'Approval requested for service request '.$request->reference,['mode'=>'single','stepCount'=>1])],
            true, false, $now, $now
        );
        $this->approvals->save($approval);
        if ($this->domainEvents !== null) {
            $this->domainEvents->notifyApprovalPending(
                $ctx,
                $approval,
                $request->reference,
                UserNotificationService::actionHrefFor('service_request', $request->id, true),
                $ctx->user->id,
                $ctx->user->name,
                'work_plaza'
            );
        } elseif ($this->userNotifications !== null) {
            $this->userNotifications->notifyApprovalPending(
                $ctx->tenant->id,
                $approval,
                $request->reference,
                UserNotificationService::actionHrefFor('service_request', $request->id, true),
                $ctx->user->id,
                $ctx->user->name,
                'work_plaza'
            );
        }
    }
    public function applyApprovalDecision(AuthContextDTO $ctx,string $id,string $decision,string $note=''): ServiceRequestDTO {
        if(!$this->allowsAny($ctx,['app:tiny_tickets:approvals.decide','app:tiny_tickets:approvals.manage','app:tiny_tickets:service_requests.approve'])) throw HttpException::forbidden('You do not have permission to decide service request approvals.');
        $r=$this->findOrFail($ctx,$id);
        if($r->archived) throw HttpException::conflict('Archived service requests are read-only.','record_archived');
        if($r->status!=='new') throw HttpException::conflict('Only new requests awaiting approval can be decided.','service_request_invalid_transition');
        $fromStatus=$r->status;
        $decision=strtolower(trim($decision));
        $now=Dates::now();
        if($decision==='approved' || $decision==='approve'){
            $verdict=$this->selfApprovalVerdict($ctx,$r);
            if($verdict['self'] && $verdict['blocked']) throw HttpException::forbidden('You cannot approve your own service request. Another eligible approver must review it.','cannot_approve_own_request');
            $selfApproved=$verdict['self'] && $verdict['soleApprover'];
            $r->status='approved'; $r->decisionNote=trim($note);
            $this->event($r,'service_request_approved',$ctx,'Service request approved.'.($selfApproved ? ' Self-approved as the sole eligible approver.' : ''),$selfApproved ? ['selfApproved'=>true,'soleApprover'=>true] : []);
        } elseif($decision==='rejected' || $decision==='reject'){
            if(mb_strlen(trim($note))<3) throw HttpException::validation(['reason'=>'Enter a rejection reason.']);
            $r->status='rejected'; $r->decisionNote=trim($note); $this->event($r,'service_request_rejected',$ctx,'Service request rejected.');
        } else {
            throw HttpException::validation(['action'=>'Select a valid approval decision.']);
        }
        $r->updatedAt=$now; $this->transitionClock($r,$fromStatus,$r->status,$ctx,$now); $this->requests->save($r);
        $eventType = $r->status === 'approved' ? 'service_request.approved' : 'service_request.rejected';
        $this->publishDomainEvent($ctx, 'tiny_tickets', $eventType, ['serviceRequestId' => $r->id, 'reference' => $r->reference, 'status' => $r->status, 'priority' => $r->priority, 'catalogueItemId' => $r->catalogueItemId], $eventType . ':' . $r->id . ':' . $r->updatedAt);
        $approvalId = '';
        foreach ($this->approvalsFor($r) as $approvalRow) {
            if (in_array($approvalRow->status, ['approved', 'rejected'], true)) {
                $approvalId = $approvalRow->id;
                break;
            }
        }
        $this->notifyRequesterStatus($r, $ctx, $r->status === 'approved' ? 'service_request_approved' : 'service_request_rejected', array_filter([
            'status' => $r->status,
            'approvalId' => $approvalId !== '' ? $approvalId : null,
        ], static fn ($value): bool => $value !== null), $approvalId !== '' ? 'service_request:' . $r->id . ':' . $approvalId : $r->updatedAt, $approvalId !== '' ? $approvalId : null);
        return $r;
    }
    public function action(AuthContextDTO $ctx,string $id,array $input): ServiceRequestDTO {
        $r=$this->findOrFail($ctx,$id); if(!$this->canView($ctx,$r)) throw HttpException::notFound('Service request not found.','service_request_not_found'); if($r->archived) throw HttpException::conflict('Archived service requests are read-only.','record_archived'); $action=strtolower(trim((string)($input['action']??''))); $note=trim((string)($input['note']??$input['reason']??'')); $now=Dates::now(); $object=IncidentPolicies::serviceRequestObject($r); $fromStatus=$r->status;
        switch($action){
            case 'approve': if(!$this->allows($ctx,'app:tiny_tickets:service_requests.approve')) throw HttpException::forbidden('Only service request managers can approve requests.'); $this->assertNoPendingApprovalChain($r); if($r->status!=='new') throw HttpException::conflict('Only new requests can be approved.','service_request_invalid_transition'); $verdict=$this->selfApprovalVerdict($ctx,$r); if($verdict['self'] && $verdict['blocked']) throw HttpException::forbidden($verdict['strict'] ? 'This workspace enforces strict four-eyes approvals; another eligible approver must review this request.' : 'You cannot approve your own service request. Another eligible approver must review it.','cannot_approve_own_request'); $selfApproved=$verdict['self'] && $verdict['soleApprover']; $r->status='approved'; $r->decisionNote=$note; $this->event($r,'service_request_approved',$ctx,'Service request approved.'.($selfApproved ? ' Self-approved as the sole eligible approver.' : ''),$selfApproved ? ['selfApproved'=>true,'soleApprover'=>true] : []); break;
            case 'reject': if(!$this->allows($ctx,'app:tiny_tickets:service_requests.approve')) throw HttpException::forbidden('Only service request managers can reject requests.'); $this->assertNoPendingApprovalChain($r); if($r->status!=='new') throw HttpException::conflict('Only new requests can be rejected.','service_request_invalid_transition'); if(mb_strlen($note)<3) throw HttpException::validation(['reason'=>'Enter a rejection reason.']); $r->status='rejected'; $r->decisionNote=$note; $this->event($r,'service_request_rejected',$ctx,'Service request rejected.'); break;
            case 'start': if($this->authorization===null || !$this->authorization->can($ctx,'service_request','start',$object)) throw HttpException::forbidden('You do not have permission to fulfil service requests.'); if(!in_array($r->status,['new','approved'],true)) throw HttpException::conflict('Only new or approved requests can start.','service_request_invalid_transition'); if($this->approvalBlocksStart($r)) throw HttpException::conflict('This request requires approval before fulfilment can start.','service_request_not_approved'); $r->status='in_progress'; $assigneeId=isset($input['assigneeId'])&&is_string($input['assigneeId'])?trim($input['assigneeId']):''; if($assigneeId!==''){ $u=$this->users->findById($assigneeId); if($u===null||$u->tenantId!==$ctx->tenant->id) throw HttpException::validation(['assigneeId'=>'Select a user from this tenant.']); if($r->supportGroupId!==null && !in_array($r->supportGroupId,$u->groupIds,true)) throw HttpException::validation(['assigneeId'=>'Assignee must belong to the owning support queue.']); $r->assigneeId=$u->id; } elseif($r->assigneeId===null && $r->supportGroupId!==null && in_array($r->supportGroupId,$ctx->user->groupIds,true)) { $r->assigneeId=$ctx->user->id; } $this->event($r,'service_request_started',$ctx,'Service request fulfilment started.'); break;
            case 'fulfill': if($this->authorization===null || !$this->authorization->can($ctx,'service_request','fulfill',$object)) throw HttpException::forbidden('You do not have permission to fulfil service requests.'); if(!in_array($r->status,['approved','in_progress'],true)) throw HttpException::conflict('Only approved or in-progress requests can be fulfilled.','service_request_invalid_transition'); if($this->approvalBlocksStart($r)) throw HttpException::conflict('This request requires approval before fulfilment can complete.','service_request_not_approved'); $r->status='fulfilled'; $r->fulfilledAt=$now; $r->fulfillmentNotes=$note; $this->event($r,'service_request_fulfilled',$ctx,'Service request fulfilled.'); break;
            case 'cancel': if($this->authorization===null || !$this->authorization->can($ctx,'service_request','cancel',$object)) throw HttpException::forbidden('You cannot cancel this service request.'); if(in_array($r->status,['fulfilled','rejected','cancelled'],true)) throw HttpException::conflict('This request cannot be cancelled.','service_request_invalid_transition'); if(mb_strlen($note)<3) throw HttpException::validation(['reason'=>'Enter a cancellation reason.']); $r->status='cancelled'; $r->cancelledAt=$now; $r->decisionNote=$note; $this->event($r,'service_request_cancelled',$ctx,'Service request cancelled.'); break;
            case 'reopen': if($this->authorization===null || !$this->authorization->can($ctx,'service_request','reopen',$object)) throw HttpException::forbidden('You cannot reopen this service request.'); if(!in_array($r->status,['rejected','cancelled'],true)) throw HttpException::conflict('This request cannot be reopened.','service_request_invalid_transition'); $r->status='new'; $r->cancelledAt=null; $r->decisionNote=''; $this->event($r,'service_request_reopened',$ctx,'Service request reopened.'); if(!empty($r->approvalPolicy['required'])){ $policy=$r->approvalPolicy; $this->createApprovalChain($ctx,$r,(string)($r->catalogueItemName??$r->title), (string)($policy['approverType']??'manager'), isset($policy['approverOwnerId'])&&is_string($policy['approverOwnerId'])?$policy['approverOwnerId']:null); $this->event($r,'service_request_approval_requested',$ctx,'Reopened request resubmitted for approval.',['resubmitted'=>true]); } break;
            default: throw HttpException::validation(['action'=>'Select a valid service request action.']);
        }
        $r->updatedAt=$now; $this->transitionClock($r,$fromStatus,$r->status,$ctx,$now); $this->requests->save($r);
        $eventMap = ['approve' => 'service_request.approved', 'reject' => 'service_request.rejected', 'fulfill' => 'service_request.fulfilled', 'cancel' => 'service_request.cancelled'];
        if (isset($eventMap[$action])) {
            $eventType = $eventMap[$action];
            $this->publishDomainEvent($ctx, 'tiny_tickets', $eventType, ['serviceRequestId' => $r->id, 'reference' => $r->reference, 'status' => $r->status, 'priority' => $r->priority, 'catalogueItemId' => $r->catalogueItemId], $eventType . ':' . $r->id . ':' . $r->updatedAt);
        }
        if($action==='fulfill' && $this->fulfilmentHooks!==null){
            $item=($r->catalogueItemId!==null && $this->catalogue!==null) ? $this->catalogue->find($r->tenantId,$r->catalogueItemId) : null;
            $this->fulfilmentHooks->dispatch($r,$item);
        }
        if ($r->status !== $fromStatus) {
            $type = match ($action) {
                'approve' => 'service_request_approved',
                'reject' => 'service_request_rejected',
                default => 'service_request_status',
            };
            $this->notifyRequesterStatus($r, $ctx, $type, [
                'status' => $r->status,
                'fromStatus' => $fromStatus,
                'toStatus' => $r->status,
                'action' => $action,
            ], $action . ':' . $r->updatedAt);
        }
        return $r;
    }

    private function isRequester(AuthContextDTO $ctx, ServiceRequestDTO $r): bool {
        return $r->requestedById===$ctx->user->id || strtolower($r->requesterEmail)===strtolower($ctx->user->email);
    }

    /** @return ApprovalDTO[] */
    private function approvalsFor(ServiceRequestDTO $r): array {
        if($this->approvals===null) return [];
        $rows=$this->approvals->forParent($r->tenantId,'service_request',$r->id);
        usort($rows, static fn(ApprovalDTO $a, ApprovalDTO $b): int => strcmp($b->createdAt,$a->createdAt));
        return $rows;
    }

    private function assertNoPendingApprovalChain(ServiceRequestDTO $r): void {
        foreach($this->approvalsFor($r) as $approval){
            if($approval->status==='pending'){
                throw HttpException::conflict('Decide this request through its approval chain or Work Plaza approval inbox.','approval_decision_required');
            }
        }
    }

    private function approvalBlocksStart(ServiceRequestDTO $r): bool {
        $required=!empty($r->approvalPolicy['required']);
        $rows=$this->approvalsFor($r);
        if($rows===[]){
            return $required;
        }
        $latest=$rows[0];
        if($latest->status==='approved') return false;
        return $required || in_array($latest->status,['pending','rejected','cancelled','expired'],true);
    }
    private function findOrFail(AuthContextDTO $ctx,string $id): ServiceRequestDTO { $r=$this->requests->find($ctx->tenant->id,$id); if($r===null) throw HttpException::notFound('Service request not found.','service_request_not_found'); return $r; }
    private function transform(AuthContextDTO $ctx,ServiceRequestDTO $r,bool $detail=false): array {
        $assets=[]; foreach($r->assetIds as $id){ $a=$this->assets->find($r->tenantId,$id); if($a!==null) $assets[]=['id'=>$a->id,'ciNumber'=>$a->ciNumber,'name'=>$a->name]; }
        $group = $r->supportGroupId!==null ? $this->groups->find($r->tenantId,$r->supportGroupId) : null;
        $assignee = $r->assigneeId!==null ? $this->users->findById($r->assigneeId) : null;
        $d=['supportGroupName'=>$group?->name,'assigneeName'=>$assignee?->name,'id'=>$r->id,'reference'=>$r->reference,'title'=>$r->title,'description'=>$r->description,'catalogItem'=>$r->catalogItem,'catalogueItemId'=>$r->catalogueItemId,'catalogueItemVersion'=>$r->catalogueItemVersion,'catalogueItemName'=>$r->catalogueItemName,'formData'=>$r->formData,'estimatedCost'=>$r->estimatedCost,'currency'=>$r->currency,'approvalPolicy'=>$r->approvalPolicy,'category'=>$r->category,'status'=>$r->status,'priority'=>$r->priority,'requesterName'=>$r->requesterName,'requesterEmail'=>$r->requesterEmail,'requesterPhone'=>$r->requesterPhone,'requesterLocation'=>$r->requesterLocation,'requesterJobTitle'=>$r->requesterJobTitle,'requestedById'=>$r->requestedById,'archived'=>$r->archived,'customerOrganisationId'=>$r->customerOrganisationId,'customerContactId'=>$r->customerContactId,'siteId'=>$r->siteId,'contractId'=>$r->contractId,'supportGroupId'=>$r->supportGroupId,'assigneeId'=>$r->assigneeId,'assetIds'=>$r->assetIds,'assets'=>$assets,'assetCount'=>count($assets),'decisionNote'=>$r->decisionNote,'fulfillmentNotes'=>$r->fulfillmentNotes,'fulfilledAt'=>$r->fulfilledAt,'cancelledAt'=>$r->cancelledAt,'createdAt'=>$r->createdAt,'updatedAt'=>$r->updatedAt,'sla'=>($r->sla!==null&&$this->sla!==null)?$this->sla->describeRequest($r->sla,$r->status,Dates::now(),$r->tenantId):null,'pricing'=>$r->pricing,'billingModel'=>$r->billingModel,'quantity'=>$r->quantity,'productKey'=>$r->productKey,'productId'=>$r->productId,'productAction'=>$r->productAction];
        if($detail){ $d['events']=array_map(fn($e)=>$e->toArray(),$r->events); }
        $d = $this->withRequestAccess($d,$ctx,$r);
        if ($this->fields !== null) {
            $self = strcasecmp($ctx->user->email, $r->requesterEmail) === 0;
            $d['fieldAccess'] = $this->fields->accessMap($ctx, $self);
            $d = $this->fields->redact($d, $ctx, 'requesterContact', ['requesterEmail', 'requesterPhone', 'requesterLocation', 'requesterJobTitle'], $self);
            $d = $this->fields->redact($d, $ctx, 'commercial', ['estimatedCost', 'currency', 'pricing', 'billingModel', 'quantity'], $self);
        }
        return $d;
    }
    private function transitionClock(ServiceRequestDTO $r,string $from,string $to,AuthContextDTO $ctx,string $now): void {
        if($this->sla===null||$r->sla===null||$from===$to) return;
        $result=$this->sla->onClockTransition($r->sla,$from,$to,$now,$this->sla->requestClockOptions($r->tenantId));
        if($result['paused']) $this->event($r,'sla_paused',$ctx,'Service request SLA clock paused.',['domain'=>'service_request']);
        if($result['resumed']) $this->event($r,'sla_resumed',$ctx,'Service request SLA clock resumed; paused time added to the fulfilment due date.',['domain'=>'service_request']);
    }
    /** @return array{self:bool,allowed:bool,blocked:bool,soleApprover:bool,strict:bool,peerCount:int} */
    private function selfApprovalVerdict(AuthContextDTO $ctx, ServiceRequestDTO $r): array
    {
        $isSelf = $this->isRequester($ctx, $r);
        if ($this->approvalPolicy !== null) {
            return $this->approvalPolicy->verdict($ctx, $isSelf, 'app:tiny_tickets:service_requests.approve');
        }
        $strict = (bool) ($ctx->tenant->strictFourEyes ?? false);
        return ['self'=>$isSelf,'allowed'=>!$isSelf,'blocked'=>$isSelf,'soleApprover'=>false,'strict'=>$strict,'peerCount'=>0];
    }
    /** @param array<string, mixed> $params */
    private function notifyRequesterStatus(ServiceRequestDTO $r, AuthContextDTO $ctx, string $type, array $params, string $dedupeSuffix, ?string $approvalId = null): void
    {
        if ($r->requestedById === null || $r->requestedById === '') {
            return;
        }
        $dedupePrefix = $approvalId !== null ? 'approval:' . $approvalId : 'service_request:' . $r->id;
        $actionHref = UserNotificationService::actionHrefFor('service_request', $r->id, false);
        $notificationParams = array_merge(['reference' => $r->reference, 'status' => $r->status], $params);
        $dedupeKey = $dedupePrefix . ':' . $type . ':' . $dedupeSuffix;
        if ($this->domainEvents !== null) {
            $this->domainEvents->notify($ctx, 'work_plaza', $type, [
                'recipientIds' => [$r->requestedById],
                'entityType' => 'service_request',
                'entityId' => $r->id,
                'reference' => $r->reference,
                'actionHref' => $actionHref,
                'params' => $notificationParams,
                'dedupeKey' => $dedupeKey,
            ]);
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyMany($r->tenantId, [$r->requestedById], [
            'appId' => 'work_plaza',
            'type' => $type,
            'entityType' => 'service_request',
            'entityId' => $r->id,
            'reference' => $r->reference,
            'actionHref' => $actionHref,
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'params' => $notificationParams,
            'dedupeKey' => $dedupeKey,
        ]);
    }

    private function event(ServiceRequestDTO $r,string $type,AuthContextDTO $ctx,string $msg,array $meta=[]): void { $r->events[]=new TimelineEventDTO(Ids::new('evt'),$type,Dates::now(),$ctx->user->id,$ctx->user->name,TimelineEventDTO::VISIBILITY_INTERNAL,$msg,$meta); }

    private function publishDomainEvent(AuthContextDTO $ctx, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null): void
    {
        if ($this->domainEvents !== null) {
            $this->domainEvents->publish($ctx, $appId, $type, $payload, $idempotencyKey, $correlationId);
            return;
        }
        $this->events?->emit($ctx, $appId, $type, $payload, $idempotencyKey, $correlationId);
    }
}
