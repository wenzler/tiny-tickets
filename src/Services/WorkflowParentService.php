<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\PirRepositoryInterface;
use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;

/** Resolves supported workflow parents and enforces parent-module access. */
final class WorkflowParentService
{
    public const TYPES = ['ticket', 'change', 'problem', 'service_request', 'pir', 'governance_finding', 'governance_assessment', 'skywriter_operation', 'skywriter_plan', 'skywriter_rate_card', 'skywriter_invoice_draft'];

    private ?GovernanceComplianceService $governance = null;
    private ?SkywriterService $skywriter = null;
    private ?SkywriterBillingService $billing = null;
    /** @var array<string,callable(AuthContextDTO,string):array{type:string,id:string,reference:string,title:string,createdById:?string}> */
    private array $genericResolvers = [];

    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly ChangeRepositoryInterface $changes,
        private readonly ProblemRepositoryInterface $problems,
        private readonly ServiceRequestRepositoryInterface $serviceRequests,
        private readonly PirRepositoryInterface $pirs,
        private readonly TicketService $ticketService,
        private readonly ChangeService $changeService,
        private readonly ProblemService $problemService,
        private readonly ServiceRequestService $serviceRequestService,
        private readonly PirService $pirService,
    ) {
    }

    /** @param callable(AuthContextDTO,string):array<string,mixed> $resolver */
    public function registerTypeResolver(string $parentType, callable $resolver): void
    {
        $parentType = strtolower(trim($parentType));
        if ($parentType === '' || isset($this->genericResolvers[$parentType])) {
            throw new \RuntimeException('Invalid or duplicate generic workflow parent type: ' . $parentType);
        }
        $this->genericResolvers[$parentType] = $resolver;
    }

    public function hasTypeResolver(string $parentType): bool
    {
        return isset($this->genericResolvers[strtolower(trim($parentType))]);
    }

    public function setGovernanceCompliance(GovernanceComplianceService $governance): void
    {
        $this->governance = $governance;
    }

    public function setSkywriterService(SkywriterService $skywriter): void
    {
        $this->skywriter = $skywriter;
    }

    public function setSkywriterBillingService(SkywriterBillingService $billing): void
    {
        $this->billing = $billing;
    }

    /** @return array{type:string,id:string,reference:string,title:string,createdById:?string} */
    public function assertView(AuthContextDTO $ctx, string $parentType, string $parentId): array
    {
        $parentType = strtolower(trim($parentType));
        $parentId = trim($parentId);
        $generic = $this->genericResolvers[$parentType] ?? null;
        if ($generic === null && !in_array($parentType, self::TYPES, true)) {
            throw HttpException::validation(['parentType' => 'Select a supported parent type (ticket, change, problem, service_request, pir, governance_finding or governance_assessment).']);
        }
        if ($parentId === '') {
            throw HttpException::validation(['parentId' => 'Select a parent record.']);
        }
        if ($generic !== null) {
            try {
                $parent = $generic($ctx, $parentId);
            } catch (HttpException $e) {
                if ($e->status === 422) {
                    throw $e;
                }
                throw HttpException::forbidden('Parent record not found or not accessible.');
            }
            if (!is_array($parent)) {
                throw HttpException::forbidden('Parent record not found or not accessible.');
            }
            return [
                'type' => $parentType,
                'id' => $parentId,
                'reference' => (string) ($parent['reference'] ?? $parentId),
                'title' => (string) ($parent['title'] ?? $parentId),
                'createdById' => isset($parent['createdById']) && is_string($parent['createdById']) ? $parent['createdById'] : null,
            ];
        }
        try {
            match ($parentType) {
                'ticket' => $this->ticketService->show($ctx, $parentId),
                'change' => $this->changeService->show($ctx, $parentId),
                'problem' => $this->problemService->show($ctx, $parentId),
                'service_request' => $this->serviceRequestService->show($ctx, $parentId),
                'pir' => $this->pirService->showApi($ctx, $parentId),
                'governance_finding' => $this->governance !== null
                    ? $this->governance->findingParent($ctx, $parentId)
                    : throw HttpException::notFound('Governance finding not found.', 'governance_finding_not_found'),
                'governance_assessment' => $this->governance !== null
                    ? $this->governance->assessmentParent($ctx, $parentId)
                    : throw HttpException::notFound('Governance assessment not found.', 'governance_assessment_not_found'),
                'skywriter_operation' => $this->skywriter !== null
                    ? $this->skywriter->approvalParent($ctx, $parentId)
                    : throw HttpException::notFound('Skywriter operation not found.', 'skywriter_operation_not_found'),
                'skywriter_plan' => $this->skywriter !== null
                    ? $this->skywriter->planApprovalParent($ctx, $parentId)
                    : throw HttpException::notFound('Skywriter plan not found.', 'skywriter_plan_not_found'),
                'skywriter_rate_card' => $this->billing !== null
                    ? $this->billing->rateCardApprovalParent($ctx, $parentId)
                    : throw HttpException::notFound('Skywriter rate card not found.', 'skywriter_rate_card_not_found'),
                'skywriter_invoice_draft' => $this->billing !== null
                    ? $this->billing->invoiceApprovalParent($ctx, $parentId)
                    : throw HttpException::notFound('Skywriter invoice draft not found.', 'skywriter_invoice_draft_not_found'),
            };
        } catch (HttpException $e) {
            if ($e->status === 422) {
                throw $e;
            }
            throw HttpException::forbidden('Parent record not found or not accessible.');
        }
        $tenantId = $ctx->tenant->id;
        switch ($parentType) {
            case 'ticket':
                $row = $this->tickets->find($tenantId, $parentId);
                $info = ['reference' => $row?->number ?? '', 'title' => $row?->title ?? '', 'createdById' => $row?->reportedById];
                break;
            case 'change':
                $row = $this->changes->find($tenantId, $parentId);
                $info = ['reference' => $row?->reference ?? '', 'title' => $row?->title ?? '', 'createdById' => $row?->createdById];
                break;
            case 'problem':
                $row = $this->problems->find($tenantId, $parentId);
                $info = ['reference' => $row?->reference ?? '', 'title' => $row?->title ?? '', 'createdById' => $row?->createdById];
                break;
            case 'service_request':
                $row = $this->serviceRequests->find($tenantId, $parentId);
                $info = ['reference' => $row?->reference ?? '', 'title' => $row?->title ?? '', 'createdById' => $row?->requestedById];
                break;
            case 'governance_finding':
                $parent = $this->governance?->findingParent($ctx, $parentId) ?? [
                    'reference' => '', 'title' => '', 'createdById' => null,
                ];
                $info = ['reference' => (string) ($parent['reference'] ?? ''), 'title' => (string) ($parent['title'] ?? ''), 'createdById' => $parent['createdById'] ?? null];
                break;
            case 'governance_assessment':
                $parent = $this->governance?->assessmentParent($ctx, $parentId) ?? [
                    'reference' => '', 'title' => '', 'createdById' => null,
                ];
                $info = ['reference' => (string) ($parent['reference'] ?? ''), 'title' => (string) ($parent['title'] ?? ''), 'createdById' => $parent['createdById'] ?? null];
                break;
            case 'skywriter_operation':
                $parent = $this->skywriter?->approvalParent($ctx, $parentId) ?? [
                    'reference' => '', 'title' => '', 'createdById' => null,
                ];
                $info = ['reference' => (string) ($parent['reference'] ?? ''), 'title' => (string) ($parent['title'] ?? ''), 'createdById' => $parent['createdById'] ?? null];
                break;
            case 'skywriter_plan':
                $parent = $this->skywriter?->planApprovalParent($ctx, $parentId) ?? [
                    'reference' => '', 'title' => '', 'createdById' => null,
                ];
                $info = ['reference' => (string) ($parent['reference'] ?? ''), 'title' => (string) ($parent['title'] ?? ''), 'createdById' => $parent['createdById'] ?? null];
                break;
            case 'skywriter_rate_card':
                $parent = $this->billing?->rateCardApprovalParent($ctx, $parentId) ?? [
                    'reference' => '', 'title' => '', 'createdById' => null,
                ];
                $info = ['reference' => (string) ($parent['reference'] ?? ''), 'title' => (string) ($parent['title'] ?? ''), 'createdById' => $parent['createdById'] ?? null];
                break;
            case 'skywriter_invoice_draft':
                $parent = $this->billing?->invoiceApprovalParent($ctx, $parentId) ?? [
                    'reference' => '', 'title' => '', 'createdById' => null,
                ];
                $info = ['reference' => (string) ($parent['reference'] ?? ''), 'title' => (string) ($parent['title'] ?? ''), 'createdById' => $parent['createdById'] ?? null];
                break;
            default:
                $row = $this->pirs->find($tenantId, $parentId);
                $info = ['reference' => $row?->ticketNumber ?: 'PIR', 'title' => $row?->title ?? '', 'createdById' => $row?->createdById];
        }
        return ['type' => $parentType, 'id' => $parentId] + $info;
    }
}
