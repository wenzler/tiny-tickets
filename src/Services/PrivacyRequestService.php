<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Contracts\CustomerContactRepositoryInterface;
use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CommentDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\PrivacyRequestDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\AttachmentStorage;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * GDPR/privacy data-subject request centre: public intake with signed email
 * verification and status tokens, staff queue/audit workflow, server-side
 * subject export bundles with expiry/short-lived download tokens, erasure/
 * anonymisation with legal-hold protection, rectification, restriction and
 * objection handling.
 */
final class PrivacyRequestService
{
    public const FILE = 'privacy_requests.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => [], 'rateLimits' => []];
    private const PERMISSION = 'app:tiny_tickets:privacy.manage';
    private const STATUSES = ['submitted', 'identity_pending', 'verified', 'in_progress', 'awaiting_requester', 'completed', 'rejected', 'withdrawn'];
    private const TRANSITIONS = [
        'submitted' => ['identity_pending', 'verified', 'rejected', 'withdrawn'],
        'identity_pending' => ['verified', 'rejected', 'withdrawn'],
        'verified' => ['in_progress', 'awaiting_requester', 'completed', 'rejected', 'withdrawn'],
        'in_progress' => ['awaiting_requester', 'completed', 'rejected', 'withdrawn'],
        'awaiting_requester' => ['in_progress', 'completed', 'rejected', 'withdrawn'],
        'completed' => [],
        'rejected' => [],
        'withdrawn' => [],
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PrivacyService $privacy,
        private readonly UserRepositoryInterface $users,
        private readonly TicketRepositoryInterface $tickets,
        private readonly ServiceRequestRepositoryInterface $serviceRequests,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly FeedbackRepositoryInterface $feedback,
        private readonly CustomerContactRepositoryInterface $contacts,
        private readonly AttachmentRepositoryInterface $attachments,
        private readonly AttachmentStorage $attachmentStorage,
        private readonly ItsmConfig $config,
        private readonly TenantRepositoryInterface $tenants,
        private readonly NotificationService $notifications,
        private readonly string $baseUrl,
        private readonly ?DataLifecycleService $lifecycle = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function policy(): array
    {
        $cfg = $this->config->get('privacy', []);
        $cfg = is_array($cfg) ? $cfg : [];
        $types = [];
        foreach (($cfg['requestTypes'] ?? []) as $row) {
            if (is_array($row) && isset($row['id'])) {
                $types[] = ['id' => (string) $row['id'], 'label' => (string) ($row['label'] ?? $row['id'])];
            }
        }
        if ($types === []) {
            $types = [
                ['id' => 'access', 'label' => 'Access / copy of my data'],
                ['id' => 'portability', 'label' => 'Data portability export'],
                ['id' => 'erasure', 'label' => 'Erasure / right to be forgotten'],
                ['id' => 'rectification', 'label' => 'Rectification / correction'],
                ['id' => 'restriction', 'label' => 'Restriction of processing'],
                ['id' => 'objection', 'label' => 'Objection to processing'],
                ['id' => 'consent_withdrawal', 'label' => 'Withdraw email updates / consent'],
                ['id' => 'complaint', 'label' => 'Complaint or other privacy enquiry'],
                ['id' => 'other', 'label' => 'Other privacy enquiry'],
            ];
        }
        return [
            'responseTargetDays' => max(1, (int) ($cfg['responseTargetDays'] ?? 30)),
            'exportExpiryDays' => max(1, (int) ($cfg['exportExpiryDays'] ?? 7)),
            'includeInternalNotes' => (bool) ($cfg['includeInternalNotes'] ?? false),
            'rateLimitMax' => max(1, (int) ($cfg['rateLimitMax'] ?? 5)),
            'rateLimitWindowMinutes' => max(1, (int) ($cfg['rateLimitWindowMinutes'] ?? 15)),
            'contactEmail' => trim((string) ($cfg['contactEmail'] ?? '')),
            'allowLegalHoldOverride' => (bool) ($cfg['allowLegalHoldOverride'] ?? true),
            'requestTypes' => $types,
        ];
    }

    /** @return array<string, mixed> */
    public function publicOptions(?string $tenantSlug = null): array
    {
        $tenant = $this->resolveTenant($tenantSlug);
        if ($tenant === null) {
            throw HttpException::notFound('Privacy request intake is not available.', 'privacy_tenant_not_found');
        }
        $policy = $this->policy();
        return [
            'tenant' => ['slug' => $tenant->slug, 'name' => $tenant->name],
            'supportEmail' => $tenant->supportEmail,
            'contactEmail' => $policy['contactEmail'] !== '' ? $policy['contactEmail'] : $tenant->supportEmail,
            'requestTypes' => $policy['requestTypes'],
            'responseTargetDays' => $policy['responseTargetDays'],
            'exportExpiryDays' => $policy['exportExpiryDays'],
            'includeInternalNotes' => $policy['includeInternalNotes'],
            'policy' => [
                'responseTargetDays' => $policy['responseTargetDays'],
                'exportExpiryDays' => $policy['exportExpiryDays'],
                'includeInternalNotes' => $policy['includeInternalNotes'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function submit(array $input, string $ip = '0.0.0.0'): array
    {
        if (trim((string) ($input['website'] ?? $input['url'] ?? '')) !== '') {
            return ['accepted' => true, 'messageCode' => 'privacy_request_received', 'message' => 'Your request has been received. Check your email for a signed status and verification link.', 'reference' => null];
        }
        $tenant = $this->resolveTenant((string) ($input['tenant'] ?? $input['tenantSlug'] ?? ''));
        if ($tenant === null) {
            throw HttpException::notFound('Privacy request intake is not available.', 'privacy_tenant_not_found');
        }
        $policy = $this->policy();
        $errors = [];
        $type = trim((string) ($input['type'] ?? ''));
        $allowedTypes = array_column($policy['requestTypes'], 'id');
        if (!in_array($type, $allowedTypes, true)) {
            $errors['type'] = 'Select a valid privacy request type.';
        }
        $name = trim((string) ($input['name'] ?? $input['requesterName'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Enter your name (2-120 characters).';
        }
        $email = strtolower(trim((string) ($input['email'] ?? $input['requesterEmail'] ?? '')));
        if (!Input::isEmail($email)) {
            $errors['email'] = 'Enter a valid email address.';
        }
        $details = trim((string) ($input['details'] ?? ''));
        if (mb_strlen($details) < 5 || mb_strlen($details) > 4000) {
            $errors['details'] = 'Describe your request in 5-4000 characters.';
        }
        $preferredContact = strtolower(trim((string) ($input['preferredContact'] ?? $input['contactPreference'] ?? 'email')));
        if (!in_array($preferredContact, ['email', 'phone', 'portal'], true)) {
            $errors['preferredContact'] = 'Select email, phone or portal.';
        }
        $language = trim((string) ($input['language'] ?? 'en'));
        if ($language === '' || mb_strlen($language) > 20) {
            $language = 'en';
        }
        $refs = [];
        $rawRefs = $input['incidentReferences'] ?? $input['incidentReference'] ?? [];
        if (is_string($rawRefs)) {
            $rawRefs = preg_split('/[\r\n,;]+/', $rawRefs) ?: [];
        }
        if (is_array($rawRefs)) {
            foreach ($rawRefs as $ref) {
                if (!is_string($ref) && !is_int($ref)) {
                    continue;
                }
                $ref = trim((string) $ref);
                if ($ref === '') {
                    continue;
                }
                if (mb_strlen($ref) > 80) {
                    $errors['incidentReferences'] = 'Each incident reference must be 80 characters or fewer.';
                    break;
                }
                if (!in_array($ref, $refs, true)) {
                    $refs[] = $ref;
                }
            }
            if (count($refs) > 20) {
                $errors['incidentReferences'] = 'Enter no more than 20 incident references.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->consumeRateLimit($tenant->id, $email, $ip, $policy);
        $now = Dates::now();
        $id = Ids::new('prv');
        $reference = $this->newReference($tenant->id, $id);
        $dueAt = $this->addDays($now, (int) $policy['responseTargetDays']);
        $request = new PrivacyRequestDTO(
            $id, $tenant->id, $reference, $type, $name, $email, $refs, $details, $preferredContact, $language,
            'submitted', $now, $now, null, null, null, $dueAt, null, null, null, null, null, null, null, null, null,
            [[
                'id' => Ids::new('prve'), 'type' => 'submitted', 'at' => $now, 'by' => null, 'byName' => $name,
                'visibility' => 'requester', 'summary' => 'Privacy request received. Verify your email address using the signed link in your acknowledgement email.',
            ]],
            [], null, null, null, $now, $now,
        );
        $this->save($request);
        $token = $this->token($tenant->id, $request->id, 'request', (int) strtotime($dueAt) + 90 * 86400);
        $link = $this->statusUrl($tenant, $request, $token);
        $this->notifications->queuePrivacyMessage(
            $tenant, $email, $name, 'privacy_request_received', $reference,
            'Privacy request received',
            'We received a privacy request. Verify your email address using the signed link below to view status and continue. Reference: ' . $reference . '.',
            $link, 'Verify and track privacy request',
        );
        return [
            'accepted' => true,
            'messageCode' => 'privacy_request_received',
            'message' => 'Your request has been received. Check your email for a signed status and verification link.',
            'reference' => $reference,
        ];
    }

    /** @return array<string, mixed> */
    public function verifyByToken(string $token): array
    {
        [$tenantId, $requestId] = $this->tokenIds($token, 'request');
        $request = $this->find($tenantId, $requestId);
        if ($request === null) {
            throw HttpException::notFound('This privacy request link is invalid or has expired.', 'invalid_privacy_token');
        }
        $tenant = $this->tenants->find($tenantId);
        if ($request->verifiedAt === null) {
            $now = Dates::now();
            $request->verifiedAt = $now;
            $request->verificationMethod = 'email_token';
            $request->verifiedBy = 'requester';
            if (in_array($request->status, ['submitted', 'identity_pending'], true)) {
                $request->status = 'verified';
            }
            $this->appendEvent($request, 'identity_verified', null, $request->requesterName, 'requester', 'Requester email identity verified via signed link.');
            $request->updatedAt = $now;
            $this->save($request);
            if ($tenant !== null) {
                $this->notifications->queuePrivacyMessage(
                    $tenant, $request->requesterEmail, $request->requesterName, 'privacy_request_verified', $request->reference,
                    'Privacy request verified',
                    'Your email address is verified and your privacy request is now being processed. Reference: ' . $request->reference . '.',
                    $this->statusUrl($tenant, $request, $token), 'Track privacy request',
                );
            }
        }
        return $this->requesterStatus($request, $tenant);
    }

    /** @return array<string, mixed> */
    public function statusByToken(string $token): array
    {
        [$tenantId, $requestId] = $this->tokenIds($token, 'request');
        $request = $this->find($tenantId, $requestId);
        if ($request === null) {
            throw HttpException::notFound('This privacy request link is invalid or has expired.', 'invalid_privacy_token');
        }
        return $this->requesterStatus($request, $this->tenants->find($tenantId));
    }

    public function statusToken(PrivacyRequestDTO $request, ?int $expiresAt = null): string
    {
        $expiresAt ??= time() + 90 * 86400;
        return $this->token($request->tenantId, $request->id, 'request', $expiresAt);
    }

    /** @return array<string, mixed> */
    public function listRequests(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireManage($ctx);
        $statusFilter = trim((string) ($params['status'] ?? ''));
        $typeFilter = trim((string) ($params['type'] ?? ''));
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $onlyOverdue = Input::bool($params['overdue'] ?? false, false);
        $now = Dates::now();
        $rows = [];
        $counts = array_fill_keys(self::STATUSES, 0);
        $overdue = 0;
        foreach ($this->all($ctx->tenant->id) as $request) {
            $isOverdue = !in_array($request->status, ['completed', 'rejected', 'withdrawn'], true) && $request->dueAt !== '' && Dates::isPast($request->dueAt, $now) && $request->clockStoppedAt === null;
            if ($isOverdue) {
                $overdue++;
            }
            if ($statusFilter !== '' && $request->status !== $statusFilter) {
                continue;
            }
            if ($typeFilter !== '' && $request->type !== $typeFilter) {
                continue;
            }
            if ($onlyOverdue && !$isOverdue) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower($request->reference . ' ' . $request->requesterName . ' ' . $request->requesterEmail . ' ' . $request->type), $search)) {
                continue;
            }
            $counts[$request->status] = ($counts[$request->status] ?? 0) + 1;
            $rows[] = $this->staffSummary($request, $isOverdue);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['submittedAt'], (string) $a['submittedAt']));
        return [
            'requests' => $rows,
            'total' => count($rows),
            'counts' => $counts + ['overdue' => $overdue],
            'policy' => $this->policy(),
            'permissions' => ['canManage' => true],
        ];
    }

    /** @return array<string, mixed> */
    public function showRequest(AuthContextDTO $ctx, string $idOrReference): array
    {
        $this->requireManage($ctx);
        $request = $this->find($ctx->tenant->id, $idOrReference);
        if ($request === null) {
            throw HttpException::notFound('Privacy request not found.', 'privacy_request_not_found');
        }
        return $this->staffDetail($request);
    }

    /** @return array<string, mixed> */
    public function manualVerify(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        if ($request->verifiedAt !== null) {
            throw HttpException::conflict('This privacy request is already verified.', 'privacy_already_verified');
        }
        if (in_array($request->status, ['rejected', 'withdrawn', 'completed'], true)) {
            throw HttpException::conflict('Terminal privacy requests cannot be verified.', 'privacy_request_terminal');
        }
        $method = trim((string) ($input['method'] ?? 'manual'));
        if ($method === '' || mb_strlen($method) > 60) {
            throw HttpException::validation(['method' => 'Enter a verification method (60 characters or fewer).']);
        }
        $note = trim((string) ($input['note'] ?? ''));
        $now = Dates::now();
        $request->verifiedAt = $now;
        $request->verificationMethod = $method;
        $request->verifiedBy = $ctx->user->id;
        if (in_array($request->status, ['submitted', 'identity_pending'], true)) {
            $request->status = 'verified';
        }
        $this->appendEvent($request, 'identity_verified', $ctx, $ctx->user->name, 'requester', sprintf('Identity verified manually (%s).', $method), ['method' => $method, 'note' => $note]);
        if ($note !== '') {
            $this->appendEvent($request, 'handler_note', $ctx, $ctx->user->name, 'internal', $note);
        }
        $request->updatedAt = $now;
        $this->save($request);
        $tenant = $this->tenants->find($ctx->tenant->id);
        if ($tenant !== null) {
            $token = $this->statusToken($request);
            $this->notifications->queuePrivacyMessage(
                $tenant, $request->requesterEmail, $request->requesterName, 'privacy_request_verified', $request->reference,
                'Privacy request verified',
                'Your privacy request has been verified and is now being processed. Reference: ' . $request->reference . '.',
                $this->statusUrl($tenant, $request, $token), 'Track privacy request',
            );
        }
        return $this->staffDetail($request);
    }

    /** @return array<string, mixed> */
    public function update(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        $action = strtolower(trim((string) ($input['action'] ?? 'update_status')));
        return match ($action) {
            'verify' => $this->manualVerify($ctx, $id, $input),
            'extend' => $this->extend($ctx, $request, $input),
            'clock_stop' => $this->clockStop($ctx, $request, $input),
            'clock_resume' => $this->clockResume($ctx, $request, $input),
            'apply_rectification' => $this->applyRectification($ctx, $request, $input),
            'apply_restriction' => $this->applyRestriction($ctx, $request, $input),
            'lift_restriction' => $this->liftRestriction($ctx, $request, $input),
            'withdraw_consent' => $this->withdrawConsent($ctx, $request, $input),
            'note' => $this->addInternalNote($ctx, $request, $input),
            'release_export' => $this->releaseExport($ctx, $request, $input),
            'update_status', 'status' => $this->updateStatus($ctx, $request, $input),
            default => throw HttpException::validation(['action' => 'Select a valid privacy request action.']),
        };
    }

    /** @return array<string, mixed> */
    public function prepareExport(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before preparing a data export.', 'privacy_not_verified');
        }
        if (in_array($request->status, ['rejected', 'withdrawn'], true)) {
            throw HttpException::conflict('Terminal privacy requests cannot export data.', 'privacy_request_terminal');
        }
        $policy = $this->policy();
        $includeInternal = array_key_exists('includeInternalNotes', $input)
            ? Input::bool($input['includeInternalNotes'], $policy['includeInternalNotes'])
            : $policy['includeInternalNotes'];
        $bundle = $this->buildSubjectExport($ctx->tenant, $request, $includeInternal);
        $now = Dates::now();
        $expiresAt = $this->addDays($now, (int) $policy['exportExpiryDays']);
        $request->export = [
            'id' => Ids::new('prvx'),
            'preparedAt' => $now,
            'preparedBy' => $ctx->user->id,
            'preparedByName' => $ctx->user->name,
            'expiresAt' => $expiresAt,
            'includeInternalNotes' => $includeInternal,
            'releasedAt' => null,
            'releasedBy' => null,
            'releasedByName' => null,
            'downloadCount' => 0,
            'lastDownloadedAt' => null,
            'downloadEvents' => [],
            'summary' => $bundle['summary'],
            'bundle' => $bundle,
        ];
        $this->appendEvent($request, 'export_prepared', $ctx, $ctx->user->name, 'internal', sprintf('Subject export bundle prepared (%s).', $includeInternal ? 'including policy-permitted internal notes' : 'external/requester-visible content only'), [
            'includeInternalNotes' => $includeInternal, 'expiresAt' => $expiresAt, 'counts' => $bundle['summary'],
        ]);
        if ($request->status === 'verified') {
            $request->status = 'in_progress';
        }
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($request);
    }

    /** @return array{filename:string,content:string,request:PrivacyRequestDTO,bundle:array<string,mixed>} */
    public function downloadExportStaff(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        $export = $request->export;
        if ($export === null || !is_array($export) || !is_array($export['bundle'] ?? null)) {
            throw HttpException::notFound('No export bundle has been prepared for this privacy request.', 'privacy_export_not_found');
        }
        if (Dates::isPast((string) ($export['expiresAt'] ?? ''))) {
            throw new HttpException(410, 'privacy_export_expired', 'This export bundle has expired. Prepare a fresh export.');
        }
        $request->export = $this->recordDownload($request->export, 'staff', $ctx->user->id, $ctx->user->name);
        $request->updatedAt = Dates::now();
        $this->save($request);
        $bundle = $request->export['bundle'];
        return [
            'filename' => sprintf('privacy-export-%s-%s.json', $request->reference, Dates::day(Dates::now())),
            'content' => json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'request' => $request,
            'bundle' => $bundle,
        ];
    }

    /** @return array{filename:string,content:string,reference:string} */
    public function downloadExportByToken(string $token): array
    {
        [$tenantId, $requestId, $expires] = $this->tokenParts($token, 'export');
        if ($expires < time()) {
            throw HttpException::notFound('This export link is invalid or has expired.', 'invalid_privacy_token');
        }
        $request = $this->find($tenantId, $requestId);
        if ($request === null || $request->verifiedAt === null || $request->export === null || !is_array($request->export)) {
            throw HttpException::notFound('This export link is invalid or has expired.', 'invalid_privacy_token');
        }
        if (($request->export['releasedAt'] ?? null) === null) {
            throw HttpException::notFound('This export is not available for release yet.', 'privacy_export_not_released');
        }
        if (Dates::isPast((string) ($request->export['expiresAt'] ?? ''))) {
            throw new HttpException(410, 'privacy_export_expired', 'This export bundle has expired. Contact the privacy team for a fresh export.');
        }
        $request->export = $this->recordDownload($request->export, 'requester_token', null, 'Requester', $request->requesterEmail);
        $request->updatedAt = Dates::now();
        $this->save($request);
        $bundle = $request->export['bundle'];
        return [
            'filename' => sprintf('privacy-export-%s-%s.json', $request->reference, Dates::day(Dates::now())),
            'content' => json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reference' => $request->reference,
        ];
    }

    /** @return array<string, mixed> */
    public function erasurePreview(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        if ($request->type !== 'erasure') {
            throw HttpException::validation(['type' => 'Erasure preview is only available for erasure requests.']);
        }
        $preview = $this->buildErasurePreview($ctx->tenant->id, $request);
        $now = Dates::now();
        $request->erasurePreview = $preview;
        $request->erasurePreviewAt = $now;
        $this->appendEvent($request, 'erasure_preview', $ctx, $ctx->user->name, 'internal', sprintf('Erasure preview prepared: %d ticket(s), %d service request(s), %d contact(s), %d attachment(s).', $preview['counts']['tickets'], $preview['counts']['serviceRequests'], $preview['counts']['contacts'], $preview['counts']['attachments']), ['legalHolds' => $preview['legalHolds'], 'counts' => $preview['counts']]);
        $request->updatedAt = $now;
        $this->save($request);
        return ['preview' => $preview, 'request' => $this->staffDetail($request)];
    }

    /** @return array<string, mixed> */
    public function executeErasure(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        if ($request->type !== 'erasure') {
            throw HttpException::validation(['type' => 'Erasure execution is only available for erasure requests.']);
        }
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before executing erasure.', 'privacy_not_verified');
        }
        if ($request->erasurePreviewAt === null || $request->erasurePreview === []) {
            throw HttpException::conflict('Run an erasure preview before executing erasure.', 'privacy_preview_required');
        }
        if (!Input::bool($input['confirm'] ?? false, false)) {
            throw HttpException::validation(['confirm' => 'Confirm the erasure preview before executing irreversible anonymisation.']);
        }
        $policy = $this->policy();
        $override = Input::bool($input['overrideLegalHold'] ?? false, false);
        $overrideReason = trim((string) ($input['overrideReason'] ?? ''));
        $preview = $this->buildErasurePreview($ctx->tenant->id, $request);
        if ($preview['legalHolds'] !== []) {
            if (!$policy['allowLegalHoldOverride'] || !$override || mb_strlen($overrideReason) < 5) {
                throw HttpException::conflict('One or more matching records are under legal hold/retention. Obtain approval and provide a mandatory override reason to continue.', 'privacy_legal_hold');
            }
        }
        $now = Dates::now();
        $email = strtolower($request->requesterEmail);
        $name = $request->requesterName;
        $user = $this->users->findByEmail($email);
        $userId = $user?->id;
        $matchedTicketIds = [];
        $redactedCounts = ['tickets' => 0, 'serviceRequests' => 0, 'contacts' => 0, 'outbox' => 0, 'feedback' => 0, 'attachments' => 0, 'users' => 0, 'archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $matchedTicketIds[$ticket->id] = true;
            $ticket->requester->name = 'Deleted requester';
            $ticket->requester->email = 'deleted-' . substr($ticket->id, -8) . '@redacted.invalid';
            $ticket->requester->notifyRequester = false;
            $ticket->requester->processingRestricted = true;
            $ticket->requester->phone = null;
            $ticket->requester->location = null;
            $ticket->requester->jobTitle = null;
            $ticket->title = $this->redactText($ticket->title, $name, $email);
            $ticket->description = $this->redactText($ticket->description, $name, $email);
            $ticket->resolutionNotes = $ticket->resolutionNotes !== null ? $this->redactText($ticket->resolutionNotes, $name, $email) : null;
            $ticket->stakeholderSummary = $this->redactText($ticket->stakeholderSummary, $name, $email);
            foreach ($ticket->comments as $comment) {
                $comment->body = $this->redactText($comment->body, $name, $email);
                if (strcasecmp($comment->authorName, $name) === 0) {
                    $comment->authorName = 'Deleted requester';
                }
            }
            foreach ($ticket->events as $event) {
                $event->message = $this->redactText($event->message, $name, $email);
                $event->meta = $this->redactArray($event->meta, $name, $email);
                if ($event->actorName !== null && strcasecmp($event->actorName, $name) === 0) {
                    $event->actorName = 'Deleted requester';
                }
            }
            $ticket->events[] = new TimelineEventDTO(
                Ids::new('evt'), 'privacy_erasure', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL,
                sprintf('Requester personal data erased/anonymised under privacy request %s.', $request->reference),
                ['requestId' => $request->id, 'reference' => $request->reference, 'overrideLegalHold' => $preview['legalHolds'] !== []],
            );
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $redactedCounts['tickets']++;
        }
        foreach ($this->serviceRequests->forTenant($ctx->tenant->id) as $serviceRequest) {
            if (strtolower($serviceRequest->requesterEmail) !== $email) {
                continue;
            }
            $serviceRequest->requesterName = 'Deleted requester';
            $serviceRequest->requesterEmail = 'deleted-' . substr($serviceRequest->id, -8) . '@redacted.invalid';
            $serviceRequest->requesterPhone = null;
            $serviceRequest->requesterLocation = null;
            $serviceRequest->requesterJobTitle = null;
            $serviceRequest->title = $this->redactText($serviceRequest->title, $name, $email);
            $serviceRequest->description = $this->redactText($serviceRequest->description, $name, $email);
            $serviceRequest->decisionNote = $this->redactText($serviceRequest->decisionNote, $name, $email);
            $serviceRequest->fulfillmentNotes = $this->redactText($serviceRequest->fulfillmentNotes, $name, $email);
            foreach ($serviceRequest->events as $event) {
                $event->message = $this->redactText($event->message, $name, $email);
                $event->meta = $this->redactArray($event->meta, $name, $email);
            }
            $serviceRequest->events[] = new TimelineEventDTO(
                Ids::new('evt'), 'privacy_erasure', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL,
                sprintf('Requester personal data erased/anonymised under privacy request %s.', $request->reference),
                ['requestId' => $request->id, 'reference' => $request->reference],
            );
            $serviceRequest->updatedAt = $now;
            $this->serviceRequests->save($serviceRequest);
            $redactedCounts['serviceRequests']++;
        }
        foreach ($this->contacts->forTenant($ctx->tenant->id) as $contact) {
            if (strtolower($contact->email) !== $email && ($userId === null || $contact->userId !== $userId)) {
                continue;
            }
            $contact->name = 'Deleted contact';
            $contact->email = 'deleted-contact-' . substr($contact->id, -8) . '@redacted.invalid';
            $contact->phone = null;
            $contact->jobTitle = null;
            $contact->location = null;
            $contact->notes = '';
            $contact->active = false;
            $contact->processingRestricted = true;
            $contact->userId = null;
            $contact->externalId = null;
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
            $redactedCounts['contacts']++;
        }
        if ($user !== null) {
            $user->name = 'Deleted user';
            $user->email = 'deleted-user-' . substr($user->id, -8) . '@redacted.invalid';
            $user->title = '';
            $user->phone = null;
            $user->location = null;
            $user->passwordHash = '';
            $user->active = false;
            $user->apiTokens = [];
            $user->groupIds = [];
            $user->directoryGroups = [];
            $user->directoryRoleKeys = [];
            $user->assignments = [];
            $user->roles = [];
            $user->updatedAt = $now;
            $this->users->save($user);
            $redactedCounts['users']++;
        }
        $outboxRows = $this->outbox->search($ctx->tenant->id, null, 'createdAt', 'asc', 0, 100000)['items'];
        foreach ($outboxRows as $message) {
            if (strtolower($message->toEmail) !== $email && !isset($matchedTicketIds[$message->ticketId])) {
                continue;
            }
            $message->toEmail = 'redacted@redacted.invalid';
            $message->toName = 'Deleted requester';
            $message->subject = '[redacted]';
            $message->textBody = '[redacted]';
            $message->htmlBody = '<p>[redacted]</p>';
            $message->updatedAt = $now;
            $this->outbox->save($message);
            $redactedCounts['outbox']++;
        }
        foreach ($this->feedback->forTenant($ctx->tenant->id) as $feedback) {
            if (!isset($matchedTicketIds[$feedback->ticketId])) {
                continue;
            }
            $feedback->comment = null;
            $feedback->consentContact = false;
            $feedback->updatedAt = $now;
            $this->feedback->save($feedback);
            $redactedCounts['feedback']++;
        }
        foreach ($this->attachments->forTenant($ctx->tenant->id) as $attachment) {
            $supplied = ($userId !== null && $attachment->uploadedById === $userId)
                || strcasecmp($attachment->uploadedByName, $name) === 0
                || ($attachment->entityType === 'ticket' && isset($matchedTicketIds[$attachment->entityId]));
            if (!$supplied) {
                continue;
            }
            $this->attachments->delete($ctx->tenant->id, $attachment->id);
            $this->attachmentStorage->delete($attachment->id);
            $redactedCounts['attachments']++;
        }
        if ($this->lifecycle !== null) {
            $archiveErase = $this->lifecycle->eraseArchiveSubject(
                $ctx->tenant->id,
                $email,
                $name,
                $override && $preview['legalHolds'] !== [],
                $overrideReason
            );
            foreach ((array) ($archiveErase['counts'] ?? []) as $key => $count) {
                $redactedCounts[$key] = (int) $count;
            }
        }
        $this->privacy->unrestrictEmail($ctx->tenant->id, $email);
        $request->outcomeMessage = 'Your erasure request has been completed. Personal data was erased or irreversibly anonymised where no legal retention obligation or legal hold required retention.';
        if ($preview['legalHolds'] !== []) {
            $this->appendEvent($request, 'legal_hold_override', $ctx, $ctx->user->name, 'internal', sprintf('Legal hold override approved for erasure: %s', $overrideReason), ['reason' => $overrideReason, 'tickets' => array_column($preview['legalHolds'], 'reference')]);
        }
        $this->appendEvent($request, 'erasure_executed', $ctx, $ctx->user->name, 'requester', 'Erasure/anonymisation executed. Personal data was replaced with neutral placeholders while non-personal service and audit records were retained.', ['counts' => $redactedCounts]);
        $this->appendEvent($request, 'status_completed', $ctx, $ctx->user->name, 'requester', 'Privacy request completed.');
        $request->status = 'completed';
        $request->completedAt = $now;
        $request->erasurePreview = $preview;
        $request->updatedAt = $now;
        $this->save($request);
        $tenant = $this->tenants->find($ctx->tenant->id);
        if ($tenant !== null) {
            $this->notifications->queuePrivacyMessage(
                $tenant, $request->requesterEmail, $request->requesterName, 'privacy_request_completed', $request->reference,
                'Privacy request completed',
                'Your erasure request has been completed. Reference: ' . $request->reference . '.',
                $this->statusUrl($tenant, $request, $this->statusToken($request)), 'View privacy request',
            );
        }
        return ['counts' => $redactedCounts, 'request' => $this->staffDetail($request)];
    }

    /** @return array<int, array<string, mixed>> */
    public function exportForTenant(string $tenantId): array
    {
        $rows = [];
        foreach ($this->all($tenantId) as $request) {
            $row = $request->toArray();
            unset($row['export'], $row['erasurePreview']);
            $rows[] = $row;
        }
        return $rows;
    }

    /** @param array<int, array<string, mixed>> $rows @param array<string, string> $userMap */
    public function importForTenant(array $rows, string $tenantId, array $userMap = [], bool $dry = false): int
    {
        $count = 0;
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $newId = Ids::new('prv');
            $raw['id'] = $newId;
            $raw['tenantId'] = $tenantId;
            $raw['reference'] = 'PRV-' . strtoupper(substr($newId, 4, 8));
            $raw['handlerId'] = isset($raw['handlerId']) && is_string($raw['handlerId']) ? ($userMap[$raw['handlerId']] ?? null) : null;
            $raw['verifiedBy'] = isset($raw['verifiedBy']) && is_string($raw['verifiedBy']) && $raw['verifiedBy'] !== 'requester'
                ? ($userMap[$raw['verifiedBy']] ?? null) : ($raw['verifiedBy'] ?? null);
            $events = [];
            foreach ((is_array($raw['events'] ?? null) ? $raw['events'] : []) as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $event['id'] = Ids::new('prve');
                if (is_string($event['by'] ?? null)) {
                    $event['by'] = $userMap[$event['by']] ?? null;
                }
                $events[] = $event;
            }
            $raw['events'] = $events;
            $raw['export'] = null;
            $raw['erasurePreview'] = [];
            $raw['erasurePreviewAt'] = null;
            $count++;
            if (!$dry) {
                $this->save(PrivacyRequestDTO::fromArray($raw));
            }
        }
        return $count;
    }

    public function save(PrivacyRequestDTO $request): void
    {
        $this->store->mutateTenant($request->tenantId, self::FILE, static function (array &$doc) use ($request): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            if (!is_array($doc['rateLimits'] ?? null)) {
                $doc['rateLimits'] = [];
            }
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $request->id) {
                    $doc['items'][$index] = $request->toArray();
                    return;
                }
            }
            $doc['items'][] = $request->toArray();
        }, self::DEFAULT_DOC);
    }

