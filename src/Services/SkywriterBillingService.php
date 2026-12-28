<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterBillingAccountDTO;
use TinyTickets\Dto\SkywriterInvoiceDraftDTO;
use TinyTickets\Dto\SkywriterRateCardDTO;
use TinyTickets\Dto\SkywriterUsageRollupDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\FixedDecimal;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Deterministic metered showback/chargeback and invoice-draft contracts.
 * Billing is disabled until explicitly enabled with a finance/legal review
 * acknowledgement; core calculates and exports metadata only and never
 * charges, stores payment credentials or runs a tax/ERP engine.
 */
final class SkywriterBillingService
{
    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterService $skywriter,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly AppSettingsService $appSettings,
        private readonly bool $readOnly = false,
        private readonly ?ApprovalService $approvals = null,
        private readonly ?\Closure $projectLookup = null,
        private readonly ?\Closure $customerOrganisationLookup = null,
        private readonly ?\Closure $contractLookup = null,
        private readonly ?\Closure $assetRepositoryProvider = null,
    ) {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return string[] */
    private function configIds(string $key, array $fallback = []): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : (is_string($row) ? $row : '');
            if ($id !== '' && !in_array($id, $out, true)) $out[] = $id;
        }
        return $out === [] ? $fallback : $out;
    }

    private function labelFor(string $key, string $id): string
    {
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) return (string) ($row['label'] ?? $id);
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    /** @return array<string, mixed> */
    private function limits(): array
    {
        $raw = $this->config()['billingLimits'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function scale(): int
    {
        return max(0, min(6, (int) ($this->limits()['roundingScale'] ?? FixedDecimal::SCALE)));
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Skywriter billing records cannot be changed.', 'read_only');
        }
    }

    private function assertControlPlane(AuthContextDTO $ctx): void
    {
        $this->skywriter->assertControlPlaneAvailable($ctx);
    }

    private function billingSettings(AuthContextDTO $ctx): array
    {
        try {
            return $this->appSettings->read($ctx->tenant->id, SkywriterService::SETTINGS_ID);
        } catch (\Throwable) {
            return [];
        }
    }

    public function billingMode(AuthContextDTO $ctx): string
    {
        $settings = $this->billingSettings($ctx);
        $mode = trim((string) ($settings['billingMode'] ?? $this->config()['defaultBillingMode'] ?? 'disabled'));
        return in_array($mode, $this->configIds('billingModes', ['disabled']), true) ? $mode : 'disabled';
    }

    public function billingEnabled(AuthContextDTO $ctx): bool
    {
        if ($this->billingMode($ctx) === 'disabled') {
            return false;
        }
        return ($this->billingSettings($ctx)['billingAckFinanceReview'] ?? false) === true;
    }

    private function assertBillingEnabled(AuthContextDTO $ctx): void
    {
        $settings = $this->billingSettings($ctx);
        $mode = $this->billingMode($ctx);
        if ($mode === 'disabled') {
            throw HttpException::conflict('Skywriter billing is disabled. Enable showback or chargeback mode in Skywriter settings first.', 'billing_disabled', ['billingMode' => 'disabled']);
        }
        if (($settings['billingAckFinanceReview'] ?? false) !== true) {
            throw HttpException::conflict('Acknowledge the Skywriter finance/legal review before using billing or showback.', 'billing_enablement_ack_required', ['billingMode' => $mode]);
        }
    }

    /** @param array<string, mixed> $object */
    private function assertCan(AuthContextDTO $ctx, string $objectType, string $operation, array $object): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' this Skywriter billing resource.');
        }
    }

    /** @param array<string, mixed> $object @return array<string, mixed> */
    private function access(AuthContextDTO $ctx, string $objectType, array $object): array
    {
        return $this->authorization->accessMap($ctx, $objectType, $object);
    }

    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
        }
    }

    private function boolInput(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) return $value;
        if (is_int($value)) return $value !== 0;
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) return true;
            if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) return false;
        }
        return $default;
    }

    /** @return array<string, mixed> */
    private function billingOptions(): array
    {
        $config = $this->config();
        return [
            'billingModes' => $config['billingModes'] ?? [],
            'scopeOptions' => $config['billingRateCardScopes'] ?? [],
            'unitOptions' => $config['billingPricingUnits'] ?? [],
            'cadenceOptions' => $config['billingCadences'] ?? [],
            'resourceClasses' => $config['billingResourceClasses'] ?? [],
            'accountStatuses' => $config['billingAccountStatuses'] ?? [],
            'statementCadences' => $config['billingStatementCadences'] ?? [],
            'invoiceStatuses' => $config['billingInvoiceStatuses'] ?? [],
            'showbackGroupings' => $config['billingShowbackGroupings'] ?? [],
            'metrics' => $config['metrics'] ?? [],
            'limits' => $this->limits(),
            'rounding' => [
                'scale' => $this->scale(),
                'mode' => (string) ($this->limits()['roundingMode'] ?? 'half_up'),
                'policy' => 'Fixed six-decimal half-up rounding with provenance rollups retained; no floating-point accumulation.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function billingState(AuthContextDTO $ctx): array
    {
        $mode = $this->billingMode($ctx);
        $settings = $this->billingSettings($ctx);
        return [
            'mode' => $mode,
            'enabled' => $mode !== 'disabled' && ($settings['billingAckFinanceReview'] ?? false) === true,
            'financeAck' => ($settings['billingAckFinanceReview'] ?? false) === true,
            'chargingDisabled' => true,
            'billingMode' => $mode,
            'roundingScale' => $this->scale(),
        ];
    }

    /** @return array<string, bool> */
    private function rateCardPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'rate-cards', 'tenantId' => $ctx->tenant->id];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_rate_card', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_rate_card', 'manage', $base),
            'canApprove' => $this->authorization->can($ctx, 'skywriter_rate_card', 'approve', $base),
            'canDelete' => $this->authorization->can($ctx, 'skywriter_rate_card', 'delete', $base),
        ];
    }

    /** @return array<string, bool> */
    private function billingAccountPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'billing-accounts', 'tenantId' => $ctx->tenant->id];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_billing_account', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_billing_account', 'manage', $base),
            'canDelete' => $this->authorization->can($ctx, 'skywriter_billing_account', 'delete', $base),
        ];
    }

    /** @return array<string, bool> */
    private function invoicePermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'invoice-drafts', 'tenantId' => $ctx->tenant->id];
        return [
            'canCreate' => $this->authorization->can($ctx, 'skywriter_invoice_draft', 'create', $base),
            'canManage' => $this->authorization->can($ctx, 'skywriter_invoice_draft', 'manage', $base),
            'canApprove' => $this->authorization->can($ctx, 'skywriter_invoice_draft', 'approve', $base),
            'canExport' => $this->authorization->can($ctx, 'skywriter_invoice_draft', 'export', $base),
            'canVoid' => $this->authorization->can($ctx, 'skywriter_invoice_draft', 'void', $base),
        ];
    }

    /** @return array<string, bool> */
    private function reportPermissions(AuthContextDTO $ctx): array
    {
        $base = ['id' => 'showback', 'tenantId' => $ctx->tenant->id];
        return [
            'canRead' => $this->authorization->can($ctx, 'skywriter_billing_report', 'read', $base),
            'canExport' => $this->authorization->can($ctx, 'skywriter_billing_report', 'export', $base),
        ];
    }

    // ---------------------------------------------------------------- rate cards

    /** @return array<string, mixed> */
    public function listRateCards(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_rate_card', 'read', ['id' => 'rate-cards', 'tenantId' => $ctx->tenant->id]);
        $scope = trim((string) ($filters['scope'] ?? ''));
        $scopeId = trim((string) ($filters['scopeId'] ?? ''));
        $metric = trim((string) ($filters['metric'] ?? ''));
        $resourceClass = trim((string) ($filters['resourceClass'] ?? ''));
        $approvalState = trim((string) ($filters['approvalState'] ?? ''));
        $active = isset($filters['active']) && $filters['active'] !== '' ? $this->boolInput($filters['active'], true) : null;
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->rateCardsForTenant($ctx->tenant->id) as $card) {
            if ($scope !== '' && $card->scope !== $scope) continue;
            if ($scopeId !== '' && ($card->projectId ?? '') !== $scopeId && ($card->siteId ?? '') !== $scopeId) continue;
            if ($metric !== '' && $card->metric !== $metric) continue;
            if ($resourceClass !== '' && $card->resourceClass !== $resourceClass) continue;
            if ($approvalState !== '' && $card->approvalState !== $approvalState) continue;
            if ($active !== null && $card->active !== $active) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$card->id, $card->name, $card->description, $card->metric, $card->resourceClass, $card->scope, (string) $card->projectId, (string) $card->siteId])), $search)) continue;
            $items[] = $this->rateCardView($ctx, $card);
        }
        return [
            'items' => $items,
            'total' => count($items),
            'filters' => ['scope' => $scope, 'scopeId' => $scopeId, 'metric' => $metric, 'resourceClass' => $resourceClass, 'approvalState' => $approvalState, 'active' => $active, 'search' => $search],
            'billing' => $this->billingState($ctx),
            'permissions' => $this->rateCardPermissions($ctx),
            'options' => $this->billingOptions(),
        ];
    }

    /** @return array<string, mixed> */
    public function showRateCard(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $card = $this->findRateCardOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_rate_card', 'read', ['id' => $card->id, 'tenantId' => $ctx->tenant->id]);
        return $this->rateCardView($ctx, $card);
    }

    /** @return array<string, mixed> */
    public function createRateCard(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $this->assertCan($ctx, 'skywriter_rate_card', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id]);
        $max = max(1, (int) ($this->limits()['maxRateCardsPerTenant'] ?? 100));
        if (count($this->repo->rateCardsForTenant($ctx->tenant->id)) >= $max) {
            throw HttpException::conflict('This tenant has reached the maximum number of Skywriter rate cards.', 'rate_card_limit_exceeded', ['maxRateCards' => $max]);
        }
        $errors = [];
        $normalized = $this->validateRateCardInput($ctx, $input, null, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now();
        $card = new SkywriterRateCardDTO(
            id: Ids::new('swrc'),
            tenantId: $ctx->tenant->id,
            name: $normalized['name'],
            description: $normalized['description'],
            scope: $normalized['scope'],
            projectId: $normalized['projectId'],
            siteId: $normalized['siteId'],
            resourceClass: $normalized['resourceClass'],
            metric: $normalized['metric'],
            pricing: $normalized['pricing'],
            active: $normalized['active'],
            approvalState: 'pending_approval',
            createdBy: $ctx->actorId() ?? '',
            updatedBy: $ctx->actorId() ?? '',
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->saveRateCard($card);
        $this->publish($ctx, 'rate_card.created', $this->rateCardEventPayload($card), 'rate-card-created-' . $card->id);
        $card = $this->requestRateCardApproval($ctx, $card);
        $this->repo->saveRateCard($card);
        return $this->rateCardView($ctx, $card);
    }

    /** @return array<string, mixed> */
    public function updateRateCard(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $card = $this->findRateCardOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_rate_card', 'update', ['id' => $card->id, 'tenantId' => $ctx->tenant->id]);
        $errors = [];
        $existing = $card->toArray();
        unset($existing['id'], $existing['tenantId'], $existing['approvalState'], $existing['approvalId'], $existing['approvedBy'], $existing['approvedAt'], $existing['createdBy'], $existing['updatedBy'], $existing['createdAt'], $existing['updatedAt']);
        $normalized = $this->validateRateCardInput($ctx, array_merge($existing, $input), $card, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        if ($card->approvalId !== '' && $this->approvals !== null && $card->approvalState === 'pending_approval') {
            try { $this->approvals->cancel($ctx, $card->approvalId, ['note' => 'Rate card updated; superseded by new approval request.']); } catch (\Throwable) {}
        }
        $card->name = $normalized['name'];
        $card->description = $normalized['description'];
        $card->scope = $normalized['scope'];
        $card->projectId = $normalized['projectId'];
        $card->siteId = $normalized['siteId'];
        $card->resourceClass = $normalized['resourceClass'];
        $card->metric = $normalized['metric'];
        $card->pricing = $normalized['pricing'];
        $card->active = $normalized['active'];
        $card->approvalState = 'pending_approval';
        $card->approvalId = '';
        $card->approvedBy = '';
        $card->approvedAt = '';
        $card->updatedBy = $ctx->actorId() ?? '';
        $card->updatedAt = Dates::now();
        $card = $this->requestRateCardApproval($ctx, $card);
        $this->repo->saveRateCard($card);
        $this->publish($ctx, 'rate_card.updated', $this->rateCardEventPayload($card), 'rate-card-updated-' . $card->id . '-' . $card->updatedAt);
        return $this->rateCardView($ctx, $card);
    }

    /** @return array<string, mixed> */
    public function deleteRateCard(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $card = $this->findRateCardOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_rate_card', 'delete', ['id' => $card->id, 'tenantId' => $ctx->tenant->id]);
        foreach ($this->repo->invoiceDraftsForTenant($ctx->tenant->id) as $draft) {
            if ($draft->status === 'void') continue;
            foreach ($draft->lines as $line) {
                if ((string) ($line['rateCardId'] ?? '') === $card->id) {
                    throw HttpException::conflict('This rate card is referenced by a non-void invoice draft.', 'rate_card_in_use', ['rateCardId' => $card->id, 'invoiceDraftId' => $draft->id]);
                }
            }
        }
        if ($card->approvalId !== '' && $this->approvals !== null && $card->approvalState === 'pending_approval') {
            try { $this->approvals->cancel($ctx, $card->approvalId, ['note' => 'Rate card deleted.']); } catch (\Throwable) {}
        }
        $payload = $this->rateCardEventPayload($card);
        $this->repo->deleteRateCard($ctx->tenant->id, $card->id);
        $this->publish($ctx, 'rate_card.deleted', $payload, 'rate-card-deleted-' . $card->id);
        return ['id' => $card->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    public function decideRateCardApproval(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $card = $this->findRateCardOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_rate_card', 'approve', ['id' => $card->id, 'tenantId' => $ctx->tenant->id]);
        if ($card->approvalState !== 'pending_approval') {
            throw HttpException::conflict('This rate card is not awaiting approval.', 'invalid_rate_card_state', ['approvalState' => $card->approvalState]);
        }
        if ($card->approvalId === '' || $this->approvals === null) {
            throw HttpException::conflict('This rate card has no approval request.', 'approval_not_found');
        }
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject'], true)) throw HttpException::validation(['action' => 'Select approve or reject.']);
        $note = trim((string) ($input['note'] ?? ''));
        if ($action === 'reject' && mb_strlen($note) < 3) throw HttpException::validation(['note' => 'Enter a short reason for rejecting this rate card.']);
        $detail = $this->approvals->decide($ctx, $card->approvalId, ['action' => $action, 'note' => $note]);
        $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
        $now = Dates::now();
        if ($action === 'approve') {
            $card->approvalState = 'approved';
            $card->approvedBy = $ctx->actorId() ?? '';
            $card->approvedAt = $now;
            $event = 'rate_card.approved';
        } else {
            $card->approvalState = 'rejected';
            $card->approvedBy = '';
            $card->approvedAt = '';
            $event = 'rate_card.rejected';
        }
        $card->updatedBy = $ctx->actorId() ?? '';
        $card->updatedAt = $now;
        $this->repo->saveRateCard($card);
        $this->publish($ctx, $event, $this->rateCardEventPayload($card) + ['approvalStatus' => (string) ($approval['status'] ?? '')], $event . '-' . $card->id . '-' . $now);
        return ['rateCard' => $this->rateCardView($ctx, $card), 'approval' => $approval];
    }

    /** Queue a fresh approval request after tenant import/clone resets the financial lifecycle. */
    public function queueTransferredRateCardApproval(AuthContextDTO $ctx, SkywriterRateCardDTO $card): SkywriterRateCardDTO
    {
        $card->approvalState = 'pending_approval';
        $card->approvalId = '';
        $card->approvedBy = '';
        $card->approvedAt = '';
        $card = $this->requestRateCardApproval($ctx, $card);
        $this->repo->saveRateCard($card);
        return $card;
    }

    /** @return array{type:string,id:string,reference:string,title:string,createdById:?string} */
    public function rateCardApprovalParent(AuthContextDTO $ctx, string $id): array
    {
        $card = $this->findRateCardOrFail($ctx, $id);
        return [
            'type' => 'skywriter_rate_card',
            'id' => $card->id,
            'reference' => $card->id,
            'title' => 'Skywriter rate card ' . $card->name,
            'createdById' => $card->createdBy !== '' ? $card->createdBy : null,
        ];
    }

    private function requestRateCardApproval(AuthContextDTO $ctx, SkywriterRateCardDTO $card): SkywriterRateCardDTO
    {
        $gate = $this->config()['billingGates']['rateCardApproval'] ?? [];
        $required = is_array($gate) ? (($gate['requireApproval'] ?? true) !== false) : true;
        if (!$required || $this->approvals === null) {
            $card->approvalState = $required ? 'pending_approval' : 'approved';
            return $card;
        }
        $chains = $this->config()['approvalChains'] ?? [];
        $chain = is_array($chains['rate_card'] ?? null) ? $chains['rate_card'] : (is_array($chains['default'] ?? null) ? $chains['default'] : []);
        $steps = is_array($chain['steps'] ?? null) && $chain['steps'] !== []
            ? $chain['steps']
            : [['name' => 'Skywriter billing approver', 'approverType' => 'role', 'approverId' => SkywriterPolicies::ROLE_BILLING_APPROVER]];
        $created = $this->approvals->create($ctx, [
            'parentType' => 'skywriter_rate_card',
            'parentId' => $card->id,
            'chainName' => trim((string) ($chain['chainName'] ?? 'Skywriter rate card approval')) ?: 'Skywriter rate card approval',
            'title' => trim((string) ($chain['title'] ?? ('Rate card approval: ' . $card->name))) ?: ('Rate card approval: ' . $card->name),
            'mode' => trim((string) ($chain['mode'] ?? 'single')) ?: 'single',
            'steps' => $steps,
        ], true);
        $card->approvalId = (string) ($created['approval']['id'] ?? '');
        $card->approvalState = 'pending_approval';
        $this->publish($ctx, 'rate_card.approval_requested', $this->rateCardEventPayload($card) + ['approvalId' => $card->approvalId], 'rate-card-approval-' . $card->id . '-' . $card->approvalId);
        return $card;
    }

    /** @return array<string, mixed> */
    private function rateCardEventPayload(SkywriterRateCardDTO $card): array
    {
        return [
            'rateCardId' => $card->id, 'rateCardName' => $card->name, 'scope' => $card->scope,
            'projectId' => $card->projectId, 'siteId' => $card->siteId, 'metric' => $card->metric,
            'resourceClass' => $card->resourceClass, 'active' => $card->active,
            'approvalState' => $card->approvalState, 'lineCount' => count($card->pricing),
        ];
    }

    /** @return array<string, mixed> */
    private function rateCardView(AuthContextDTO $ctx, SkywriterRateCardDTO $card): array
    {
        $raw = $card->toArray();
        $raw['scopeLabel'] = $this->labelFor('billingRateCardScopes', $card->scope);
        $raw['metricLabel'] = $this->metricLabel($card->metric);
        $raw['resourceClassLabel'] = $this->labelFor('billingResourceClasses', $card->resourceClass);
        $raw['approvalStateLabel'] = $this->labelFor('billingRateCardApprovalStates', $card->approvalState);
        if ($card->projectId !== null && $card->projectId !== '') {
            $project = $this->projectLookup ? ($this->projectLookup)($ctx->tenant->id, $card->projectId) : null;
            $raw['projectName'] = is_array($project) ? (string) ($project['name'] ?? $card->projectId) : $card->projectId;
        } else {
            $raw['projectName'] = '';
        }
        if ($card->siteId !== null && $card->siteId !== '') {
            $raw['siteName'] = $this->repo->findSite($card->siteId)?->name ?? $card->siteId;
        } else {
            $raw['siteName'] = '';
        }
        if ($card->approvalId !== '' && $this->approvals !== null) {
            try {
                $detail = $this->approvals->show($ctx, $card->approvalId);
                $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
                if ($approval !== []) {
                    $raw['approvalTitle'] = (string) ($approval['title'] ?? '');
                    $raw['approvalStatus'] = (string) ($approval['status'] ?? '');
                }
            } catch (\Throwable) {
            }
        }
        $raw['access'] = $this->access($ctx, 'skywriter_rate_card', ['id' => $card->id, 'tenantId' => $ctx->tenant->id]);
        $enabled = $this->billingEnabled($ctx);
        $raw['permissions'] = [
            'canManage' => $enabled && (bool) ($raw['access']['manage'] ?? false),
            'canDelete' => $enabled && (bool) ($raw['access']['delete'] ?? false),
            'canApprove' => $enabled && $card->approvalState === 'pending_approval' && (bool) ($raw['access']['approve'] ?? false),
        ];
        return $raw;
    }

    /** @param array<string, mixed> $input @param array<string, string> $errors @return array<string, mixed> */
    private function validateRateCardInput(AuthContextDTO $ctx, array $input, ?SkywriterRateCardDTO $existing, array &$errors): array
    {
        $this->rejectSensitiveInput($input, $errors);
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Rate card name must be between 2 and 120 characters.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $scope = trim((string) ($input['scope'] ?? 'tenant'));
        if (!in_array($scope, $this->configIds('billingRateCardScopes', SkywriterRateCardDTO::SCOPES), true)) {
            $errors['scope'] = 'Select a valid rate card scope.';
            $scope = 'tenant';
        }
        $projectId = trim((string) ($input['projectId'] ?? ''));
        $siteId = trim((string) ($input['siteId'] ?? ''));
        if ($scope === 'tenant') {
            if ($projectId !== '') $errors['projectId'] = 'Tenant-scoped rate cards cannot target a project.';
            if ($siteId !== '') $errors['siteId'] = 'Tenant-scoped rate cards cannot target a site.';
            $projectId = '';
            $siteId = '';
        } elseif ($scope === 'project') {
            if ($siteId !== '') $errors['siteId'] = 'Project-scoped rate cards cannot target a site.';
            $siteId = '';
            if ($projectId === '') {
                $errors['projectId'] = 'Choose a project for this rate card.';
            } elseif ($this->projectLookup !== null && ($this->projectLookup)($ctx->tenant->id, $projectId) === null) {
                $errors['projectId'] = 'Choose an existing project in this tenant.';
            }
        } else {
            if ($projectId !== '') $errors['projectId'] = 'Site-scoped rate cards cannot target a project.';
            $projectId = '';
            if ($siteId === '') {
                $errors['siteId'] = 'Choose a site for this rate card.';
            } elseif ($this->repo->findSite($siteId) === null) {
                $errors['siteId'] = 'Choose an existing Skywriter site.';
            }
        }
        $resourceClass = trim((string) ($input['resourceClass'] ?? ''));
        $metric = trim((string) ($input['metric'] ?? ''));
        if (!in_array($resourceClass, $this->configIds('billingResourceClasses'), true)) {
            $errors['resourceClass'] = 'Select a valid billing resource class.';
        }
        if (!in_array($metric, $this->metricIds(), true)) {
            $errors['metric'] = 'Select a valid Skywriter usage metric.';
        }
        $pricing = $this->validatePricingLines($input['pricing'] ?? [], $metric, $resourceClass, $errors);
        return [
            'name' => $name,
            'description' => $description,
            'scope' => $scope,
            'projectId' => $projectId !== '' ? $projectId : null,
            'siteId' => $siteId !== '' ? $siteId : null,
            'resourceClass' => $resourceClass,
            'metric' => $metric,
            'pricing' => $pricing,
            'active' => array_key_exists('active', $input) ? $this->boolInput($input['active'], true) : ($existing?->active ?? true),
        ];
    }

    /** @return string[] */
    private function metricIds(): array
    {
        $ids = [];
        foreach (($this->config()['metrics'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') !== '') $ids[] = (string) $row['id'];
        }
        return $ids;
    }

    private function metricLabel(string $metric): string
    {
        foreach (($this->config()['metrics'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $metric) return (string) ($row['label'] ?? $metric);
        }
        return $metric;
    }

    /** @param array<string, string> $errors @return array<int, array<string, mixed>> */
    private function validatePricingLines(mixed $raw, string $cardMetric, string $cardResourceClass, array &$errors): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') $raw = [];
            else {
                try { $raw = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); } catch (\Throwable) {
                    $errors['pricing'] = 'Pricing lines must be valid JSON.';
                    return [];
                }
            }
        }
        if (!is_array($raw) || $raw === []) {
            if (!isset($errors['pricing'])) $errors['pricing'] = 'Add at least one pricing line.';
            return [];
        }
        $max = max(1, (int) ($this->limits()['maxPricingLines'] ?? 16));
        if (count($raw) > $max) {
            $errors['pricing'] = 'A rate card supports at most ' . $max . ' pricing lines.';
            return [];
        }
        $unitIds = $this->configIds('billingPricingUnits', ['token', 'currency']);
        $cadenceIds = $this->configIds('billingCadences', ['one_time', 'monthly']);
        $metricIds = $this->metricIds();
        $classIds = $this->configIds('billingResourceClasses');
        $maxAmount = FixedDecimal::normalize((string) ($this->limits()['maxAmount'] ?? 1000000000), false, $this->scale()) ?? '1000000000.000000';
        $maxQuantity = FixedDecimal::normalize((string) ($this->limits()['maxQuantity'] ?? 1000000000), false, $this->scale()) ?? '1000000000.000000';
        $out = [];
        $seen = [];
        foreach (array_values($raw) as $index => $line) {
            $label = 'Pricing line ' . ($index + 1);
            if (!is_array($line)) {
                $errors['pricing'] = $label . ' is invalid.';
                continue;
            }
            $unit = strtolower(trim((string) ($line['unit'] ?? 'token')));
            if (!in_array($unit, $unitIds, true)) {
                $errors['pricing'] = $label . ' must use token or currency.';
                continue;
            }
            $cadence = strtolower(trim((string) ($line['cadence'] ?? 'monthly')));
            if (!in_array($cadence, $cadenceIds, true)) {
                $errors['pricing'] = $label . ' must use a supported cadence.';
                continue;
            }
            $amount = FixedDecimal::normalize($line['amount'] ?? null, false, $this->scale());
            if ($amount === null || FixedDecimal::cmp($amount, $maxAmount, $this->scale()) > 0) {
                $errors['pricing'] = $label . ' needs a valid non-negative amount.';
                continue;
            }
            $currencyRaw = strtoupper(trim((string) ($line['currency'] ?? '')));
            if ($unit === 'currency') {
                if (preg_match('/^[A-Z]{3}$/', $currencyRaw) !== 1) {
                    $errors['pricing'] = $label . ' needs a 3-letter currency code.';
                    continue;
                }
                $currency = $currencyRaw;
            } else {
                if ($currencyRaw !== '') {
                    $errors['pricing'] = $label . ' is a token line and must not carry a currency.';
                    continue;
                }
                $currency = null;
            }
            $lineMetric = trim((string) ($line['metric'] ?? '')) ?: $cardMetric;
            if (!in_array($lineMetric, $metricIds, true) || ($cardMetric !== '' && $lineMetric !== $cardMetric)) {
                $errors['pricing'] = $label . ' metric must match a valid rate-card metric.';
                continue;
            }
            $lineClass = trim((string) ($line['resourceClass'] ?? '')) ?: $cardResourceClass;
            if (!in_array($lineClass, $classIds, true) || ($cardResourceClass !== '' && $lineClass !== $cardResourceClass)) {
                $errors['pricing'] = $label . ' resource class must match a valid rate-card resource class.';
                continue;
            }
            $effectiveFrom = $this->normalizeDateBoundary($line['effectiveFrom'] ?? '', false);
            $effectiveTo = $this->normalizeDateBoundary($line['effectiveTo'] ?? '', true);
            if (($line['effectiveFrom'] ?? '') !== '' && $effectiveFrom === null) $errors['pricing'] = $label . ' has an invalid effective-from date.';
            if (($line['effectiveTo'] ?? '') !== '' && $effectiveTo === null) $errors['pricing'] = $label . ' has an invalid effective-to date.';
            if ($effectiveFrom !== null && $effectiveTo !== null && $effectiveFrom !== '' && $effectiveTo !== '' && $effectiveTo < $effectiveFrom) {
                $errors['pricing'] = $label . ' effective-to date must be on or after effective-from.';
            }
            $priority = array_key_exists('priority', $line) && $line['priority'] !== '' && $line['priority'] !== null ? (int) $line['priority'] : 0;
            if ($priority < 0 || $priority > 1000) $errors['pricing'] = $label . ' priority must be between 0 and 1000.';
            $includedRaw = $line['includedQuantity'] ?? '';
            $included = $includedRaw === '' || $includedRaw === null ? FixedDecimal::zero($this->scale()) : FixedDecimal::normalize($includedRaw, false, $this->scale());
            if ($included === null || FixedDecimal::cmp($included, $maxQuantity, $this->scale()) > 0) {
                $errors['pricing'] = $label . ' included quantity must be non-negative.';
                $included = FixedDecimal::zero($this->scale());
            }
            $tiers = $this->validateTiers($line['tiers'] ?? [], $label, $maxAmount, $errors);
            $key = $unit . '|' . ($currency ?? '') . '|' . $cadence;
            if (isset($seen[$key])) {
                $errors['pricing'] = $label . ' duplicates another pricing line for the same unit, currency and cadence.';
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'unit' => $unit, 'amount' => $amount, 'cadence' => $cadence,
                'perSeat' => $this->boolInput($line['perSeat'] ?? false, false),
                'currency' => $currency, 'metric' => $lineMetric, 'resourceClass' => $lineClass,
                'effectiveFrom' => $effectiveFrom ?? '', 'effectiveTo' => $effectiveTo ?? '',
                'priority' => max(0, min(1000, $priority)), 'includedQuantity' => $included, 'tiers' => $tiers,
            ];
        }
        return $out;
    }

    /** @param array<string, string> $errors @return array<int, array{upTo:?string,amount:string}> */
    private function validateTiers(mixed $raw, string $label, string $maxAmount, array &$errors): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') $raw = [];
            else {
                try { $raw = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); } catch (\Throwable) {
                    $errors['pricing'] = $label . ' tiers must be valid JSON.';
                    return [];
                }
            }
        }
        if ($raw === null || $raw === '') return [];
        if (!is_array($raw)) {
            $errors['pricing'] = $label . ' tiers must be a list.';
            return [];
        }
        $max = max(1, (int) ($this->limits()['maxTiersPerLine'] ?? 12));
        if (count($raw) > $max) {
            $errors['pricing'] = $label . ' supports at most ' . $max . ' tiers.';
            return [];
        }
        $out = [];
        $previous = FixedDecimal::zero($this->scale());
        $seenUnlimited = false;
        foreach (array_values($raw) as $index => $tier) {
            if (!is_array($tier)) {
                $errors['pricing'] = $label . ' tier ' . ($index + 1) . ' is invalid.';
                continue;
            }
            $amount = FixedDecimal::normalize($tier['amount'] ?? null, false, $this->scale());
            if ($amount === null || FixedDecimal::cmp($amount, $maxAmount, $this->scale()) > 0) {
                $errors['pricing'] = $label . ' tier ' . ($index + 1) . ' needs a valid non-negative amount.';
                continue;
            }
            $upToRaw = $tier['upTo'] ?? null;
            if ($upToRaw === null || $upToRaw === '') {
                $upTo = null;
                if ($seenUnlimited) {
                    $errors['pricing'] = $label . ' supports at most one open-ended final tier.';
                    continue;
                }
                $seenUnlimited = true;
            } else {
                $upTo = FixedDecimal::normalize($upToRaw, false, $this->scale());
                if ($upTo === null || FixedDecimal::cmp($upTo, FixedDecimal::zero($this->scale()), $this->scale()) <= 0 || FixedDecimal::cmp($upTo, $previous, $this->scale()) <= 0) {
                    $errors['pricing'] = $label . ' tier thresholds must increase.';
                    continue;
                }
                if ($seenUnlimited) {
                    $errors['pricing'] = $label . ' cannot add a bounded tier after an open-ended tier.';
                    continue;
                }
                $previous = $upTo;
            }
            $out[] = ['upTo' => $upTo, 'amount' => $amount];
        }
        return $out;
    }

    // ---------------------------------------------------------------- billing accounts

    /** @return array<string, mixed> */
    public function listBillingAccounts(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_billing_account', 'read', ['id' => 'billing-accounts', 'tenantId' => $ctx->tenant->id]);
        $status = trim((string) ($filters['status'] ?? ''));
        $currency = strtoupper(trim((string) ($filters['currency'] ?? '')));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->billingAccountsForTenant($ctx->tenant->id) as $account) {
            if ($status !== '' && $account->status !== $status) continue;
            if ($currency !== '' && $account->currency !== $currency) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$account->id, $account->name, $account->description, $account->costCenter, $account->billingContactRef, $account->currency, (string) $account->customerOrganisationId, (string) $account->contractId, (string) $account->projectId])), $search)) continue;
            $items[] = $this->billingAccountView($ctx, $account);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['status' => $status, 'currency' => $currency, 'search' => $search],
            'billing' => $this->billingState($ctx),
            'permissions' => $this->billingAccountPermissions($ctx),
            'options' => $this->billingOptions(),
        ];
    }

    /** @return array<string, mixed> */
    public function showBillingAccount(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $account = $this->findBillingAccountOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_billing_account', 'read', ['id' => $account->id, 'tenantId' => $ctx->tenant->id]);
        return $this->billingAccountView($ctx, $account);
    }

    /** @return array<string, mixed> */
    public function createBillingAccount(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $this->assertCan($ctx, 'skywriter_billing_account', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id]);
        $max = max(1, (int) ($this->limits()['maxBillingAccountsPerTenant'] ?? 100));
        if (count($this->repo->billingAccountsForTenant($ctx->tenant->id)) >= $max) {
            throw HttpException::conflict('This tenant has reached the maximum number of Skywriter billing accounts.', 'billing_account_limit_exceeded', ['maxBillingAccounts' => $max]);
        }
        $errors = [];
        $normalized = $this->validateBillingAccountInput($ctx, $input, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $now = Dates::now();
        $account = new SkywriterBillingAccountDTO(
            id: Ids::new('swba'), tenantId: $ctx->tenant->id, name: $normalized['name'],
            description: $normalized['description'], customerOrganisationId: $normalized['customerOrganisationId'],
            contractId: $normalized['contractId'], projectId: $normalized['projectId'],
            costCenter: $normalized['costCenter'], billingContactRef: $normalized['billingContactRef'],
            currency: $normalized['currency'], statementCadence: $normalized['statementCadence'],
            status: $normalized['status'], createdBy: $ctx->actorId() ?? '', updatedBy: $ctx->actorId() ?? '',
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveBillingAccount($account);
        $this->publish($ctx, 'billing_account.created', $this->billingAccountEventPayload($account), 'billing-account-created-' . $account->id);
        return $this->billingAccountView($ctx, $account);
    }

    /** @return array<string, mixed> */
    public function updateBillingAccount(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $account = $this->findBillingAccountOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_billing_account', 'update', ['id' => $account->id, 'tenantId' => $ctx->tenant->id]);
        $errors = [];
        $existing = $account->toArray();
        unset($existing['id'], $existing['tenantId'], $existing['createdBy'], $existing['updatedBy'], $existing['createdAt'], $existing['updatedAt']);
        $normalized = $this->validateBillingAccountInput($ctx, array_merge($existing, $input), $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $account->name = $normalized['name'];
        $account->description = $normalized['description'];
        $account->customerOrganisationId = $normalized['customerOrganisationId'];
        $account->contractId = $normalized['contractId'];
        $account->projectId = $normalized['projectId'];
        $account->costCenter = $normalized['costCenter'];
        $account->billingContactRef = $normalized['billingContactRef'];
        $account->currency = $normalized['currency'];
        $account->statementCadence = $normalized['statementCadence'];
        $account->status = $normalized['status'];
        $account->updatedBy = $ctx->actorId() ?? '';
        $account->updatedAt = Dates::now();
        $this->repo->saveBillingAccount($account);
        $this->publish($ctx, 'billing_account.updated', $this->billingAccountEventPayload($account), 'billing-account-updated-' . $account->id . '-' . $account->updatedAt);
        return $this->billingAccountView($ctx, $account);
    }

    /** @return array<string, mixed> */
    public function deleteBillingAccount(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $account = $this->findBillingAccountOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_billing_account', 'delete', ['id' => $account->id, 'tenantId' => $ctx->tenant->id]);
        foreach ($this->repo->invoiceDraftsForTenant($ctx->tenant->id) as $draft) {
            if ($draft->status !== 'void' && $draft->billingAccountId === $account->id) {
                throw HttpException::conflict('This billing account is referenced by a non-void invoice draft.', 'billing_account_in_use', ['billingAccountId' => $account->id, 'invoiceDraftId' => $draft->id]);
            }
        }
        $payload = $this->billingAccountEventPayload($account);
        $this->repo->deleteBillingAccount($ctx->tenant->id, $account->id);
        $this->publish($ctx, 'billing_account.deleted', $payload, 'billing-account-deleted-' . $account->id);
        return ['id' => $account->id, 'deleted' => true];
    }

    /** @return array<string, mixed> */
    private function billingAccountEventPayload(SkywriterBillingAccountDTO $account): array
    {
        return [
            'billingAccountId' => $account->id, 'billingAccountName' => $account->name,
            'currency' => $account->currency, 'statementCadence' => $account->statementCadence,
            'status' => $account->status, 'costCenter' => $account->costCenter,
            'customerOrganisationId' => $account->customerOrganisationId, 'contractId' => $account->contractId,
            'projectId' => $account->projectId,
        ];
    }

    /** @return array<string, mixed> */
    private function billingAccountView(AuthContextDTO $ctx, SkywriterBillingAccountDTO $account): array
    {
        $raw = $account->toArray();
        $raw['currencyLabel'] = $account->currency;
        $raw['statusLabel'] = $this->labelFor('billingAccountStatuses', $account->status);
        $raw['statementCadenceLabel'] = $this->labelFor('billingStatementCadences', $account->statementCadence);
        $org = $account->customerOrganisationId !== null && $this->customerOrganisationLookup !== null
            ? ($this->customerOrganisationLookup)($ctx->tenant->id, $account->customerOrganisationId) : null;
        $raw['customerOrganisationName'] = is_array($org) ? (string) ($org['name'] ?? $account->customerOrganisationId) : '';
        $contract = $account->contractId !== null && $this->contractLookup !== null
            ? ($this->contractLookup)($ctx->tenant->id, $account->contractId) : null;
        $raw['contractName'] = is_array($contract) ? (string) ($contract['name'] ?? $account->contractId) : '';
        $project = $account->projectId !== null && $this->projectLookup !== null
            ? ($this->projectLookup)($ctx->tenant->id, $account->projectId) : null;
        $raw['projectName'] = is_array($project) ? (string) ($project['name'] ?? $account->projectId) : '';
        $raw['paymentCredentialsStored'] = false;
        $raw['access'] = $this->access($ctx, 'skywriter_billing_account', ['id' => $account->id, 'tenantId' => $ctx->tenant->id]);
        $enabled = $this->billingEnabled($ctx);
        $raw['permissions'] = [
            'canManage' => $enabled && (bool) ($raw['access']['manage'] ?? false),
            'canDelete' => $enabled && (bool) ($raw['access']['delete'] ?? false),
        ];
        return $raw;
    }

    /** @param array<string, mixed> $input @param array<string, string> $errors @return array<string, mixed> */
    private function validateBillingAccountInput(AuthContextDTO $ctx, array $input, array &$errors): array
    {
        $this->rejectSensitiveInput($input, $errors, true);
        $name = trim((string) ($input['name'] ?? ''));
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) $errors['name'] = 'Billing account name must be between 2 and 120 characters.';
        if (mb_strlen($description) > 1000) $errors['description'] = 'Description must be 1000 characters or fewer.';
        $currency = strtoupper(trim((string) ($input['currency'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) $errors['currency'] = 'Enter a valid 3-letter ISO currency code.';
        $statementCadence = trim((string) ($input['statementCadence'] ?? 'monthly'));
        if (!in_array($statementCadence, $this->configIds('billingStatementCadences', ['monthly', 'quarterly', 'annual']), true)) {
            $errors['statementCadence'] = 'Select a valid statement cadence.';
        }
        $status = trim((string) ($input['status'] ?? 'active'));
        if (!in_array($status, $this->configIds('billingAccountStatuses', SkywriterBillingAccountDTO::STATUSES), true)) {
            $errors['status'] = 'Select a valid billing account status.';
        }
        $costCenter = trim((string) ($input['costCenter'] ?? ''));
        if (strlen($costCenter) > 80) $errors['costCenter'] = 'Cost center must be 80 characters or fewer.';
        $billingContactRef = trim((string) ($input['billingContactRef'] ?? ''));
        if (strlen($billingContactRef) > 160) $errors['billingContactRef'] = 'Billing contact reference must be 160 characters or fewer.';
        $orgId = trim((string) ($input['customerOrganisationId'] ?? ''));
        $contractId = trim((string) ($input['contractId'] ?? ''));
        $projectId = trim((string) ($input['projectId'] ?? ''));
        $org = null;
        if ($orgId !== '') {
            $org = $this->customerOrganisationLookup ? ($this->customerOrganisationLookup)($ctx->tenant->id, $orgId) : null;
            if ($this->customerOrganisationLookup !== null && $org === null) $errors['customerOrganisationId'] = 'Select an existing customer organisation in this tenant.';
        }
        if ($contractId !== '') {
            $contract = $this->contractLookup ? ($this->contractLookup)($ctx->tenant->id, $contractId) : null;
            if ($this->contractLookup !== null && $contract === null) {
                $errors['contractId'] = 'Select an existing contract in this tenant.';
            } elseif (is_array($contract) && $orgId !== '' && (string) ($contract['organisationId'] ?? '') !== $orgId) {
                $errors['contractId'] = 'The selected contract does not belong to the selected customer organisation.';
            } elseif (is_array($contract) && $orgId === '') {
                $orgId = (string) ($contract['organisationId'] ?? '');
            }
        }
        if ($projectId !== '') {
            if ($this->projectLookup !== null && ($this->projectLookup)($ctx->tenant->id, $projectId) === null) {
                $errors['projectId'] = 'Select an existing project in this tenant.';
            }
        }
        return [
            'name' => $name, 'description' => $description,
            'customerOrganisationId' => $orgId !== '' ? $orgId : null,
            'contractId' => $contractId !== '' ? $contractId : null,
            'projectId' => $projectId !== '' ? $projectId : null,
            'costCenter' => $costCenter, 'billingContactRef' => $billingContactRef,
            'currency' => $currency, 'statementCadence' => $statementCadence, 'status' => $status,
        ];
    }

    // ---------------------------------------------------------------- invoice drafts

    /** @return array<string, mixed> */
    public function listInvoiceDrafts(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_invoice_draft', 'read', ['id' => 'invoice-drafts', 'tenantId' => $ctx->tenant->id]);
        $status = trim((string) ($filters['status'] ?? ''));
        $accountId = trim((string) ($filters['billingAccountId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $items = [];
        foreach ($this->repo->invoiceDraftsForTenant($ctx->tenant->id) as $draft) {
            if ($status !== '' && $draft->status !== $status) continue;
            if ($accountId !== '' && $draft->billingAccountId !== $accountId) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$draft->id, $draft->billingAccountId, $draft->status, $draft->periodStart, $draft->periodEnd, $draft->externalRef])), $search)) continue;
            $items[] = $this->invoiceDraftView($ctx, $draft);
        }
        return [
            'items' => $items, 'total' => count($items),
            'filters' => ['status' => $status, 'billingAccountId' => $accountId, 'search' => $search],
            'billing' => $this->billingState($ctx),
            'permissions' => $this->invoicePermissions($ctx),
            'options' => $this->billingOptions(),
        ];
    }

    /** @return array<string, mixed> */
    public function showInvoiceDraft(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $draft = $this->findInvoiceDraftOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_invoice_draft', 'read', ['id' => $draft->id, 'tenantId' => $ctx->tenant->id]);
        return $this->invoiceDraftView($ctx, $draft);
    }

    /** @return array<string, mixed> */
    public function createInvoiceDraft(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $this->assertCan($ctx, 'skywriter_invoice_draft', 'create', ['id' => 'new', 'tenantId' => $ctx->tenant->id]);
        $errors = [];
        $this->rejectSensitiveInput($input, $errors);
        $accountId = trim((string) ($input['billingAccountId'] ?? ''));
        $account = $accountId !== '' ? $this->repo->findBillingAccount($ctx->tenant->id, $accountId) : null;
        if ($account === null) $errors['billingAccountId'] = 'Choose an existing Skywriter billing account.';
        $periodStart = $this->normalizePeriodValue($input['periodStart'] ?? '', false);
        $periodEnd = $this->normalizePeriodValue($input['periodEnd'] ?? '', true);
        if ($periodStart === null) $errors['periodStart'] = 'Enter a valid invoice period start.';
        if ($periodEnd === null) $errors['periodEnd'] = 'Enter a valid invoice period end.';
        if ($periodStart !== null && $periodStart !== '' && $periodEnd !== null && $periodEnd !== '' && $periodEnd < $periodStart) {
            $errors['periodEnd'] = 'Period end must be on or after period start.';
        }
        if ($periodStart !== null && $periodEnd !== null && $periodStart !== '' && $periodEnd !== '') {
            $days = ((int) strtotime($periodEnd) - (int) strtotime($periodStart)) / 86400;
            $maxDays = max(1, (int) ($this->limits()['maxPeriodDays'] ?? 366));
            if ($days > $maxDays) $errors['periodEnd'] = 'Invoice period may span at most ' . $maxDays . ' days.';
        }
        $taxNotes = trim((string) ($input['taxNotes'] ?? ''));
        if (mb_strlen($taxNotes) > 1000) $errors['taxNotes'] = 'Tax notes must be 1000 characters or fewer.';
        if ($errors !== []) throw HttpException::validation($errors);
        $credits = $this->normalizeAdjustments($input['credits'] ?? [], 'credit', $account->currency, $errors);
        $adjustments = $this->normalizeAdjustments($input['adjustments'] ?? [], 'adjustment', $account->currency, $errors);
        if ($errors !== []) throw HttpException::validation($errors);
        $calculation = $this->calculateDraft($ctx, $account, $periodStart, $periodEnd, $credits, $adjustments, $taxNotes);
        $existingDraft = null;
        $voidDraft = null;
        foreach ($this->repo->invoiceDraftsForTenant($ctx->tenant->id) as $draft) {
            if ($draft->billingAccountId !== $account->id || $draft->periodStart !== $periodStart || $draft->periodEnd !== $periodEnd) continue;
            if ($draft->status === 'void') {
                if ($voidDraft === null) $voidDraft = $draft;
                continue;
            }
            $existingDraft = $draft;
            break;
        }
        if ($existingDraft !== null) {
            if (!hash_equals($existingDraft->snapshotHash, $calculation['snapshotHash'])) {
                throw HttpException::conflict('Invoice inputs changed after this period was closed; void or regenerate the existing draft.', 'invoice_snapshot_changed', [
                    'invoiceDraftId' => $existingDraft->id, 'existingSnapshotHash' => $existingDraft->snapshotHash, 'currentSnapshotHash' => $calculation['snapshotHash'],
                ]);
            }
            $view = $this->invoiceDraftView($ctx, $existingDraft);
            $view['idempotentReplay'] = true;
            return $view;
        }
        $max = max(1, (int) ($this->limits()['maxInvoiceDraftsPerTenant'] ?? 200));
        if (count($this->repo->invoiceDraftsForTenant($ctx->tenant->id)) >= $max) {
            throw HttpException::conflict('This tenant has reached the maximum number of Skywriter invoice drafts.', 'invoice_draft_limit_exceeded', ['maxInvoiceDrafts' => $max]);
        }
        $now = Dates::now();
        $draft = new SkywriterInvoiceDraftDTO(
            id: Ids::new('swinv'), tenantId: $ctx->tenant->id, billingAccountId: $account->id,
            periodStart: $periodStart, periodEnd: $periodEnd, status: 'draft',
            lines: $calculation['lines'], credits: $credits, adjustments: $adjustments, taxNotes: $taxNotes,
            totals: $calculation['totals'], snapshotHash: $calculation['snapshotHash'],
            sourceRollupIds: $calculation['sourceRollupIds'], currency: $account->currency,
            regeneratedFrom: $voidDraft?->id ?? '', calculatedAt: $now,
            createdBy: $ctx->actorId() ?? '', updatedBy: $ctx->actorId() ?? '', createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveInvoiceDraft($draft);
        $this->publish($ctx, 'billing.period_closed', [
            'invoiceDraftId' => $draft->id, 'billingAccountId' => $account->id, 'periodStart' => $periodStart,
            'periodEnd' => $periodEnd, 'snapshotHash' => $draft->snapshotHash, 'lineCount' => count($draft->lines),
            'sourceRollupCount' => count($draft->sourceRollupIds),
        ], 'billing-period-closed-' . $account->id . '-' . $periodStart . '-' . $periodEnd);
        $this->publish($ctx, 'invoice.draft_created', $this->invoiceEventPayload($draft), 'invoice-created-' . $draft->id);
        $draft = $this->requestInvoiceApproval($ctx, $draft);
        $this->repo->saveInvoiceDraft($draft);
        $view = $this->invoiceDraftView($ctx, $draft);
        $view['requiresApproval'] = $draft->status === 'pending_approval';
        return $view;
    }

    /** @return array<string, mixed> */
    public function decideInvoiceApproval(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $draft = $this->findInvoiceDraftOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_invoice_draft', 'approve', ['id' => $draft->id, 'tenantId' => $ctx->tenant->id]);
        if ($draft->status !== 'pending_approval') {
            throw HttpException::conflict('This invoice draft is not awaiting approval.', 'invalid_invoice_state', ['status' => $draft->status]);
        }
        if ($draft->approvalId === '' || $this->approvals === null) {
            throw HttpException::conflict('This invoice draft has no approval request.', 'approval_not_found');
        }
        $action = strtolower(trim((string) ($input['action'] ?? 'approve')));
        if (!in_array($action, ['approve', 'reject'], true)) throw HttpException::validation(['action' => 'Select approve or reject.']);
        $note = trim((string) ($input['note'] ?? ''));
        if ($action === 'reject' && mb_strlen($note) < 3) throw HttpException::validation(['note' => 'Enter a short reason for rejecting this invoice draft.']);
        $detail = $this->approvals->decide($ctx, $draft->approvalId, ['action' => $action, 'note' => $note]);
        $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
        $now = Dates::now();
        if ($action === 'approve') {
            $draft->status = 'approved';
            $draft->approvedBy = $ctx->actorId() ?? '';
            $draft->approvedAt = $now;
            $event = 'invoice.approved';
        } else {
            $draft->status = 'void';
            $draft->voidedBy = $ctx->actorId() ?? '';
            $draft->voidedAt = $now;
            $draft->voidReason = 'Approval rejected' . ($note !== '' ? ': ' . $note : '.');
            $event = 'invoice.rejected';
        }
        $draft->updatedBy = $ctx->actorId() ?? '';
        $draft->updatedAt = $now;
        $this->repo->saveInvoiceDraft($draft);
        $this->publish($ctx, $event, $this->invoiceEventPayload($draft) + ['approvalStatus' => (string) ($approval['status'] ?? '')], $event . '-' . $draft->id . '-' . $now);
        return ['invoice' => $this->invoiceDraftView($ctx, $draft), 'approval' => $approval];
    }

    /** @return array<string, mixed> */
    public function exportInvoiceDraft(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $draft = $this->findInvoiceDraftOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_invoice_draft', 'export', ['id' => $draft->id, 'tenantId' => $ctx->tenant->id]);
        if ($draft->status !== 'approved') {
            throw HttpException::conflict('Only approved invoice drafts can be exported.', 'invalid_invoice_state', ['status' => $draft->status]);
        }
        $format = strtolower(trim((string) ($input['format'] ?? 'json')));
        if (!in_array($format, ['json', 'csv'], true)) throw HttpException::validation(['format' => 'Select JSON or CSV export format.']);
        $externalRef = trim((string) ($input['externalRef'] ?? ''));
        if ($externalRef !== '' && (strlen($externalRef) > 120 || preg_match('/^[A-Za-z0-9._:\/-]+$/', $externalRef) !== 1)) {
            throw HttpException::validation(['externalRef' => 'Enter a safe external ERP reference (letters, digits, . _ : / -).']);
        }
        $now = Dates::now();
        $draft->status = 'exported';
        $draft->exportedBy = $ctx->actorId() ?? '';
        $draft->exportedAt = $now;
        $draft->exportFormat = $format;
        $draft->externalRef = $externalRef !== '' ? $externalRef : 'ERP-' . strtoupper($draft->id);
        $draft->updatedBy = $ctx->actorId() ?? '';
        $draft->updatedAt = $now;
        $this->repo->saveInvoiceDraft($draft);
        $this->publish($ctx, 'invoice.exported', $this->invoiceEventPayload($draft) + ['format' => $format, 'externalRef' => $draft->externalRef], 'invoice-exported-' . $draft->id);
        $export = $this->invoiceExportPayload($draft, $format);
        return ['invoice' => $this->invoiceDraftView($ctx, $draft), 'export' => $export];
    }

    /** @return array<string, mixed> */
    public function voidInvoiceDraft(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertWritable();
        $this->assertBillingEnabled($ctx);
        $this->assertControlPlane($ctx);
        $draft = $this->findInvoiceDraftOrFail($ctx, $id);
        $this->assertCan($ctx, 'skywriter_invoice_draft', 'void', ['id' => $draft->id, 'tenantId' => $ctx->tenant->id]);
        if ($draft->status === 'void') {
            throw HttpException::conflict('This invoice draft is already void.', 'invoice_already_void');
        }
        $reason = trim((string) ($input['reason'] ?? ''));
        if (mb_strlen($reason) < 3) throw HttpException::validation(['reason' => 'Enter a short reason for voiding this invoice draft.']);
        if (mb_strlen($reason) > 500) throw HttpException::validation(['reason' => 'Void reason must be 500 characters or fewer.']);
        if ($draft->approvalId !== '' && $this->approvals !== null && $draft->status === 'pending_approval') {
            try { $this->approvals->cancel($ctx, $draft->approvalId, ['note' => 'Invoice draft voided.']); } catch (\Throwable) {}
        }
        $now = Dates::now();
        $draft->status = 'void';
        $draft->voidedBy = $ctx->actorId() ?? '';
        $draft->voidedAt = $now;
        $draft->voidReason = $reason;
        $draft->updatedBy = $ctx->actorId() ?? '';
        $draft->updatedAt = $now;
        $this->repo->saveInvoiceDraft($draft);
        $this->publish($ctx, 'invoice.voided', $this->invoiceEventPayload($draft), 'invoice-voided-' . $draft->id);
        return $this->invoiceDraftView($ctx, $draft);
    }

    /** Queue a fresh approval request after tenant import/clone resets the financial lifecycle. */
    public function queueTransferredInvoiceApproval(AuthContextDTO $ctx, SkywriterInvoiceDraftDTO $draft): SkywriterInvoiceDraftDTO
    {
        $draft->status = 'pending_approval';
        $draft->approvalId = '';
        $draft->approvedBy = '';
        $draft->approvedAt = '';
        $draft = $this->requestInvoiceApproval($ctx, $draft);
        $this->repo->saveInvoiceDraft($draft);
        return $draft;
    }

    /** @return array{type:string,id:string,reference:string,title:string,createdById:?string} */
    public function invoiceApprovalParent(AuthContextDTO $ctx, string $id): array
    {
        $draft = $this->findInvoiceDraftOrFail($ctx, $id);
        $account = $this->repo->findBillingAccount($ctx->tenant->id, $draft->billingAccountId);
        return [
            'type' => 'skywriter_invoice_draft',
            'id' => $draft->id,
            'reference' => $draft->id,
            'title' => 'Skywriter invoice draft ' . ($account?->name ?? $draft->billingAccountId) . ' ' . $draft->periodStart . ' - ' . $draft->periodEnd,
            'createdById' => $draft->createdBy !== '' ? $draft->createdBy : null,
        ];
    }

    private function requestInvoiceApproval(AuthContextDTO $ctx, SkywriterInvoiceDraftDTO $draft): SkywriterInvoiceDraftDTO
    {
        $gate = $this->config()['billingGates']['invoiceApproval'] ?? [];
        $required = is_array($gate) ? (($gate['requireApproval'] ?? true) !== false) : true;
        if (!$required || $this->approvals === null) {
            $draft->status = $required ? 'pending_approval' : 'draft';
            return $draft;
        }
        $chains = $this->config()['approvalChains'] ?? [];
        $chain = is_array($chains['invoice'] ?? null) ? $chains['invoice'] : (is_array($chains['default'] ?? null) ? $chains['default'] : []);
        $steps = is_array($chain['steps'] ?? null) && $chain['steps'] !== []
            ? $chain['steps']
            : [['name' => 'Skywriter billing approver', 'approverType' => 'role', 'approverId' => SkywriterPolicies::ROLE_BILLING_APPROVER]];
        $created = $this->approvals->create($ctx, [
            'parentType' => 'skywriter_invoice_draft',
            'parentId' => $draft->id,
            'chainName' => trim((string) ($chain['chainName'] ?? 'Skywriter invoice draft approval')) ?: 'Skywriter invoice draft approval',
            'title' => trim((string) ($chain['title'] ?? ('Invoice draft approval: ' . $draft->id))) ?: ('Invoice draft approval: ' . $draft->id),
            'mode' => trim((string) ($chain['mode'] ?? 'single')) ?: 'single',
            'steps' => $steps,
        ], true);
        $draft->approvalId = (string) ($created['approval']['id'] ?? '');
        $draft->status = 'pending_approval';
        $this->publish($ctx, 'invoice.approval_requested', $this->invoiceEventPayload($draft) + ['approvalId' => $draft->approvalId], 'invoice-approval-' . $draft->id . '-' . $draft->approvalId);
        return $draft;
    }

    /** @return array<string, mixed> */
    private function invoiceEventPayload(SkywriterInvoiceDraftDTO $draft): array
    {
        return [
            'invoiceDraftId' => $draft->id, 'billingAccountId' => $draft->billingAccountId,
            'periodStart' => $draft->periodStart, 'periodEnd' => $draft->periodEnd, 'status' => $draft->status,
            'currency' => $draft->currency, 'snapshotHash' => $draft->snapshotHash,
            'lineCount' => count($draft->lines), 'sourceRollupCount' => count($draft->sourceRollupIds),
            'externalRef' => $draft->externalRef,
        ];
    }

    /** @return array<string, mixed> */
    private function invoiceDraftView(AuthContextDTO $ctx, SkywriterInvoiceDraftDTO $draft): array
    {
        $raw = $draft->toArray();
        $account = $this->repo->findBillingAccount($ctx->tenant->id, $draft->billingAccountId);
        $raw['billingAccountName'] = $account?->name ?? $draft->billingAccountId;
        $raw['statusLabel'] = $this->labelFor('billingInvoiceStatuses', $draft->status);
        foreach ($raw['lines'] as $index => $line) {
            if (!is_array($line)) continue;
            $line['metricLabel'] = $this->metricLabel((string) ($line['metric'] ?? ''));
            $line['resourceClassLabel'] = $this->labelFor('billingResourceClasses', (string) ($line['resourceClass'] ?? ''));
            $raw['lines'][$index] = $line;
        }
        if ($draft->approvalId !== '' && $this->approvals !== null) {
            try {
                $detail = $this->approvals->show($ctx, $draft->approvalId);
                $approval = is_array($detail['approval'] ?? null) ? $detail['approval'] : [];
                if ($approval !== []) {
                    $raw['approvalTitle'] = (string) ($approval['title'] ?? '');
                    $raw['approvalStatus'] = (string) ($approval['status'] ?? '');
                }
            } catch (\Throwable) {
            }
        }
        $raw['access'] = $this->access($ctx, 'skywriter_invoice_draft', ['id' => $draft->id, 'tenantId' => $ctx->tenant->id]);
        $enabled = $this->billingEnabled($ctx);
        $raw['permissions'] = [
            'canApprove' => $enabled && $draft->status === 'pending_approval' && (bool) ($raw['access']['approve'] ?? false),
            'canExport' => $enabled && $draft->status === 'approved' && (bool) ($raw['access']['export'] ?? false),
            'canVoid' => $enabled && $draft->status !== 'void' && (bool) ($raw['access']['void'] ?? false),
        ];
        return $raw;
    }

    /** @return array{lines:array<int,array<string,mixed>>,totals:array<int,array<string,mixed>>,sourceRollupIds:string[],snapshotHash:string} */
    private function calculateDraft(AuthContextDTO $ctx, SkywriterBillingAccountDTO $account, string $periodStart, string $periodEnd, array $credits, array $adjustments, string $taxNotes): array
    {
        $cards = array_values(array_filter($this->repo->rateCardsForTenant($ctx->tenant->id), static fn (SkywriterRateCardDTO $card): bool => $card->active && $card->approvalState === 'approved'));
        $rollups = [];
        foreach ($this->repo->usageRollupsForTenant($ctx->tenant->id) as $rollup) {
            if ($account->projectId !== null && $account->projectId !== '' && (string) ($rollup->projectId ?? '') !== $account->projectId) continue;
            if (!$this->periodsOverlap($rollup->periodStart, $rollup->periodEnd, $periodStart, $periodEnd)) continue;
            $rollups[] = $rollup;
        }
        usort($rollups, static fn (SkywriterUsageRollupDTO $a, SkywriterUsageRollupDTO $b): int => strcmp(
            $a->periodStart . '|' . $a->metric . '|' . $a->resourceType . '|' . $a->resourceId . '|' . ($a->projectId ?? '') . '|' . ($a->siteId ?? '') . '|' . $a->id,
            $b->periodStart . '|' . $b->metric . '|' . $b->resourceType . '|' . $b->resourceId . '|' . ($b->projectId ?? '') . '|' . ($b->siteId ?? '') . '|' . $b->id
        ));
        $lines = [];
        $sourceRollupIds = [];
        foreach ($rollups as $rollup) {
            $sourceRollupIds[] = $rollup->id;
            $lines[] = $this->rateRollupLine($ctx, $rollup, $cards, $account->currency, $periodStart, $periodEnd);
        }
        $totals = $this->buildTotals($lines, $credits, $adjustments);
        $snapshotHash = hash('sha256', (string) json_encode([
            'billingAccountId' => $account->id, 'currency' => $account->currency,
            'periodStart' => $periodStart, 'periodEnd' => $periodEnd,
            'lines' => $lines, 'credits' => $credits, 'adjustments' => $adjustments,
            'taxNotes' => $taxNotes, 'sourceRollupIds' => $sourceRollupIds,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return ['lines' => $lines, 'totals' => $totals, 'sourceRollupIds' => array_values(array_unique($sourceRollupIds)), 'snapshotHash' => $snapshotHash];
    }

    /** @return array<string, mixed> */
    private function rateRollupLine(AuthContextDTO $ctx, SkywriterUsageRollupDTO $rollup, array $cards, string $accountCurrency, string $windowStart, string $windowEnd): array
    {
        $scale = $this->scale();
        $quantity = FixedDecimal::normalize($rollup->quantity, false, $scale) ?? FixedDecimal::zero($scale);
        $candidate = null;
        foreach ($cards as $card) {
            if ($card->metric !== $rollup->metric || $card->resourceClass !== $rollup->resourceType) continue;
            if (!$this->cardScopeMatches($card, $rollup)) continue;
            foreach ($card->pricing as $lineIndex => $line) {
                if (!is_array($line)) continue;
                $unit = (string) ($line['unit'] ?? 'token');
                $currency = isset($line['currency']) && $line['currency'] !== null && $line['currency'] !== '' ? strtoupper((string) $line['currency']) : '';
                if ($unit === 'currency') {
                    if ($accountCurrency !== '' && $currency !== $accountCurrency) continue;
                    if ($accountCurrency === '' && $currency === '') continue;
                } elseif ($unit !== 'token') {
                    continue;
                }
                $from = (string) ($line['effectiveFrom'] ?? '');
                $to = (string) ($line['effectiveTo'] ?? '');
                if ($to !== '' && $to < $windowStart) continue;
                if ($from !== '' && $from > $windowEnd) continue;
                $priority = (int) ($line['priority'] ?? 0);
                $specificity = $card->scope === 'site' ? 3 : ($card->scope === 'project' ? 2 : 1);
                $unitRank = $accountCurrency === ''
                    ? ($unit === 'token' ? 2 : 1)
                    : ($unit === 'currency' ? 2 : 1);
                $row = ['card' => $card, 'line' => $line, 'lineIndex' => $lineIndex, 'priority' => $priority, 'specificity' => $specificity, 'unitRank' => $unitRank, 'from' => $from, 'currency' => $currency, 'unit' => $unit];
                if ($candidate === null || $this->rateCandidateBetter($row, $candidate)) {
                    $candidate = $row;
                }
            }
        }
        $metricLabel = $this->metricLabel($rollup->metric);
        if ($candidate === null) {
            $unit = $accountCurrency !== '' ? 'currency' : 'token';
            return [
                'metric' => $rollup->metric, 'metricLabel' => $metricLabel,
                'resourceClass' => $rollup->resourceType, 'resourceType' => $rollup->resourceType,
                'resourceId' => $rollup->resourceId, 'projectId' => $rollup->projectId, 'siteId' => $rollup->siteId,
                'quantity' => $quantity, 'usageUnit' => $rollup->unit, 'unit' => $unit,
                'currency' => $accountCurrency !== '' ? $accountCurrency : null, 'rate' => FixedDecimal::zero($scale),
                'includedQuantity' => FixedDecimal::zero($scale), 'billableQuantity' => $quantity,
                'tiers' => [], 'tierBreakdown' => [], 'amount' => FixedDecimal::zero($scale),
                'rateCardId' => '', 'rateCardName' => '', 'rateCardPriority' => 0, 'cadence' => '',
                'effectiveFrom' => '', 'effectiveTo' => '', 'credits' => [], 'adjustments' => [], 'taxNotes' => '',
                'sourceRollupIds' => [$rollup->id], 'periodStart' => $rollup->periodStart, 'periodEnd' => $rollup->periodEnd,
                'unrated' => true,
            ];
        }
        $card = $candidate['card'];
        $line = $candidate['line'];
        $rate = FixedDecimal::normalize($line['amount'] ?? 0, false, $scale) ?? FixedDecimal::zero($scale);
        $included = FixedDecimal::normalize($line['includedQuantity'] ?? 0, false, $scale) ?? FixedDecimal::zero($scale);
        $billable = FixedDecimal::cmp($quantity, $included, $scale) > 0 ? FixedDecimal::sub($quantity, $included, $scale) : FixedDecimal::zero($scale);
        $tiers = is_array($line['tiers'] ?? null) ? $line['tiers'] : [];
        $tierBreakdown = [];
        if ($tiers !== []) {
            $remaining = $billable;
            $previous = FixedDecimal::zero($scale);
            $amountTotal = FixedDecimal::zero($scale);
            foreach ($tiers as $tier) {
                if (!is_array($tier) || FixedDecimal::cmp($remaining, FixedDecimal::zero($scale), $scale) <= 0) break;
                $tierAmount = FixedDecimal::normalize($tier['amount'] ?? 0, false, $scale) ?? FixedDecimal::zero($scale);
                $upTo = isset($tier['upTo']) && $tier['upTo'] !== null && $tier['upTo'] !== '' ? FixedDecimal::normalize($tier['upTo'], false, $scale) : null;
                if ($upTo === null) {
                    $segment = $remaining;
                } else {
                    $capacity = FixedDecimal::cmp($upTo, $previous, $scale) > 0 ? FixedDecimal::sub($upTo, $previous, $scale) : FixedDecimal::zero($scale);
                    $segment = FixedDecimal::cmp($remaining, $capacity, $scale) < 0 ? $remaining : $capacity;
                    $previous = $upTo;
                }
                $part = FixedDecimal::mul($segment, $tierAmount, $scale);
                $amountTotal = FixedDecimal::add($amountTotal, $part, $scale);
                $tierBreakdown[] = ['upTo' => $upTo, 'quantity' => $segment, 'rate' => $tierAmount, 'amount' => $part];
                $remaining = FixedDecimal::sub($remaining, $segment, $scale);
            }
            $amount = $amountTotal;
        } else {
            $amount = FixedDecimal::mul($billable, $rate, $scale);
        }
        return [
            'metric' => $rollup->metric, 'metricLabel' => $metricLabel,
            'resourceClass' => $rollup->resourceType, 'resourceType' => $rollup->resourceType,
            'resourceId' => $rollup->resourceId, 'projectId' => $rollup->projectId, 'siteId' => $rollup->siteId,
            'quantity' => $quantity, 'usageUnit' => $rollup->unit, 'unit' => $candidate['unit'],
            'currency' => $candidate['currency'] !== '' ? $candidate['currency'] : null, 'rate' => $rate,
            'includedQuantity' => $included, 'billableQuantity' => $billable,
            'tiers' => $tiers, 'tierBreakdown' => $tierBreakdown, 'amount' => $amount,
            'rateCardId' => $card->id, 'rateCardName' => $card->name, 'rateCardPriority' => $candidate['priority'],
            'cadence' => (string) ($line['cadence'] ?? ''), 'effectiveFrom' => (string) ($line['effectiveFrom'] ?? ''),
            'effectiveTo' => (string) ($line['effectiveTo'] ?? ''), 'credits' => [], 'adjustments' => [], 'taxNotes' => '',
            'sourceRollupIds' => [$rollup->id], 'periodStart' => $rollup->periodStart, 'periodEnd' => $rollup->periodEnd,
            'unrated' => false,
        ];
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function rateCandidateBetter(array $a, array $b): bool
    {
        if ($a['priority'] !== $b['priority']) return $a['priority'] > $b['priority'];
        if ($a['specificity'] !== $b['specificity']) return $a['specificity'] > $b['specificity'];
        if ($a['unitRank'] !== $b['unitRank']) return $a['unitRank'] > $b['unitRank'];
        if ($a['from'] !== $b['from']) return $a['from'] > $b['from'];
        $aId = $a['card']->id;
        $bId = $b['card']->id;
        if ($aId !== $bId) return strcmp($aId, $bId) < 0;
        return $a['lineIndex'] < $b['lineIndex'];
    }

    private function cardScopeMatches(SkywriterRateCardDTO $card, SkywriterUsageRollupDTO $rollup): bool
    {
        return match ($card->scope) {
            'project' => $card->projectId !== null && $card->projectId !== '' && (string) ($rollup->projectId ?? '') === $card->projectId,
            'site' => $card->siteId !== null && $card->siteId !== '' && (string) ($rollup->siteId ?? '') === $card->siteId,
            default => true,
        };
    }

    /** @param array<int, array<string, mixed>> $lines @param array<int, array<string, mixed>> $credits @param array<int, array<string, mixed>> $adjustments @return array<int, array<string, mixed>> */
    private function buildTotals(array $lines, array $credits, array $adjustments): array
    {
        $scale = $this->scale();
        $groups = [];
        foreach ($lines as $line) {
            $unit = (string) ($line['unit'] ?? '');
            if ($unit === '') continue;
            $currency = (string) ($line['currency'] ?? '');
            $key = $unit . '|' . $currency;
            if (!isset($groups[$key])) {
                $groups[$key] = ['unit' => $unit, 'currency' => $currency !== '' ? $currency : null, 'lineAmount' => FixedDecimal::zero($scale), 'credits' => FixedDecimal::zero($scale), 'adjustments' => FixedDecimal::zero($scale), 'amount' => FixedDecimal::zero($scale), 'lineCount' => 0];
            }
            $groups[$key]['lineAmount'] = FixedDecimal::add($groups[$key]['lineAmount'], (string) ($line['amount'] ?? '0'), $scale);
            $groups[$key]['amount'] = FixedDecimal::add($groups[$key]['amount'], (string) ($line['amount'] ?? '0'), $scale);
            $groups[$key]['lineCount']++;
        }
        foreach ($credits as $credit) {
            $unit = (string) ($credit['unit'] ?? '');
            $currency = (string) ($credit['currency'] ?? '');
            $key = $unit . '|' . $currency;
            if (!isset($groups[$key])) {
                $groups[$key] = ['unit' => $unit, 'currency' => $currency !== '' ? $currency : null, 'lineAmount' => FixedDecimal::zero($scale), 'credits' => FixedDecimal::zero($scale), 'adjustments' => FixedDecimal::zero($scale), 'amount' => FixedDecimal::zero($scale), 'lineCount' => 0];
            }
            $amount = (string) ($credit['amount'] ?? '0');
            $groups[$key]['credits'] = FixedDecimal::add($groups[$key]['credits'], $amount, $scale);
            $groups[$key]['amount'] = FixedDecimal::sub($groups[$key]['amount'], $amount, $scale);
        }
        foreach ($adjustments as $adjustment) {
            $unit = (string) ($adjustment['unit'] ?? '');
            $currency = (string) ($adjustment['currency'] ?? '');
            $key = $unit . '|' . $currency;
            if (!isset($groups[$key])) {
                $groups[$key] = ['unit' => $unit, 'currency' => $currency !== '' ? $currency : null, 'lineAmount' => FixedDecimal::zero($scale), 'credits' => FixedDecimal::zero($scale), 'adjustments' => FixedDecimal::zero($scale), 'amount' => FixedDecimal::zero($scale), 'lineCount' => 0];
            }
            $amount = (string) ($adjustment['amount'] ?? '0');
            $groups[$key]['adjustments'] = FixedDecimal::add($groups[$key]['adjustments'], $amount, $scale);
            $groups[$key]['amount'] = FixedDecimal::add($groups[$key]['amount'], $amount, $scale);
        }
        ksort($groups, SORT_STRING);
        return array_values($groups);
    }

    /** @param array<string, string> $errors @return array<int, array<string, mixed>> */
    private function normalizeAdjustments(mixed $raw, string $kind, string $accountCurrency, array &$errors): array
    {
        if (is_string($raw)) {
            if (trim($raw) === '') $raw = [];
            else {
                try { $raw = json_decode($raw, true, 64, JSON_THROW_ON_ERROR); } catch (\Throwable) {
                    $errors[$kind . 's'] = ucfirst($kind) . ' lines must be valid JSON.';
                    return [];
                }
            }
        }
        if ($raw === null || $raw === '') return [];
        if (!is_array($raw)) {
            $errors[$kind . 's'] = ucfirst($kind) . ' lines must be a list.';
            return [];
        }
        $max = max(1, (int) ($this->limits()['maxAdjustments'] ?? 20));
        if (count($raw) > $max) {
            $errors[$kind . 's'] = 'At most ' . $max . ' ' . $kind . ' lines are allowed.';
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $index => $line) {
            if (!is_array($line)) {
                $errors[$kind . 's'] = ucfirst($kind) . ' line ' . ($index + 1) . ' is invalid.';
                continue;
            }
            $description = trim((string) ($line['description'] ?? ''));
            if (mb_strlen($description) > 200) $errors[$kind . 's'] = ucfirst($kind) . ' description must be 200 characters or fewer.';
            $amount = FixedDecimal::normalize($line['amount'] ?? null, $kind === 'adjustment', $this->scale());
            if ($amount === null) {
                $errors[$kind . 's'] = ucfirst($kind) . ' line ' . ($index + 1) . ' needs a valid amount.';
                continue;
            }
            $unit = strtolower(trim((string) ($line['unit'] ?? 'token')));
            if (!in_array($unit, $this->configIds('billingPricingUnits', ['token', 'currency']), true)) {
                $errors[$kind . 's'] = ucfirst($kind) . ' line ' . ($index + 1) . ' must use token or currency.';
                continue;
            }
            $currency = strtoupper(trim((string) ($line['currency'] ?? '')));
            if ($unit === 'currency') {
                if (preg_match('/^[A-Z]{3}$/', $currency) !== 1 || ($accountCurrency !== '' && $currency !== $accountCurrency)) {
                    $errors[$kind . 's'] = ucfirst($kind) . ' currency must match the billing account currency.';
                    continue;
                }
            } else {
                if ($currency !== '') {
                    $errors[$kind . 's'] = 'Token ' . $kind . ' lines must not carry a currency.';
                    continue;
                }
                $currency = '';
            }
            $out[] = ['description' => $description, 'amount' => $amount, 'unit' => $unit, 'currency' => $currency !== '' ? $currency : null];
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function invoiceExportPayload(SkywriterInvoiceDraftDTO $draft, string $format): array
    {
        $filename = 'skywriter-invoice-' . $draft->id . '.' . $format;
        if ($format === 'json') {
            $data = [
                'invoiceDraftId' => $draft->id, 'billingAccountId' => $draft->billingAccountId,
                'periodStart' => $draft->periodStart, 'periodEnd' => $draft->periodEnd,
                'currency' => $draft->currency, 'status' => $draft->status,
                'snapshotHash' => $draft->snapshotHash, 'externalRef' => $draft->externalRef,
                'lines' => $draft->lines, 'credits' => $draft->credits, 'adjustments' => $draft->adjustments,
                'taxNotes' => $draft->taxNotes, 'totals' => $draft->totals,
                'sourceRollupIds' => $draft->sourceRollupIds, 'calculatedAt' => $draft->calculatedAt,
                'paymentProcessing' => false, 'taxEngine' => false,
            ];
            return ['format' => 'json', 'filename' => $filename, 'mime' => 'application/json', 'content' => (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        }
        $headers = ['metric', 'resourceClass', 'resourceId', 'projectId', 'siteId', 'quantity', 'usageUnit', 'unit', 'currency', 'rate', 'includedQuantity', 'billableQuantity', 'amount', 'rateCardId', 'rateCardName', 'periodStart', 'periodEnd', 'sourceRollupIds', 'unrated'];
        $lines = [implode(',', $headers)];
        foreach ($draft->lines as $line) {
            $row = [
                $line['metric'] ?? '', $line['resourceClass'] ?? '', $line['resourceId'] ?? '',
                $line['projectId'] ?? '', $line['siteId'] ?? '', $line['quantity'] ?? '',
                $line['usageUnit'] ?? '', $line['unit'] ?? '', $line['currency'] ?? '',
                $line['rate'] ?? '', $line['includedQuantity'] ?? '', $line['billableQuantity'] ?? '',
                $line['amount'] ?? '', $line['rateCardId'] ?? '', $line['rateCardName'] ?? '',
                $line['periodStart'] ?? '', $line['periodEnd'] ?? '',
                implode(';', is_array($line['sourceRollupIds'] ?? null) ? $line['sourceRollupIds'] : []),
                !empty($line['unrated']) ? 'true' : 'false',
            ];
            $lines[] = implode(',', array_map([$this, 'csvCell'], $row));
        }
        return ['format' => 'csv', 'filename' => $filename, 'mime' => 'text/csv;charset=utf-8', 'content' => implode("\n", $lines) . "\n"];
    }

    // ---------------------------------------------------------------- showback report

    /** @return array<string, mixed> */
    public function showbackReport(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $format = strtolower(trim((string) ($filters['format'] ?? 'json')));
        if (!in_array($format, ['json', 'csv'], true)) throw HttpException::validation(['format' => 'Select JSON or CSV report format.']);
        $this->assertCan($ctx, 'skywriter_billing_report', $format === 'csv' ? 'export' : 'read', ['id' => 'showback', 'tenantId' => $ctx->tenant->id]);
        $this->assertBillingEnabled($ctx);
        $errors = [];
        $projectId = trim((string) ($filters['projectId'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $metric = trim((string) ($filters['metric'] ?? ''));
        $resourceClass = trim((string) ($filters['resourceClass'] ?? ''));
        $teamId = trim((string) ($filters['teamId'] ?? $filters['team'] ?? ''));
        $serviceId = trim((string) ($filters['serviceId'] ?? $filters['service'] ?? ''));
        $ciId = trim((string) ($filters['ciId'] ?? ''));
        $costCenter = trim((string) ($filters['costCenter'] ?? ''));
        $accountFilter = trim((string) ($filters['billingAccountId'] ?? ''));
        $currencyFilter = strtoupper(trim((string) ($filters['currency'] ?? '')));
        $periodStart = ($filters['periodStart'] ?? '') !== '' ? $this->normalizePeriodValue($filters['periodStart'], false) : '';
        $periodEnd = ($filters['periodEnd'] ?? '') !== '' ? $this->normalizePeriodValue($filters['periodEnd'], true) : '';
        if ($periodStart === null) $errors['periodStart'] = 'Enter a valid report period start.';
        if ($periodEnd === null) $errors['periodEnd'] = 'Enter a valid report period end.';
        if (is_string($periodStart) && $periodStart !== '' && is_string($periodEnd) && $periodEnd !== '' && $periodEnd < $periodStart) {
            $errors['periodEnd'] = 'Period end must be on or after period start.';
        }
        if ($metric !== '' && !in_array($metric, $this->metricIds(), true)) $errors['metric'] = 'Select a valid usage metric.';
        if ($resourceClass !== '' && !in_array($resourceClass, $this->configIds('billingResourceClasses'), true)) $errors['resourceClass'] = 'Select a valid resource class.';
        if ($siteId !== '' && $this->repo->findSite($siteId) === null) $errors['siteId'] = 'Select an existing Skywriter site.';
        if ($projectId !== '' && $this->projectLookup !== null && ($this->projectLookup)($ctx->tenant->id, $projectId) === null) $errors['projectId'] = 'Select an existing project in this tenant.';
        if ($currencyFilter !== '' && preg_match('/^[A-Z]{3}$/', $currencyFilter) !== 1) $errors['currency'] = 'Enter a valid 3-letter currency code.';
        $groupingIds = $this->configIds('billingShowbackGroupings', ['metric', 'resourceClass', 'projectId', 'siteId', 'teamId', 'serviceId', 'costCenter', 'billingAccountId', 'unit', 'currency']);
        $rawGroupBy = $filters['groupBy'] ?? 'metric,resourceClass,unit,currency';
        $groupBy = is_array($rawGroupBy) ? $rawGroupBy : array_map('trim', explode(',', (string) $rawGroupBy));
        $groupBy = array_values(array_filter(array_map('strval', $groupBy), static fn (string $v): bool => $v !== ''));
        foreach ($groupBy as $group) {
            if (!in_array($group, $groupingIds, true)) $errors['groupBy'] = 'Select valid report grouping fields.';
        }
        if ($groupBy === []) $groupBy = ['metric', 'resourceClass', 'unit', 'currency'];
        foreach (['unit', 'currency'] as $requiredGroup) {
            if (!in_array($requiredGroup, $groupBy, true)) $groupBy[] = $requiredGroup;
        }
        if ($errors !== []) throw HttpException::validation($errors);
        $maxRows = max(1, min(1000, (int) ($this->limits()['showbackMaxRows'] ?? 500)));
        $limit = max(1, min($maxRows, (int) ($filters['limit'] ?? 200)));
        $offset = max(0, min(100000, (int) ($filters['offset'] ?? 0)));
        $cards = array_values(array_filter($this->repo->rateCardsForTenant($ctx->tenant->id), static fn (SkywriterRateCardDTO $card): bool => $card->active && $card->approvalState === 'approved'));
        $accounts = $this->repo->billingAccountsForTenant($ctx->tenant->id);
        $accountMap = [];
        foreach ($accounts as $account) $accountMap[$account->id] = $account;
        if ($accountFilter !== '' && !isset($accountMap[$accountFilter])) throw HttpException::validation(['billingAccountId' => 'Select an existing Skywriter billing account.']);
        $linkage = $this->loadLinkage($ctx);
        $rows = [];
        $overallTotals = [];
        $totalRecords = 0;
        $unratedTotal = 0;
        foreach ($this->repo->usageRollupsForTenant($ctx->tenant->id) as $rollup) {
            if (is_string($periodStart) && $periodStart !== '' && $rollup->periodEnd < $periodStart) continue;
            if (is_string($periodEnd) && $periodEnd !== '' && $rollup->periodStart > $periodEnd) continue;
            if ($projectId !== '' && (string) ($rollup->projectId ?? '') !== $projectId) continue;
            if ($siteId !== '' && (string) ($rollup->siteId ?? '') !== $siteId) continue;
            if ($metric !== '' && $rollup->metric !== $metric) continue;
            if ($resourceClass !== '' && $rollup->resourceType !== $resourceClass) continue;
            $account = $this->accountForRollup($accounts, $rollup);
            if ($accountFilter !== '' && ($account === null || $account->id !== $accountFilter)) continue;
            if ($costCenter !== '' && ($account === null || $account->costCenter !== $costCenter)) continue;
            $link = $linkage[$rollup->resourceType . '|' . $rollup->resourceId] ?? ['ciId' => '', 'serviceId' => '', 'teamId' => ''];
            if ($serviceId !== '' && $link['serviceId'] !== $serviceId) continue;
            if ($ciId !== '' && $link['ciId'] !== $ciId) continue;
            if ($teamId !== '' && $link['teamId'] !== $teamId) continue;
            $windowStart = is_string($periodStart) && $periodStart !== '' ? $periodStart : $rollup->periodStart;
            $windowEnd = is_string($periodEnd) && $periodEnd !== '' ? $periodEnd : $rollup->periodEnd;
            $line = $this->rateRollupLine($ctx, $rollup, $cards, $account?->currency ?? '', $windowStart, $windowEnd);
            if ($currencyFilter !== '' && strtoupper((string) ($line['currency'] ?? '')) !== $currencyFilter) continue;
            $dimensions = [
                'metric' => $rollup->metric, 'metricLabel' => $this->metricLabel($rollup->metric),
                'resourceClass' => $rollup->resourceType, 'resourceClassLabel' => $this->labelFor('billingResourceClasses', $rollup->resourceType),
                'projectId' => (string) ($rollup->projectId ?? ''), 'siteId' => (string) ($rollup->siteId ?? ''),
                'teamId' => $link['teamId'], 'serviceId' => $link['serviceId'], 'ciId' => $link['ciId'],
                'costCenter' => $account?->costCenter ?? '', 'billingAccountId' => $account?->id ?? '',
                'billingAccountName' => $account?->name ?? '', 'unit' => $line['unit'],
                'currency' => (string) ($line['currency'] ?? ''),
            ];
            $keyParts = [];
            foreach ($groupBy as $group) $keyParts[] = (string) ($dimensions[$group] ?? '');
            $key = implode('|', $keyParts);
            if (!isset($rows[$key])) {
                $row = [];
                foreach ($groupBy as $group) $row[$group] = $dimensions[$group] ?? '';
                foreach (['metricLabel' => $dimensions['metricLabel'], 'resourceClassLabel' => $dimensions['resourceClassLabel'], 'billingAccountName' => $dimensions['billingAccountName'], 'ciId' => $dimensions['ciId']] as $extra => $value) {
                    if (!array_key_exists($extra, $row)) $row[$extra] = $value;
                }
                $row['quantity'] = FixedDecimal::zero($this->scale());
                $row['amount'] = FixedDecimal::zero($this->scale());
                $row['recordCount'] = 0;
                $row['rollupCount'] = 0;
                $row['ratedCount'] = 0;
                $row['unratedCount'] = 0;
                $row['sourceRollupIds'] = [];
                $rows[$key] = $row;
            }
            $rows[$key]['quantity'] = FixedDecimal::add($rows[$key]['quantity'], $line['quantity'], $this->scale());
            $rows[$key]['amount'] = FixedDecimal::add($rows[$key]['amount'], $line['amount'], $this->scale());
            $rows[$key]['recordCount'] += $rollup->recordCount;
            $rows[$key]['rollupCount']++;
            if (!empty($line['unrated'])) {
                $rows[$key]['unratedCount']++;
                $unratedTotal++;
            } else {
                $rows[$key]['ratedCount']++;
            }
            $rows[$key]['sourceRollupIds'][] = $rollup->id;
            $totalRecords += $rollup->recordCount;
            $totalKey = $line['unit'] . '|' . (string) ($line['currency'] ?? '');
            if (!isset($overallTotals[$totalKey])) {
                $overallTotals[$totalKey] = ['unit' => $line['unit'], 'currency' => $line['currency'], 'quantity' => FixedDecimal::zero($this->scale()), 'amount' => FixedDecimal::zero($this->scale()), 'recordCount' => 0, 'rollupCount' => 0];
            }
            $overallTotals[$totalKey]['quantity'] = FixedDecimal::add($overallTotals[$totalKey]['quantity'], $line['quantity'], $this->scale());
            $overallTotals[$totalKey]['amount'] = FixedDecimal::add($overallTotals[$totalKey]['amount'], $line['amount'], $this->scale());
            $overallTotals[$totalKey]['recordCount'] += $rollup->recordCount;
            $overallTotals[$totalKey]['rollupCount']++;
        }
        foreach ($rows as &$row) {
            $row['sourceRollupIds'] = array_values(array_unique($row['sourceRollupIds']));
            sort($row['sourceRollupIds'], SORT_STRING);
        }
        unset($row);
        ksort($rows, SORT_STRING);
        $allRows = array_values($rows);
        ksort($overallTotals, SORT_STRING);
        $totals = array_values($overallTotals);
        $total = count($allRows);
        $pageRows = array_slice($allRows, $offset, $limit);
        $report = [
            'items' => $pageRows, 'total' => $total, 'limit' => $limit, 'offset' => $offset,
            'hasMore' => ($offset + $limit) < $total, 'groupBy' => $groupBy,
            'totals' => $totals, 'rollupCount' => array_sum(array_map(static fn (array $row): int => (int) $row['rollupCount'], $allRows)),
            'recordCount' => $totalRecords, 'unratedCount' => $unratedTotal,
            'filters' => [
                'periodStart' => is_string($periodStart) ? $periodStart : '', 'periodEnd' => is_string($periodEnd) ? $periodEnd : '',
                'projectId' => $projectId, 'siteId' => $siteId, 'metric' => $metric, 'resourceClass' => $resourceClass,
                'teamId' => $teamId, 'serviceId' => $serviceId, 'ciId' => $ciId, 'costCenter' => $costCenter,
                'billingAccountId' => $accountFilter, 'currency' => $currencyFilter, 'groupBy' => $groupBy,
                'limit' => $limit, 'offset' => $offset,
            ],
            'billing' => $this->billingState($ctx),
            'permissions' => $this->reportPermissions($ctx),
            'options' => $this->billingOptions(),
            'provenanceNotice' => 'Service/team/CI filters use existing VM/host CI linkage and asset customFields where available; source rollup ids are retained for traceability.',
        ];
        if ($format === 'csv') {
            $headers = array_merge($groupBy, ['quantity', 'unit', 'currency', 'amount', 'recordCount', 'rollupCount', 'ratedCount', 'unratedCount', 'sourceRollupIds']);
            $lines = [implode(',', $headers)];
            foreach ($pageRows as $row) {
                $values = [];
                foreach ($headers as $header) {
                    $value = $row[$header] ?? '';
                    if ($header === 'sourceRollupIds' && is_array($value)) $value = implode(';', $value);
                    $values[] = $value;
                }
                $lines[] = implode(',', array_map([$this, 'csvCell'], $values));
            }
            return [
                'format' => 'csv', 'filename' => 'skywriter-showback.csv', 'mime' => 'text/csv;charset=utf-8',
                'content' => implode("\n", $lines) . "\n", 'total' => $total, 'limit' => $limit, 'offset' => $offset,
                'hasMore' => ($offset + $limit) < $total, 'filters' => $report['filters'], 'totals' => $totals,
                'billing' => $report['billing'], 'permissions' => $report['permissions'],
            ];
        }
        return $report;
    }

    /** @return array<string, array{ciId:string,serviceId:string,teamId:string}> */
    private function loadLinkage(AuthContextDTO $ctx): array
    {
        $out = [];
        $repo = null;
        if ($this->assetRepositoryProvider !== null) {
            try {
                $candidate = ($this->assetRepositoryProvider)();
                if (is_object($candidate) && method_exists($candidate, 'find')) $repo = $candidate;
            } catch (\Throwable) {
            }
        }
        $resolve = static function (string $ciId) use ($ctx, $repo): array {
            $ciId = trim($ciId);
            if ($ciId === '' || $repo === null) return ['ciId' => $ciId, 'serviceId' => '', 'teamId' => ''];
            try {
                $asset = $repo->find($ctx->tenant->id, $ciId);
            } catch (\Throwable) {
                return ['ciId' => $ciId, 'serviceId' => '', 'teamId' => ''];
            }
            if ($asset === null) return ['ciId' => $ciId, 'serviceId' => '', 'teamId' => ''];
            $custom = is_array($asset->customFields ?? null) ? $asset->customFields : [];
            $sky = is_array($custom['skywriter'] ?? null) ? $custom['skywriter'] : [];
            $serviceId = trim((string) ($custom['serviceId'] ?? $sky['serviceId'] ?? ''));
            $teamId = trim((string) ($custom['teamId'] ?? $custom['team'] ?? $asset->supportGroupId ?? $sky['teamId'] ?? ''));
            return ['ciId' => $ciId, 'serviceId' => $serviceId, 'teamId' => $teamId];
        };
        foreach ($this->repo->vmsForTenant($ctx->tenant->id) as $vm) {
            if ($vm->ciId !== null && $vm->ciId !== '') {
                $out['virtual_machine|' . $vm->id] = $resolve($vm->ciId);
            }
        }
        foreach ($this->repo->hosts() as $host) {
            if ($host->ciId !== null && $host->ciId !== '') {
                $out['host|' . $host->id] = $resolve($host->ciId);
            }
        }
        return $out;
    }

    /** @param SkywriterBillingAccountDTO[] $accounts */
    private function accountForRollup(array $accounts, SkywriterUsageRollupDTO $rollup): ?SkywriterBillingAccountDTO
    {
        $projectId = (string) ($rollup->projectId ?? '');
        $projectMatch = null;
        $tenantMatch = null;
        foreach ($accounts as $account) {
            if ($account->status !== 'active') continue;
            if ($account->projectId !== null && $account->projectId !== '') {
                if ($account->projectId === $projectId && $projectMatch === null) $projectMatch = $account;
            } elseif ($tenantMatch === null) {
                $tenantMatch = $account;
            }
        }
        return $projectMatch ?? $tenantMatch;
    }

    // ---------------------------------------------------------------- shared validation helpers

    /** @param array<string, string> $errors */
    private function rejectSensitiveInput(mixed $value, array &$errors, bool $paymentCredentials = false, int $depth = 0): void
    {
        if ($depth > 6) return;
        if (is_string($value) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $value) === 1) {
            $errors['secretValue'] = 'Secret or private-key material is not accepted; store only metadata references.';
            return;
        }
        if (!is_array($value)) return;
        foreach ($value as $key => $item) {
            $keyName = strtolower((string) $key);
            $sensitive = preg_match('/(secret|token|password|passwd|privatekey|private_key|passphrase|credential|apikey|api_key)/', $keyName) === 1;
            if ($paymentCredentials) {
                $sensitive = $sensitive || preg_match('/(cardnumber|card_number|cvv|iban|bankaccount|bank_account|routingnumber|routing_number|accountnumber|account_number)/', $keyName) === 1;
            }
            if ($sensitive) {
                $errors[$paymentCredentials ? 'paymentCredentials' : 'secretValue'] = $paymentCredentials
                    ? 'Payment card or bank credentials are not accepted; store only safe metadata references.'
                    : 'Secret values are not accepted; provide metadata references only.';
                return;
            }
            if (is_array($item)) $this->rejectSensitiveInput($item, $errors, $paymentCredentials, $depth + 1);
        }
    }

    private function normalizePeriodValue(mixed $raw, bool $endOfDay = false): ?string
    {
        if (!is_string($raw) && !is_int($raw)) return null;
        $value = trim((string) $raw);
        if ($value === '') return null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $ts = strtotime($value . ' 00:00:00 UTC');
            if ($ts === false || date('Y-m-d', $ts) !== $value) return null;
            return $value . ($endOfDay ? 'T23:59:59.999Z' : 'T00:00:00.000Z');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) return null;
        if (strtotime($value) === false) return null;
        return Dates::normalize($value);
    }

    private function normalizeDateBoundary(mixed $raw, bool $endOfDay = false): ?string
    {
        if (!is_string($raw) && !is_int($raw)) return '';
        $value = trim((string) $raw);
        if ($value === '') return '';
        return $this->normalizePeriodValue($value, $endOfDay);
    }

    private function periodsOverlap(string $aStart, string $aEnd, string $bStart, string $bEnd): bool
    {
        if ($aStart === '' || $aEnd === '' || $bStart === '' || $bEnd === '') return true;
        return $aEnd >= $bStart && $aStart <= $bEnd;
    }

    private function csvCell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;
        return preg_match('/[",\r\n]/', $text) === 1 ? '"' . str_replace('"', '""', $text) . '"' : $text;
    }

    private function findRateCardOrFail(AuthContextDTO $ctx, string $id): SkywriterRateCardDTO
    {
        $card = $this->repo->findRateCard($ctx->tenant->id, trim($id));
        if ($card === null) throw HttpException::notFound('Skywriter rate card not found.', 'skywriter_rate_card_not_found');
        return $card;
    }

    private function findBillingAccountOrFail(AuthContextDTO $ctx, string $id): SkywriterBillingAccountDTO
    {
        $account = $this->repo->findBillingAccount($ctx->tenant->id, trim($id));
        if ($account === null) throw HttpException::notFound('Skywriter billing account not found.', 'skywriter_billing_account_not_found');
        return $account;
    }

    private function findInvoiceDraftOrFail(AuthContextDTO $ctx, string $id): SkywriterInvoiceDraftDTO
    {
        $draft = $this->repo->findInvoiceDraft($ctx->tenant->id, trim($id));
        if ($draft === null) throw HttpException::notFound('Skywriter invoice draft not found.', 'skywriter_invoice_draft_not_found');
        return $draft;
    }
}