    /** @return array<int, array<string, mixed>> */
    public function linkPreview(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        return $this->buildErasurePreview($ctx->tenant->id, $request);
    }

    /** @return array<string, mixed> */
    private function requesterStatus(PrivacyRequestDTO $request, ?TenantDTO $tenant): array
    {
        $now = Dates::now();
        $terminal = in_array($request->status, ['completed', 'rejected', 'withdrawn'], true);
        $overdue = !$terminal && $request->dueAt !== '' && Dates::isPast($request->dueAt, $now) && $request->clockStoppedAt === null;
        $exportReady = false;
        $downloadToken = null;
        $downloadPath = null;
        if ($request->verifiedAt !== null && is_array($request->export) && ($request->export['releasedAt'] ?? null) !== null
            && !Dates::isPast((string) ($request->export['expiresAt'] ?? ''))) {
            $exportReady = true;
            $expiry = (int) strtotime((string) $request->export['expiresAt']);
            $downloadToken = $this->token($request->tenantId, $request->id, 'export', $expiry);
            $downloadPath = '/api/privacy/requests/export?token=' . rawurlencode($downloadToken);
        }
        $events = [];
        foreach ($request->events as $event) {
            if (($event['visibility'] ?? 'internal') !== 'requester') {
                continue;
            }
            $type = (string) ($event['type'] ?? 'update');
            $meta = is_array($event['meta'] ?? null) ? $event['meta'] : [];
            $safeMeta = [];
            if ($type === 'identity_verified' && isset($meta['method'])) {
                $safeMeta['method'] = (string) $meta['method'];
            } elseif ($type === 'erasure_executed' && is_array($meta['counts'] ?? null)) {
                $safeMeta['counts'] = $meta['counts'];
            } elseif (str_starts_with($type, 'status_')) {
                $safeMeta['status'] = (string) ($meta['status'] ?? substr($type, 7));
            } elseif ($type === 'rectification_applied' && is_array($meta['fields'] ?? null)) {
                $safeMeta['fields'] = array_values(array_map('strval', $meta['fields']));
            } elseif ($type === 'restriction_applied' && isset($meta['tickets'], $meta['contacts'])) {
                $safeMeta['tickets'] = (int) $meta['tickets'];
                $safeMeta['contacts'] = (int) $meta['contacts'];
            } elseif ($type === 'consent_withdrawn' && isset($meta['tickets'])) {
                $safeMeta['tickets'] = (int) $meta['tickets'];
            }
            $events[] = [
                'type' => $type,
                'at' => (string) ($event['at'] ?? ''),
                'summary' => (string) ($event['summary'] ?? ''),
                'meta' => $safeMeta,
            ];
        }
        return [
            'reference' => $request->reference,
            'type' => $request->type,
            'status' => $request->status,
            'submittedAt' => $request->submittedAt,
            'receivedAt' => $request->receivedAt,
            'verified' => $request->verifiedAt !== null,
            'verificationState' => $request->verifiedAt !== null ? 'verified' : 'pending_verification',
            'dueAt' => $request->dueAt,
            'overdue' => $overdue,
            'extendedAt' => $request->extendedAt,
            'clockStoppedAt' => $request->clockStoppedAt,
            'outcomeMessage' => $request->outcomeMessage,
            'completedAt' => $request->completedAt,
            'rejectedAt' => $request->rejectedAt,
            'withdrawnAt' => $request->withdrawnAt,
            'exportReady' => $exportReady,
            'downloadUrl' => $downloadToken,
            'downloadPath' => $downloadPath,
            'events' => $events,
            'tenant' => $tenant !== null ? ['slug' => $tenant->slug, 'name' => $tenant->name, 'supportEmail' => $tenant->supportEmail] : null,
            'policy' => [
                'responseTargetDays' => $this->policy()['responseTargetDays'],
                'exportExpiryDays' => $this->policy()['exportExpiryDays'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function staffSummary(PrivacyRequestDTO $request, bool $overdue = false): array
    {
        return [
            'id' => $request->id,
            'reference' => $request->reference,
            'type' => $request->type,
            'status' => $request->status,
            'requesterName' => $request->requesterName,
            'requesterEmail' => $request->requesterEmail,
            'submittedAt' => $request->submittedAt,
            'dueAt' => $request->dueAt,
            'verified' => $request->verifiedAt !== null,
            'verificationState' => $request->verifiedAt !== null ? 'verified' : 'pending_verification',
            'overdue' => $overdue,
            'clockStoppedAt' => $request->clockStoppedAt,
            'handlerId' => $request->handlerId,
            'hasExport' => is_array($request->export),
            'exportReleased' => is_array($request->export) && ($request->export['releasedAt'] ?? null) !== null,
            'restrictionAppliedAt' => $request->restrictionAppliedAt,
            'updatedAt' => $request->updatedAt,
        ];
    }

    /** @return array<string, mixed> */
    private function staffDetail(PrivacyRequestDTO $request): array
    {
        $now = Dates::now();
        $overdue = !in_array($request->status, ['completed', 'rejected', 'withdrawn'], true) && $request->dueAt !== '' && Dates::isPast($request->dueAt, $now) && $request->clockStoppedAt === null;
        $row = $request->toArray();
        $row['overdue'] = $overdue;
        $export = is_array($request->export) ? $request->export : null;
        if ($export !== null) {
            unset($export['bundle']);
        }
        $row['export'] = $export;
        $row['restrictions'] = $this->privacy->restrictedEmails($request->tenantId);
        $row['linked'] = $this->matchingSummary($this->buildErasurePreview($request->tenantId, $request));
        $row['permissions'] = ['canManage' => true];
        return $row;
    }

    /** @param array<string, mixed> $preview @return array<string, mixed> */
    private function matchingSummary(array $preview): array
    {
        return [
            'counts' => $preview['counts'] ?? [],
            'tickets' => $preview['tickets'] ?? [],
            'serviceRequests' => $preview['serviceRequests'] ?? [],
            'contacts' => $preview['contacts'] ?? [],
            'archive' => $preview['archive'] ?? [],
            'legalHolds' => $preview['legalHolds'] ?? [],
            'blockedByLegalHold' => $preview['blockedByLegalHold'] ?? false,
        ];
    }

    /** @return array<string, mixed> */
    private function buildSubjectExport(TenantDTO $tenant, PrivacyRequestDTO $request, bool $includeInternal): array
    {
        $email = strtolower($request->requesterEmail);
        $name = $request->requesterName;
        $user = $this->users->findByEmail($email);
        $userGroups = [];
        if ($user !== null) {
            foreach ($user->groupIds as $groupId) {
                $userGroups[] = $groupId;
            }
        }
        $tickets = [];
        $ticketIds = [];
        $attachmentsOut = [];
        $attachments = $this->attachments->forTenant($tenant->id);
        foreach ($this->tickets->forTenant($tenant->id) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $ticketIds[$ticket->id] = true;
            $comments = [];
            foreach ($ticket->comments as $comment) {
                if (!$includeInternal && $comment->isInternal()) {
                    continue;
                }
                $comments[] = [
                    'id' => $comment->id, 'authorName' => $comment->authorName, 'authorRole' => $comment->authorRole,
                    'visibility' => $comment->visibility, 'body' => $comment->body, 'createdAt' => $comment->createdAt, 'viaEmail' => $comment->viaEmail,
                ];
            }
            $events = [];
            foreach ($ticket->events as $event) {
                if (!$includeInternal && $event->visibility === TimelineEventDTO::VISIBILITY_INTERNAL) {
                    continue;
                }
                $events[] = [
                    'id' => $event->id, 'type' => $event->type, 'at' => $event->at, 'actorName' => $event->actorName,
                    'visibility' => $event->visibility, 'message' => $event->message, 'meta' => $event->meta,
                ];
            }
            $ticketAttachments = [];
            foreach ($attachments as $attachment) {
                if ($attachment->entityType === 'ticket' && $attachment->entityId === $ticket->id) {
                    $supplied = ($user !== null && $attachment->uploadedById === $user->id) || strcasecmp($attachment->uploadedByName, $name) === 0;
                    $row = [
                        'id' => $attachment->id, 'filename' => $attachment->filename, 'mime' => $attachment->mime,
                        'sizeBytes' => $attachment->sizeBytes, 'sha256' => $attachment->sha256, 'description' => $attachment->description,
                        'uploadedByName' => $attachment->uploadedByName, 'uploadedAt' => $attachment->uploadedAt, 'suppliedByRequester' => $supplied,
                    ];
                    if ($supplied) {
                        $bytes = $this->attachmentStorage->read($attachment->id);
                        if ($bytes !== null) {
                            $row['contentBase64'] = base64_encode($bytes);
                        }
                    }
                    $ticketAttachments[] = $row;
                    $attachmentsOut[] = $row;
                }
            }
            $tickets[] = [
                'id' => $ticket->id, 'number' => $ticket->number, 'type' => $ticket->type, 'title' => $ticket->title,
                'description' => $ticket->description, 'status' => $ticket->status, 'priority' => $ticket->priority,
                'category' => $ticket->category, 'channel' => $ticket->channel, 'createdAt' => $ticket->createdAt,
                'updatedAt' => $ticket->updatedAt, 'resolvedAt' => $ticket->resolvedAt, 'closedAt' => $ticket->closedAt,
                'resolutionNotes' => $includeInternal ? $ticket->resolutionNotes : null,
                'requester' => $ticket->requester->toArray(),
                'comments' => $comments, 'events' => $events, 'attachments' => $ticketAttachments,
            ];
        }
        $serviceRequests = [];
        $serviceRequestIds = [];
        foreach ($this->serviceRequests->forTenant($tenant->id) as $requestRow) {
            if (strtolower($requestRow->requesterEmail) !== $email) {
                continue;
            }
            $serviceRequestIds[$requestRow->id] = true;
            $events = [];
            foreach ($requestRow->events as $event) {
                if (!$includeInternal && $event->visibility === TimelineEventDTO::VISIBILITY_INTERNAL) {
                    continue;
                }
                $events[] = ['type' => $event->type, 'at' => $event->at, 'actorName' => $event->actorName, 'visibility' => $event->visibility, 'message' => $event->message, 'meta' => $event->meta];
            }
            $serviceAttachments = [];
            foreach ($attachments as $attachment) {
                if ($attachment->entityType === 'service_request' && $attachment->entityId === $requestRow->id) {
                    $row = ['id' => $attachment->id, 'filename' => $attachment->filename, 'mime' => $attachment->mime, 'sizeBytes' => $attachment->sizeBytes, 'sha256' => $attachment->sha256, 'uploadedAt' => $attachment->uploadedAt];
                    $bytes = $this->attachmentStorage->read($attachment->id);
                    if ($bytes !== null) {
                        $row['contentBase64'] = base64_encode($bytes);
                    }
                    $serviceAttachments[] = $row;
                    $attachmentsOut[] = $row;
                }
            }
            $serviceRequests[] = [
                'id' => $requestRow->id, 'reference' => $requestRow->reference, 'title' => $requestRow->title,
                'description' => $requestRow->description, 'catalogueItemName' => $requestRow->catalogueItemName,
                'status' => $requestRow->status, 'requesterName' => $requestRow->requesterName, 'requesterEmail' => $requestRow->requesterEmail,
                'requesterPhone' => $requestRow->requesterPhone, 'requesterLocation' => $requestRow->requesterLocation,
                'requesterJobTitle' => $requestRow->requesterJobTitle, 'formData' => $requestRow->formData,
                'createdAt' => $requestRow->createdAt, 'updatedAt' => $requestRow->updatedAt, 'events' => $events, 'attachments' => $serviceAttachments,
            ];
        }
        $outboxRows = [];
        foreach ($this->outbox->search($tenant->id, null, 'createdAt', 'asc', 0, 100000)['items'] as $message) {
            if (strtolower($message->toEmail) !== $email && !isset($ticketIds[$message->ticketId])) {
                continue;
            }
            $outboxRows[] = [
                'id' => $message->id, 'kind' => $message->kind, 'subject' => $message->subject,
                'toEmail' => $message->toEmail, 'toName' => $message->toName, 'status' => $message->status,
                'ticketNumber' => $message->ticketNumber, 'createdAt' => $message->createdAt, 'sentAt' => $message->sentAt,
                'textBody' => $message->textBody,
            ];
        }
        $feedbackRows = [];
        foreach ($this->feedback->forTenant($tenant->id) as $feedback) {
            if (!isset($ticketIds[$feedback->ticketId])) {
                continue;
            }
            $feedbackRows[] = [
                'id' => $feedback->id, 'ticketNumber' => $feedback->ticketNumber, 'ticketTitle' => $feedback->ticketTitle,
                'status' => $feedback->status, 'score' => $feedback->score, 'resolved' => $feedback->resolved,
                'comment' => $feedback->comment, 'consentContact' => $feedback->consentContact,
                'submittedAt' => $feedback->submittedAt, 'createdAt' => $feedback->createdAt,
            ];
        }
        $contactsOut = [];
        foreach ($this->contacts->forTenant($tenant->id) as $contact) {
            if (strtolower($contact->email) !== $email && ($user === null || $contact->userId !== $user->id)) {
                continue;
            }
            $contactsOut[] = $contact->toArray();
        }
        $account = null;
        if ($user !== null) {
            $account = [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'title' => $user->title,
                'phone' => $user->phone, 'location' => $user->location, 'active' => $user->active,
                'accountType' => $user->accountType, 'authSource' => $user->authSource,
                'roles' => array_values($user->roles), 'groupIds' => $userGroups,
                'createdAt' => $user->createdAt, 'lastLoginAt' => $user->lastLoginAt,
            ];
        }
        $attachmentsOut = array_values($attachmentsOut);
        $archiveData = $this->lifecycle?->exportSubjectArchiveData($tenant->id, $email, $name) ?? [
            'records' => [], 'stage2Records' => [], 'drawers' => [], 'stage2Drawers' => [],
            'counts' => ['records' => 0, 'stage2Records' => 0, 'drawers' => 0, 'stage2Drawers' => 0],
        ];
        $bundle = [
            'schema' => 'tiny-tickets-privacy-subject-export-v1',
            'generatedAt' => Dates::now(),
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug],
            'request' => [
                'reference' => $request->reference, 'type' => $request->type, 'submittedAt' => $request->submittedAt,
                'details' => $request->details, 'incidentReferences' => $request->incidentReferences,
            ],
            'subject' => ['name' => $name, 'email' => $email],
            'options' => ['includeInternalNotes' => $includeInternal],
            'summary' => [
                'tickets' => count($tickets), 'serviceRequests' => count($serviceRequests), 'outboxMessages' => count($outboxRows),
                'feedback' => count($feedbackRows), 'contacts' => count($contactsOut), 'attachments' => count($attachmentsOut),
                'account' => $account !== null ? 1 : 0,
                'archive' => $archiveData['counts'] ?? [],
            ],
            'sections' => [
                'tickets' => $tickets,
                'serviceRequests' => $serviceRequests,
                'outboxMessages' => $outboxRows,
                'feedback' => $feedbackRows,
                'contacts' => $contactsOut,
                'attachments' => $attachmentsOut,
                'account' => $account,
                'archive' => $archiveData,
                'privacyRequest' => $request->toArray(),
            ],
            'notes' => [
                'internalNotesIncluded' => $includeInternal,
                'redaction' => 'Only records matching the verified requester email (or linked account/contact) are included. Attachments only include file content supplied by the requester; third-party data is omitted.',
            ],
        ];
        unset($bundle['sections']['privacyRequest']['export']);
        return $bundle;
    }

    /** @return array<string, mixed> */
    private function buildErasurePreview(string $tenantId, PrivacyRequestDTO $request): array
    {
        $email = strtolower($request->requesterEmail);
        $ticketIds = [];
        $tickets = [];
        $legalHolds = [];
        foreach ($this->tickets->forTenant($tenantId) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $ticketIds[$ticket->id] = true;
            $tickets[] = ['id' => $ticket->id, 'number' => $ticket->number, 'title' => $ticket->title, 'status' => $ticket->status, 'legalHold' => $ticket->legalHold];
            if ($ticket->legalHold) {
                $legalHolds[] = ['id' => $ticket->id, 'reference' => $ticket->number];
            }
        }
        $serviceRequests = [];
        foreach ($this->serviceRequests->forTenant($tenantId) as $serviceRequest) {
            if (strtolower($serviceRequest->requesterEmail) === $email) {
                $serviceRequests[] = ['id' => $serviceRequest->id, 'reference' => $serviceRequest->reference, 'title' => $serviceRequest->title];
            }
        }
        $contacts = [];
        $user = $this->users->findByEmail($email);
        foreach ($this->contacts->forTenant($tenantId) as $contact) {
            if (strtolower($contact->email) === $email || ($user !== null && $contact->userId === $user->id)) {
                $contacts[] = ['id' => $contact->id, 'name' => $contact->name, 'email' => $contact->email];
            }
        }
        $outboxCount = 0;
        foreach ($this->outbox->search($tenantId, null, 'createdAt', 'asc', 0, 100000)['items'] as $message) {
            if (strtolower($message->toEmail) === $email || isset($ticketIds[$message->ticketId])) {
                $outboxCount++;
            }
        }
        $feedbackCount = 0;
        foreach ($this->feedback->forTenant($tenantId) as $feedback) {
            if (isset($ticketIds[$feedback->ticketId])) {
                $feedbackCount++;
            }
        }
        $attachmentCount = 0;
        foreach ($this->attachments->forTenant($tenantId) as $attachment) {
            if (($user !== null && $attachment->uploadedById === $user->id)
                || strcasecmp($attachment->uploadedByName, $request->requesterName) === 0
                || ($attachment->entityType === 'ticket' && isset($ticketIds[$attachment->entityId]))) {
                $attachmentCount++;
            }
        }
        $archive = $this->lifecycle?->archiveSubjectSummary($tenantId, $email, $request->requesterName) ?? [
            'counts' => ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0],
            'total' => 0, 'holds' => [],
        ];
        $holdKeys = [];
        foreach ($legalHolds as $hold) {
            $holdKeys[(string) ($hold['id'] ?? '') . ':' . (string) ($hold['reference'] ?? '')] = true;
        }
        foreach ((array) ($archive['holds'] ?? []) as $hold) {
            if (!is_array($hold)) {
                continue;
            }
            $key = (string) ($hold['id'] ?? '') . ':' . (string) ($hold['reference'] ?? '');
            if (isset($holdKeys[$key])) {
                continue;
            }
            $holdKeys[$key] = true;
            $legalHolds[] = $hold;
        }
        return [
            'previewedAt' => Dates::now(),
            'subjectEmail' => $email,
            'counts' => [
                'tickets' => count($tickets), 'serviceRequests' => count($serviceRequests), 'contacts' => count($contacts),
                'outbox' => $outboxCount, 'feedback' => $feedbackCount, 'attachments' => $attachmentCount,
                'users' => $user !== null ? 1 : 0,
                'archiveRecords' => (int) ($archive['counts']['archiveRecords'] ?? 0),
                'archiveStage2Records' => (int) ($archive['counts']['archiveStage2Records'] ?? 0),
                'archiveDrawers' => (int) ($archive['counts']['archiveDrawers'] ?? 0),
                'archiveStage2Drawers' => (int) ($archive['counts']['archiveStage2Drawers'] ?? 0),
            ],
            'tickets' => $tickets,
            'serviceRequests' => $serviceRequests,
            'contacts' => $contacts,
            'archive' => $archive,
            'legalHolds' => $legalHolds,
            'blockedByLegalHold' => $legalHolds !== [],
        ];
    }

    /** @return array<string, mixed> */
    private function updateStatus(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input): array
    {
        $now = Dates::now();
        $target = trim((string) ($input['status'] ?? ''));
        if ($target !== '' && $target !== $request->status) {
            if (in_array($target, ['verified', 'in_progress', 'awaiting_requester', 'completed'], true) && $request->verifiedAt === null) {
                throw HttpException::conflict('Verify the requester identity before progressing this privacy request.', 'privacy_not_verified');
            }
            if (!isset(self::TRANSITIONS[$request->status]) || !in_array($target, self::TRANSITIONS[$request->status], true)) {
                throw HttpException::conflict(sprintf('Cannot move privacy request from %s to %s.', $request->status, $target), 'privacy_invalid_transition');
            }
            if (in_array($target, ['rejected', 'withdrawn'], true) && !isset($input['note']) && !isset($input['outcomeMessage'])) {
                // notes are optional but useful; no hard requirement here.
            }
            $request->status = $target;
            if ($target === 'completed') {
                $request->completedAt = $now;
            } elseif ($target === 'rejected') {
                $request->rejectedAt = $now;
            } elseif ($target === 'withdrawn') {
                $request->withdrawnAt = $now;
            }
            $this->appendEvent($request, 'status_' . $target, $ctx, $ctx->user->name, in_array($target, ['rejected'], true) ? 'internal' : 'requester', sprintf('Status changed to %s.', $target), ['status' => $target]);
        }
        if (array_key_exists('outcomeMessage', $input)) {
            $message = trim((string) $input['outcomeMessage']);
            if (mb_strlen($message) > 4000) {
                throw HttpException::validation(['outcomeMessage' => 'Outcome message must be 4000 characters or fewer.']);
            }
            $request->outcomeMessage = $message !== '' ? $message : null;
        }
        if (isset($input['handlerId']) && is_string($input['handlerId']) && trim($input['handlerId']) !== '') {
            $handler = $this->users->findById(trim($input['handlerId']));
            if ($handler === null || $handler->tenantId !== $ctx->tenant->id || !$handler->active) {
                throw HttpException::validation(['handlerId' => 'Select an active user from this tenant.']);
            }
            $request->handlerId = $handler->id;
        }
        $note = trim((string) ($input['note'] ?? ''));
        if ($note !== '') {
            $this->appendEvent($request, 'handler_note', $ctx, $ctx->user->name, 'internal', $note);
        }
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($request);
    }

    private function extend(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input): array
    {
        $days = Input::int($input['days'] ?? null, 0);
        $reason = trim((string) ($input['reason'] ?? $input['note'] ?? ''));
        if ($days === null || $days < 1 || $days > 90) {
            throw HttpException::validation(['days' => 'Enter an extension between 1 and 90 days.']);
        }
        if (mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => 'Enter a reason for extending the response deadline.']);
        }
        $now = Dates::now();
        $request->dueAt = $this->addDays($request->dueAt !== '' ? $request->dueAt : $now, (int) $days);
        $request->extendedAt = $now;
        $request->extensionReason = $reason;
        $this->appendEvent($request, 'deadline_extended', $ctx, $ctx->user->name, 'internal', sprintf('Response deadline extended by %d day(s): %s', $days, $reason), ['days' => $days, 'reason' => $reason, 'dueAt' => $request->dueAt]);
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($request);
    }

    private function clockStop(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input): array
    {
        $reason = trim((string) ($input['reason'] ?? $input['note'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => 'Enter a reason for stopping the response clock.']);
        }
        if ($request->clockStoppedAt !== null) {
            throw HttpException::conflict('The privacy request response clock is already stopped.', 'privacy_clock_stopped');
        }
        $now = Dates::now();
        $request->clockStoppedAt = $now;
        $request->clockStopReason = $reason;
        $this->appendEvent($request, 'clock_stopped', $ctx, $ctx->user->name, 'internal', 'Response clock stopped: ' . $reason, ['reason' => $reason]);
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($request);
    }

    private function clockResume(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input): array
    {
        if ($request->clockStoppedAt === null) {
            throw HttpException::conflict('The privacy request response clock is not stopped.', 'privacy_clock_running');
        }
        $now = Dates::now();
        $pausedMs = max(0, Dates::diffMs($request->clockStoppedAt, $now));
        $pausedDays = (int) ceil($pausedMs / 86400000);
        if ($pausedDays > 0) {
            $request->dueAt = $this->addDays($request->dueAt, $pausedDays);
        }
        $this->appendEvent($request, 'clock_resumed', $ctx, $ctx->user->name, 'internal', sprintf('Response clock resumed after %d day(s).', $pausedDays), ['pausedDays' => $pausedDays, 'dueAt' => $request->dueAt]);
        $request->clockStoppedAt = null;
        $request->clockStopReason = null;
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($request);
    }

    private function addInternalNote(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input): array
    {
        $note = trim((string) ($input['note'] ?? ''));
        if ($note === '' || mb_strlen($note) > 4000) {
            throw HttpException::validation(['note' => 'Enter a note between 1 and 4000 characters.']);
        }
        $now = Dates::now();
        $this->appendEvent($request, 'handler_note', $ctx, $ctx->user->name, 'internal', $note);
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($request);
    }

    private function applyRectification(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $fields = is_array($input['fields'] ?? null) ? $input['fields'] : [];
        $allowed = ['name', 'email', 'phone', 'jobTitle', 'location'];
        $changes = [];
        foreach ($allowed as $field) {
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            $value = trim((string) $fields[$field]);
            if ($field === 'email' && !Input::isEmail($value)) {
                throw HttpException::validation(['fields' => 'Enter a valid email address for rectification.']);
            }
            if ($field === 'name' && mb_strlen($value) < 2) {
                throw HttpException::validation(['fields' => 'Enter a name with at least 2 characters.']);
            }
            if (mb_strlen($value) > 200) {
                throw HttpException::validation(['fields' => 'Rectification values must be 200 characters or fewer.']);
            }
            $changes[$field] = $value;
        }
        if ($changes === []) {
            throw HttpException::validation(['fields' => 'Provide at least one field to correct (name, email, phone, jobTitle or location).']);
        }
        $now = Dates::now();
        $oldEmail = strtolower($request->requesterEmail);
        $oldName = $request->requesterName;
        $before = [];
        $after = [];
        $newEmail = isset($changes['email']) ? strtolower($changes['email']) : $oldEmail;
        $newName = $changes['name'] ?? $request->requesterName;
        $ticketCount = 0;
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if (strtolower($ticket->requester->email) !== $oldEmail) {
                continue;
            }
            $before = ['name' => $ticket->requester->name, 'email' => $ticket->requester->email, 'phone' => $ticket->requester->phone, 'jobTitle' => $ticket->requester->jobTitle, 'location' => $ticket->requester->location];
            if (isset($changes['name'])) { $ticket->requester->name = $changes['name']; }
            if (isset($changes['email'])) { $ticket->requester->email = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $ticket->requester->phone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $ticket->requester->jobTitle = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
            if (array_key_exists('location', $changes)) { $ticket->requester->location = $changes['location'] !== '' ? $changes['location'] : null; }
            $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'privacy_rectification', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Requester personal details corrected under privacy request %s.', $request->reference), ['requestId' => $request->id, 'reference' => $request->reference, 'fields' => array_keys($changes)]);
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $after = ['name' => $ticket->requester->name, 'email' => $ticket->requester->email, 'phone' => $ticket->requester->phone, 'jobTitle' => $ticket->requester->jobTitle, 'location' => $ticket->requester->location];
            $ticketCount++;
        }
        $serviceRequestCount = 0;
        foreach ($this->serviceRequests->forTenant($ctx->tenant->id) as $serviceRequest) {
            if (strtolower($serviceRequest->requesterEmail) !== $oldEmail) {
                continue;
            }
            if (isset($changes['name'])) { $serviceRequest->requesterName = $changes['name']; }
            if (isset($changes['email'])) { $serviceRequest->requesterEmail = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $serviceRequest->requesterPhone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $serviceRequest->requesterJobTitle = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
            if (array_key_exists('location', $changes)) { $serviceRequest->requesterLocation = $changes['location'] !== '' ? $changes['location'] : null; }
            $serviceRequest->updatedAt = $now;
            $this->serviceRequests->save($serviceRequest);
            $serviceRequestCount++;
        }
        $contactCount = 0;
        foreach ($this->contacts->forTenant($ctx->tenant->id) as $contact) {
            if (strtolower($contact->email) !== $oldEmail) {
                continue;
            }
            $before = $before ?: ['name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone, 'jobTitle' => $contact->jobTitle, 'location' => $contact->location];
            if (isset($changes['name'])) { $contact->name = $changes['name']; }
            if (isset($changes['email'])) { $contact->email = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $contact->phone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $contact->jobTitle = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
            if (array_key_exists('location', $changes)) { $contact->location = $changes['location'] !== '' ? $changes['location'] : null; }
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
            $after = $after ?: ['name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone, 'jobTitle' => $contact->jobTitle, 'location' => $contact->location];
            $contactCount++;
        }
        $user = $this->users->findByEmail($oldEmail);
        if ($user !== null) {
            $before = $before ?: ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'jobTitle' => $user->title, 'location' => $user->location];
            if (isset($changes['name'])) { $user->name = $changes['name']; }
            if (isset($changes['email'])) { $user->email = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $user->phone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $user->title = $changes['jobTitle']; }
            if (array_key_exists('location', $changes)) { $user->location = $changes['location'] !== '' ? $changes['location'] : null; }
            $user->updatedAt = $now;
            $this->users->save($user);
            $after = $after ?: ['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'jobTitle' => $user->title, 'location' => $user->location];
        }
        $archiveCounts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        if ($this->lifecycle !== null) {
            $archiveRectify = $this->lifecycle->rectifyArchiveSubject($ctx->tenant->id, $oldName, $oldEmail, $changes);
            $archiveCounts = array_merge($archiveCounts, (array) ($archiveRectify['counts'] ?? []));
        }
        if (isset($changes['name'])) { $request->requesterName = $changes['name']; }
        if (isset($changes['email'])) { $request->requesterEmail = strtolower($changes['email']); }
        $this->appendEvent($request, 'rectification_applied', $ctx, $ctx->user->name, 'requester', sprintf('Personal data corrected for %d field(s).', count($changes)), ['before' => $before, 'after' => $after, 'fields' => array_keys($changes), 'tickets' => $ticketCount, 'serviceRequests' => $serviceRequestCount, 'contacts' => $contactCount] + $archiveCounts);
        if ($request->status === 'verified') {
            $request->status = 'in_progress';
        }
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($request);
    }

    private function applyRestriction(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $now = Dates::now();
        $email = strtolower($request->requesterEmail);
        $this->privacy->restrictEmail($ctx->tenant->id, $email, 'privacy_request', trim((string) ($input['note'] ?? $request->reference)));
        $ticketsCount = 0;
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $ticket->requester->processingRestricted = true;
            $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'privacy_restriction', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Processing restricted and outbound notifications suppressed under privacy request %s.', $request->reference), ['requestId' => $request->id, 'reference' => $request->reference]);
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $ticketsCount++;
        }
        $contactsCount = 0;
        foreach ($this->contacts->forTenant($ctx->tenant->id) as $contact) {
            if (strtolower($contact->email) !== $email) {
                continue;
            }
            $contact->processingRestricted = true;
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
            $contactsCount++;
        }
        $archiveCounts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        if ($this->lifecycle !== null) {
            $archiveRestrict = $this->lifecycle->setArchiveRestriction($ctx->tenant->id, $email, $request->requesterName, true, $request->reference);
            $archiveCounts = array_merge($archiveCounts, (array) ($archiveRestrict['counts'] ?? []));
        }
        $request->restrictionAppliedAt = $now;
        $this->appendEvent($request, 'restriction_applied', $ctx, $ctx->user->name, 'requester', sprintf('Processing restriction applied; outbound service notifications suppressed for %d ticket(s) and %d contact(s).', $ticketsCount, $contactsCount), ['tickets' => $ticketsCount, 'contacts' => $contactsCount] + $archiveCounts);
        if ($request->status === 'verified') {
            $request->status = 'in_progress';
        }
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($request);
    }

    private function liftRestriction(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $now = Dates::now();
        $email = strtolower($request->requesterEmail);
        $this->privacy->unrestrictEmail($ctx->tenant->id, $email);
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $ticket->requester->processingRestricted = false;
            $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'privacy_restriction_lifted', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Processing restriction lifted under privacy request %s.', $request->reference), ['requestId' => $request->id, 'reference' => $request->reference]);
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
        }
        foreach ($this->contacts->forTenant($ctx->tenant->id) as $contact) {
            if (strtolower($contact->email) !== $email) {
                continue;
            }
            $contact->processingRestricted = false;
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
        }
        $archiveCounts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        if ($this->lifecycle !== null) {
            $archiveRestrict = $this->lifecycle->setArchiveRestriction($ctx->tenant->id, $email, $request->requesterName, false, $request->reference);
            $archiveCounts = array_merge($archiveCounts, (array) ($archiveRestrict['counts'] ?? []));
        }
        $request->restrictionAppliedAt = null;
        $this->appendEvent($request, 'restriction_lifted', $ctx, $ctx->user->name, 'requester', 'Processing restriction lifted.', ['note' => trim((string) ($input['note'] ?? ''))] + $archiveCounts);
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($request);
    }

    private function withdrawConsent(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $now = Dates::now();
        $email = strtolower($request->requesterEmail);
        $this->privacy->restrictEmail($ctx->tenant->id, $email, 'consent_withdrawal', $request->reference);
        $count = 0;
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $ticket->requester->notifyRequester = false;
            $ticket->requester->emailPreferenceUpdatedAt = $now;
            $ticket->requester->emailPreferenceSource = 'privacy_request';
            $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'email_unsubscribed', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_PUBLIC, 'Email updates were turned off under a privacy request.', ['requestId' => $request->id, 'reference' => $request->reference]);
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $count++;
        }
        $request->restrictionAppliedAt = $now;
        $this->appendEvent($request, 'consent_withdrawn', $ctx, $ctx->user->name, 'requester', sprintf('Email updates withdrawn and outbound email suppressed for %d ticket(s).', $count), ['tickets' => $count]);
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($request);
    }

    private function releaseExport(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if (!is_array($request->export) || !is_array($request->export['bundle'] ?? null)) {
            throw HttpException::conflict('Prepare an export bundle before releasing it.', 'privacy_export_not_found');
        }
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before releasing an export.', 'privacy_not_verified');
        }
        if (Dates::isPast((string) ($request->export['expiresAt'] ?? ''))) {
            throw new HttpException(410, 'privacy_export_expired', 'This export bundle has expired. Prepare a fresh export.');
        }
        $now = Dates::now();
        $request->export['releasedAt'] = $now;
        $request->export['releasedBy'] = $ctx->user->id;
        $request->export['releasedByName'] = $ctx->user->name;
        $this->appendEvent($request, 'export_released', $ctx, $ctx->user->name, 'requester', 'Subject export bundle released to the requester via a short-lived signed link.');
        $request->updatedAt = $now;
        $this->save($request);
        $tenant = $this->tenants->find($ctx->tenant->id);
        if ($tenant !== null) {
            $expiry = (int) strtotime((string) $request->export['expiresAt']);
            $token = $this->token($request->tenantId, $request->id, 'export', $expiry);
            $link = rtrim($this->baseUrl, '/') . '/api/privacy/requests/export?token=' . rawurlencode($token);
            $this->notifications->queuePrivacyMessage(
                $tenant, $request->requesterEmail, $request->requesterName, 'privacy_export_ready', $request->reference,
                'Privacy export ready',
                'Your privacy data export is ready. The signed download link is short-lived and expires after the configured window. Reference: ' . $request->reference . '.',
                $link, 'Download privacy export',
            );
        }
        return $this->staffDetail($request);
    }

    private function notifyProgress(PrivacyRequestDTO $request, AuthContextDTO $ctx): void
    {
        if ($request->verifiedAt === null) {
            return;
        }
        $tenant = $this->tenants->find($ctx->tenant->id);
        if ($tenant === null) {
            return;
        }
        $label = ucfirst(str_replace('_', ' ', $request->status));
        $intro = 'Your privacy request status is now ' . $label . '. Reference: ' . $request->reference . '.';
        if ($request->outcomeMessage !== null && trim($request->outcomeMessage) !== '') {
            $intro .= ' ' . trim($request->outcomeMessage);
        }
        $this->notifications->queuePrivacyMessage(
            $tenant, $request->requesterEmail, $request->requesterName, 'privacy_request_' . $request->status, $request->reference,
            'Privacy request update: ' . $label,
            $intro,
            $this->statusUrl($tenant, $request, $this->statusToken($request)), 'Track privacy request',
        );
    }

    private function appendEvent(PrivacyRequestDTO $request, string $type, ?AuthContextDTO $ctx, string $byName, string $visibility, string $summary, array $meta = []): void
    {
        $request->events[] = [
            'id' => Ids::new('prve'),
            'type' => $type,
            'at' => Dates::now(),
            'by' => $ctx?->user->id,
            'byName' => $byName,
            'visibility' => $visibility,
            'summary' => $summary,
            'meta' => $meta,
        ];
        if (count($request->events) > 500) {
            $request->events = array_slice($request->events, -500);
        }
    }

    /** @return array<int, PrivacyRequestDTO> */
    private function all(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = PrivacyRequestDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function lookup(string $tenantId, string $idOrReference): ?PrivacyRequestDTO
    {
        return $this->find($tenantId, $idOrReference);
    }

    private function find(string $tenantId, string $idOrReference): ?PrivacyRequestDTO
    {
        $needle = trim($idOrReference);
        if ($needle === '') {
            return null;
        }
        foreach ($this->all($tenantId) as $request) {
            if ($request->id === $needle || strcasecmp($request->reference, $needle) === 0) {
                return $request;
            }
        }
        return null;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): PrivacyRequestDTO
    {
        $request = $this->find($ctx->tenant->id, $id);
        if ($request === null) {
            throw HttpException::notFound('Privacy request not found.', 'privacy_request_not_found');
        }
        return $request;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->can(self::PERMISSION)) {
            throw HttpException::forbidden('You do not have permission to manage privacy requests.');
        }
    }

    private function resolveTenant(?string $slug = null): ?TenantDTO
    {
        $slug = trim((string) $slug);
        if ($slug !== '') {
            $tenant = $this->tenants->findBySlug($slug) ?? $this->tenants->find($slug);
            if ($tenant !== null) {
                return $tenant;
            }
            return null;
        }
        $all = $this->tenants->all();
        usort($all, static fn (TenantDTO $a, TenantDTO $b): int => [($a->createdAt !== '' ? $a->createdAt : '9999'), $a->id] <=> [($b->createdAt !== '' ? $b->createdAt : '9999'), $b->id]);
        return $all[0] ?? null;
    }

    private function consumeRateLimit(string $tenantId, string $email, string $ip, array $policy): void
    {
        $key = hash('sha256', strtolower($email) . '|' . $ip);
        $nowTs = time();
        $cutoff = $nowTs - ((int) $policy['rateLimitWindowMinutes'] * 60);
        $max = (int) $policy['rateLimitMax'];
        $exceeded = false;
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $key, $nowTs, $cutoff, $max, &$exceeded): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $limits = is_array($doc['rateLimits'] ?? null) ? $doc['rateLimits'] : [];
            $bucketKey = $tenantId . ':' . $key;
            $stamps = array_values(array_filter(is_array($limits[$bucketKey] ?? null) ? $limits[$bucketKey] : [], static fn ($ts): bool => is_int($ts) && $ts >= $cutoff));
            if (count($stamps) >= $max) {
                $exceeded = true;
                $limits[$bucketKey] = $stamps;
            } else {
                $stamps[] = $nowTs;
                $limits[$bucketKey] = $stamps;
            }
            $doc['rateLimits'] = $limits;
        }, self::DEFAULT_DOC);
        if ($exceeded) {
            throw new HttpException(429, 'rate_limited', 'Too many privacy requests were submitted recently. Please wait and try again.');
        }
    }

    private function newReference(string $tenantId, string $id): string
    {
        $reference = 'PRV-' . strtoupper(substr($id, 4, 8));
        $existing = array_map(static fn (PrivacyRequestDTO $r): string => strtoupper($r->reference), $this->all($tenantId));
        while (in_array(strtoupper($reference), $existing, true)) {
            $reference = 'PRV-' . strtoupper(bin2hex(random_bytes(4)));
        }
        return $reference;
    }

    private function statusUrl(TenantDTO $tenant, PrivacyRequestDTO $request, string $token): string
    {
        return rtrim($this->baseUrl, '/') . '/#/privacy?tenant=' . rawurlencode($tenant->slug) . '&request=' . rawurlencode($request->reference) . '&token=' . rawurlencode($token);
    }

    private function token(string $tenantId, string $requestId, string $purpose, int $expiresAt): string
    {
        $payload = self::base64UrlEncode(implode('|', [$tenantId, $requestId, $purpose, (string) $expiresAt]));
        $signature = hash_hmac('sha256', $payload, $this->users->appSecret());
        return $payload . '.' . $signature;
    }

    /** @return array{0:string,1:string,2:int} */
    private function tokenParts(string $token, string $purpose): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw HttpException::notFound('This privacy request link is invalid or has expired.', 'invalid_privacy_token');
        }
        [$payload, $signature] = $parts;
        $expected = hash_hmac('sha256', $payload, $this->users->appSecret());
        if (!hash_equals($expected, $signature)) {
            throw HttpException::notFound('This privacy request link is invalid or has expired.', 'invalid_privacy_token');
        }
        $decoded = self::base64UrlDecode($payload);
        $segments = explode('|', $decoded);
        if (count($segments) !== 4 || $segments[0] === '' || $segments[1] === '' || $segments[2] !== $purpose) {
            throw HttpException::notFound('This privacy request link is invalid or has expired.', 'invalid_privacy_token');
        }
        $expires = (int) $segments[3];
        if ($expires < time()) {
            throw HttpException::notFound('This privacy request link is invalid or has expired.', 'invalid_privacy_token');
        }
        return [$segments[0], $segments[1], $expires];
    }

    /** @return array{0:string,1:string} */
    private function tokenIds(string $token, string $purpose): array
    {
        [$tenantId, $requestId] = $this->tokenParts($token, $purpose);
        return [$tenantId, $requestId];
    }

    private function addDays(string $at, int $days): string
    {
        try {
            return (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->modify(sprintf('+%d days', max(0, $days)))
                ->format('Y-m-d\TH:i:s.v\Z');
        } catch (\Throwable) {
            return Dates::now();
        }
    }

    /** @param array<string, mixed> $export @return array<string, mixed> */
    private function recordDownload(array $export, string $channel, ?string $actorId, string $actorName, ?string $email = null): array
    {
        $export['downloadCount'] = (int) ($export['downloadCount'] ?? 0) + 1;
        $export['lastDownloadedAt'] = Dates::now();
        $events = is_array($export['downloadEvents'] ?? null) ? $export['downloadEvents'] : [];
        $events[] = [
            'at' => Dates::now(), 'channel' => $channel, 'by' => $actorId, 'byName' => $actorName,
            'email' => $email,
        ];
        $export['downloadEvents'] = array_slice($events, -100);
        return $export;
    }

    private function redactText(string $text, string $name, string $email): string
    {
        if ($text === '') {
            return $text;
        }
        $replacements = [];
        if ($email !== '') {
            $replacements[$email] = 'deleted@redacted.invalid';
        }
        if ($name !== '') {
            $replacements[$name] = 'Deleted requester';
        }
        return str_ireplace(array_keys($replacements), array_values($replacements), $text);
    }

    /** @param array<mixed> $data @return array<mixed> */
    private function redactArray(array $data, string $name, string $email): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = $this->redactText($value, $name, $email);
            } elseif (is_array($value)) {
                $data[$key] = $this->redactArray($value, $name, $email);
            }
        }
        return $data;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $padded = str_pad($value, (int) (ceil(strlen($value) / 4) * 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
