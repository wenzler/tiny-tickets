<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\PrivacyRequestDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Privacy\PrivacyPayload;
use TinyTickets\Privacy\PrivacySubject;
use TinyTickets\Privacy\PrivacySubjectProviderRegistry;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Governance cross-app privacy centre: public data-subject request intake
 * with signed email verification and status tokens, staff queue/audit
 * workflow, server-side subject export bundles with expiry/short-lived
 * download tokens, previewed cross-app erasure with legal-hold protection,
 * rectification, restriction and objection handling. App-specific data access
 * is delegated to registered PrivacySubjectProviderInterface providers.
 */
final class PrivacyRequestService
{
    public const FILE = 'privacy_requests.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => [], 'rateLimits' => []];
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
        private readonly ItsmConfig $config,
        private readonly TenantRepositoryInterface $tenants,
        private readonly NotificationService $notifications,
        private readonly string $baseUrl,
        private readonly PrivacySubjectProviderRegistry $providers,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
    ) {
    }

    public function authorization(): AuthorizationService
    {
        if ($this->authorization === null) {
            throw new \RuntimeException('Governance authorization service is not configured.');
        }
        return $this->authorization;
    }

    public function canManage(AuthContextDTO $ctx): bool
    {
        return $this->authorization()->can($ctx, 'governance_privacy_request', 'manage');
    }

    /** @return array<string, bool> */
    public function accessPayload(AuthContextDTO $ctx): array
    {
        return $this->authorization()->accessMap($ctx, 'governance_privacy_request', GovernancePolicies::privacyScopeObject($ctx->tenant->id));
    }

    /** @param array<string, mixed> $request @return array<string, bool> */
    private function requestAccessMap(AuthContextDTO $ctx, array $request): array
    {
        return $this->authorization()->accessMap($ctx, 'governance_privacy_request', GovernancePolicies::privacyRequestObject($request));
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

    /** @return array<int,array{id:string,label:string,capabilities:string[]}> */
    public function providers(): array
    {
        return $this->providers->metadata();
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
            $summaryRow = $this->staffSummary($request, $isOverdue);
            $summaryRow['access'] = $this->requestAccessMap($ctx, $request->toArray());
            $rows[] = $summaryRow;
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $b['submittedAt'], (string) $a['submittedAt']));
        return [
            'requests' => $rows,
            'total' => count($rows),
            'counts' => $counts + ['overdue' => $overdue],
            'policy' => $this->policy(),
            'providers' => $this->providers->metadata(),
            'permissions' => ['canManage' => true],
            'access' => $this->accessPayload($ctx),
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
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        $preview = $this->previewSubject($this->subjectFor($ctx->tenant, $request->requesterEmail, $request->requesterName));
        $now = Dates::now();
        $request->erasurePreview = $preview;
        $request->erasurePreviewAt = $now;
        $this->appendEvent($request, 'erasure_preview', $ctx, $ctx->user->name, 'internal', sprintf('Erasure preview prepared: %d ticket(s), %d service request(s), %d contact(s), %d attachment(s).', $preview['counts']['tickets'] ?? 0, $preview['counts']['serviceRequests'] ?? 0, $preview['counts']['contacts'] ?? 0, $preview['counts']['attachments'] ?? 0), ['legalHolds' => $preview['legalHolds'], 'counts' => $preview['counts'], 'providers' => $preview['providers']]);
        $request->updatedAt = $now;
        $this->save($request);
        return ['preview' => $preview, 'request' => $this->staffDetail($ctx, $request)];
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
        $subject = $this->subjectFor($ctx->tenant, $request->requesterEmail, $request->requesterName);
        $preview = $this->previewSubject($subject);
        if ($preview['legalHolds'] !== []) {
            if (!$policy['allowLegalHoldOverride'] || !$override || mb_strlen($overrideReason) < 5) {
                throw HttpException::conflict('One or more matching records are under legal hold/retention. Obtain approval and provide a mandatory override reason to continue.', 'privacy_legal_hold');
            }
        }
        $now = Dates::now();
        $counts = [];
        $providerOptions = [
            'reference' => $request->reference,
            'requestId' => $request->id,
            'overrideLegalHold' => $override && $preview['legalHolds'] !== [],
            'overrideReason' => $overrideReason,
        ];
        foreach ($this->providers->all() as $provider) {
            $result = $provider->erase($ctx, $subject, $providerOptions);
            $counts = PrivacyPayload::mergeCounts($counts, is_array($result['counts'] ?? null) ? $result['counts'] : []);
        }
        $this->privacy->unrestrictEmail($ctx->tenant->id, $subject->email);
        $request->outcomeMessage = 'Your erasure request has been completed. Personal data was erased or irreversibly anonymised where no legal retention obligation or legal hold required retention.';
        if ($preview['legalHolds'] !== []) {
            $this->appendEvent($request, 'legal_hold_override', $ctx, $ctx->user->name, 'internal', sprintf('Legal hold override approved for erasure: %s', $overrideReason), ['reason' => $overrideReason, 'tickets' => array_column($preview['legalHolds'], 'reference')]);
        }
        $this->appendEvent($request, 'erasure_executed', $ctx, $ctx->user->name, 'requester', 'Erasure/anonymisation executed. Personal data was replaced with neutral placeholders while non-personal service and audit records were retained.', ['counts' => $counts]);
        $this->appendEvent($request, 'status_completed', $ctx, $ctx->user->name, 'requester', 'Privacy request completed.');
        $request->status = 'completed';
        $request->completedAt = $now;
        $request->erasurePreview = $preview;
        $request->updatedAt = $now;
        $this->save($request);
        $this->events?->emit($ctx, 'governance', 'privacy.request.completed', [
            'requestId' => $request->id,
            'reference' => $request->reference,
            'type' => $request->type,
            'status' => $request->status,
        ], 'privacy.request.completed:' . $request->id);
        $tenant = $this->tenants->find($ctx->tenant->id);
        if ($tenant !== null) {
            $this->notifications->queuePrivacyMessage(
                $tenant, $request->requesterEmail, $request->requesterName, 'privacy_request_completed', $request->reference,
                'Privacy request completed',
                'Your erasure request has been completed. Reference: ' . $request->reference . '.',
                $this->statusUrl($tenant, $request, $this->statusToken($request)), 'View privacy request',
            );
        }
        return ['counts' => $counts, 'request' => $this->staffDetail($ctx, $request)];
    }

    /** @return array<int, array<string, mixed>> */
    /**
     * Tenant-scoped privacy audit event projection for the unified Governance
     * audit ledger. Internal handler notes are summarised generically and
     * personal-data before/after values in event meta are not exported.
     *
     * @return array<int,array<string,mixed>>
     */
    public function auditEventsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->all($tenantId) as $request) {
            foreach ($request->events as $event) {
                if (!is_array($event)) {
                    continue;
                }
                $type = (string) ($event['type'] ?? 'update');
                $meta = is_array($event['meta'] ?? null) ? $event['meta'] : [];
                $safeMeta = [];
                foreach (['status', 'method', 'fields', 'counts', 'days', 'dueAt', 'pausedDays', 'tickets', 'contacts', 'includeInternalNotes', 'expiresAt'] as $key) {
                    if (array_key_exists($key, $meta) && (is_scalar($meta[$key]) || is_array($meta[$key]))) {
                        $safeMeta[$key] = $meta[$key];
                    }
                }
                if (isset($meta['legalHolds']) && is_array($meta['legalHolds'])) {
                    $safeMeta['legalHoldCount'] = count($meta['legalHolds']);
                }
                $summary = (string) ($event['summary'] ?? '');
                if ($type === 'handler_note') {
                    $summary = 'Internal handler note recorded.';
                }
                $out[] = [
                    'id' => (string) ($event['id'] ?? ''),
                    'requestId' => $request->id,
                    'reference' => $request->reference,
                    'requestType' => $request->type,
                    'requestStatus' => $request->status,
                    'eventType' => $type,
                    'visibility' => (string) ($event['visibility'] ?? 'internal'),
                    'at' => (string) ($event['at'] ?? $request->updatedAt),
                    'byId' => isset($event['by']) && is_string($event['by']) ? $event['by'] : null,
                    'byName' => (string) ($event['byName'] ?? ''),
                    'summary' => $summary,
                    'meta' => $safeMeta,
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')));
        return $out;
    }

    /**
     * Metadata-only privacy export artifact projection for the evidence index.
     * Bundle contents and requester contact details are intentionally omitted.
     *
     * @return array<int,array<string,mixed>>
     */
    public function exportArtifactsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->all($tenantId) as $request) {
            $export = is_array($request->export) ? $request->export : null;
            if ($export === null) {
                continue;
            }
            $out[] = [
                'id' => (string) ($export['id'] ?? ($request->id . ':export')),
                'requestId' => $request->id,
                'reference' => $request->reference,
                'requestType' => $request->type,
                'preparedAt' => (string) ($export['preparedAt'] ?? ''),
                'preparedById' => $export['preparedBy'] ?? null,
                'preparedByName' => (string) ($export['preparedByName'] ?? ''),
                'expiresAt' => $export['expiresAt'] ?? null,
                'releasedAt' => $export['releasedAt'] ?? null,
                'releasedById' => $export['releasedBy'] ?? null,
                'releasedByName' => $export['releasedByName'] ?? null,
                'includeInternalNotes' => (bool) ($export['includeInternalNotes'] ?? false),
                'downloadCount' => (int) ($export['downloadCount'] ?? 0),
                'lastDownloadedAt' => $export['lastDownloadedAt'] ?? null,
                'summary' => is_array($export['summary'] ?? null) ? $export['summary'] : [],
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['preparedAt'] ?? ''), (string) ($a['preparedAt'] ?? '')));
        return $out;
    }

    /**
     * Tenant-scoped privacy exception summary (overdue requests and status
     * counts) for the compliance exception dashboard.
     *
     * @return array{counts:array<string,int>,overdue:array<int,array<string,mixed>>}
     */
    public function auditSummaryForTenant(string $tenantId): array
    {
        $now = Dates::now();
        $counts = array_fill_keys(self::STATUSES, 0);
        $overdue = [];
        foreach ($this->all($tenantId) as $request) {
            $counts[$request->status] = ($counts[$request->status] ?? 0) + 1;
            $isOverdue = !in_array($request->status, ['completed', 'rejected', 'withdrawn'], true)
                && $request->dueAt !== ''
                && Dates::isPast($request->dueAt, $now)
                && $request->clockStoppedAt === null;
            if ($isOverdue) {
                $overdue[] = [
                    'id' => $request->id,
                    'reference' => $request->reference,
                    'type' => $request->type,
                    'status' => $request->status,
                    'dueAt' => $request->dueAt,
                    'verified' => $request->verifiedAt !== null,
                ];
            }
        }
        $counts['overdue'] = count($overdue);
        return ['counts' => $counts, 'overdue' => $overdue];
    }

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

    /** @return array<string, mixed> */
    public function linkPreview(AuthContextDTO $ctx, string $id): array
    {
        $this->requireManage($ctx);
        $request = $this->findOrFail($ctx, $id);
        return $this->previewSubject($this->subjectFor($ctx->tenant, $request->requesterEmail, $request->requesterName));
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
    private function staffDetail(AuthContextDTO $ctx, PrivacyRequestDTO $request): array
    {
        $tenant = $ctx->tenant;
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
        $preview = $this->previewSubject($this->subjectFor($tenant, $request->requesterEmail, $request->requesterName));
        $row['linked'] = $this->matchingSummary($preview);
        $row['permissions'] = ['canManage' => true];
        $row['access'] = $this->requestAccessMap($ctx, $row);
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
            'providers' => $preview['providers'] ?? [],
            'legalHolds' => $preview['legalHolds'] ?? [],
            'blockedByLegalHold' => $preview['blockedByLegalHold'] ?? false,
        ];
    }

    /** @return array<string, mixed> */
    private function buildSubjectExport(TenantDTO $tenant, PrivacyRequestDTO $request, bool $includeInternal): array
    {
        $subject = $this->subjectFor($tenant, $request->requesterEmail, $request->requesterName);
        $sections = [];
        $summary = [];
        $providerSummary = [];
        foreach ($this->providers->all() as $provider) {
            $export = $provider->export($subject, $includeInternal);
            $providerSummary[$provider->id()] = [
                'label' => $provider->label(),
                'counts' => $export['counts'] ?? [],
            ];
            foreach (($export['summary'] ?? []) as $key => $value) {
                $summary[$key] = $value;
            }
            foreach (($export['sections'] ?? []) as $key => $value) {
                $sections[$key] = $value;
            }
        }
        $sections['privacyRequest'] = $request->toArray();
        unset($sections['privacyRequest']['export']);
        return [
            'schema' => 'tiny-tickets-privacy-subject-export-v1',
            'generatedAt' => Dates::now(),
            'tenant' => ['id' => $tenant->id, 'name' => $tenant->name, 'slug' => $tenant->slug],
            'request' => [
                'reference' => $request->reference, 'type' => $request->type, 'submittedAt' => $request->submittedAt,
                'details' => $request->details, 'incidentReferences' => $request->incidentReferences,
            ],
            'subject' => ['name' => $subject->name, 'email' => $subject->email],
            'options' => ['includeInternalNotes' => $includeInternal],
            'providers' => $providerSummary,
            'summary' => $summary,
            'sections' => $sections,
            'notes' => [
                'internalNotesIncluded' => $includeInternal,
                'redaction' => 'Only records matching the verified requester email (or linked account/contact/archive subject) are included across the registered app providers. Attachments include requester-supplied file content only; third-party data is omitted.',
            ],
        ];
    }

    private function subjectFor(TenantDTO $tenant, string $email, string $name): PrivacySubject
    {
        $email = strtolower(trim($email));
        return new PrivacySubject(
            $tenant->id,
            $email,
            trim($name),
            PrivacyPayload::subjectUserIds($this->users, $tenant->id, $email),
        );
    }

    /** @return array<string, mixed> */
    private function previewSubject(PrivacySubject $subject): array
    {
        $counts = [];
        $items = [];
        $holds = [];
        $holdKeys = [];
        $links = [];
        $providerRows = [];
        foreach ($this->providers->all() as $provider) {
            $result = $provider->preview($subject);
            $providerCounts = is_array($result['counts'] ?? null) ? $result['counts'] : [];
            $counts = PrivacyPayload::mergeCounts($counts, $providerCounts);
            foreach ((is_array($result['items'] ?? null) ? $result['items'] : []) as $item) {
                if (is_array($item)) {
                    $items[] = ['provider' => $provider->id()] + $item;
                }
            }
            $providerHolds = is_array($result['holds'] ?? null) ? $result['holds'] : [];
            foreach ($providerHolds as $hold) {
                if (!is_array($hold)) {
                    continue;
                }
                $key = (string) ($hold['id'] ?? '') . ':' . (string) ($hold['reference'] ?? '');
                if (isset($holdKeys[$key])) {
                    continue;
                }
                $holdKeys[$key] = true;
                $holdeRow = $hold;
                if (!isset($holdeRow['provider'])) {
                    $holdeRow['provider'] = $provider->id();
                }
                $holds[] = $holdeRow;
            }
            foreach ((is_array($result['links'] ?? null) ? $result['links'] : []) as $key => $value) {
                if (isset($links[$key]) && is_array($links[$key]) && is_array($value)) {
                    $links[$key] = array_merge($links[$key], $value);
                } else {
                    $links[$key] = $value;
                }
            }
            $providerRows[] = [
                'id' => $provider->id(),
                'label' => $provider->label(),
                'capabilities' => array_values($provider->capabilities()),
                'counts' => $providerCounts,
                'total' => array_sum(array_map('intval', $providerCounts)),
                'holds' => count($providerHolds),
            ];
        }
        $legalHolds = array_values($holds);
        return [
            'previewedAt' => Dates::now(),
            'subjectEmail' => $subject->email,
            'counts' => $counts,
            'items' => $items,
            'providers' => $providerRows,
            'legalHolds' => $legalHolds,
            'holds' => $legalHolds,
            'blockedByLegalHold' => $legalHolds !== [],
        ] + $links;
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
        if ($request->status === 'completed') {
            $this->events?->emit($ctx, 'governance', 'privacy.request.completed', [
                'requestId' => $request->id,
                'reference' => $request->reference,
                'type' => $request->type,
                'status' => $request->status,
            ], 'privacy.request.completed:' . $request->id);
        }
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        $subject = $this->subjectFor($ctx->tenant, $oldEmail, $oldName);
        $counts = [];
        $before = [];
        $after = [];
        foreach ($this->providers->all() as $provider) {
            $result = $provider->rectify($ctx, $subject, $changes, ['requestId' => $request->id, 'reference' => $request->reference]);
            $counts = PrivacyPayload::mergeCounts($counts, is_array($result['counts'] ?? null) ? $result['counts'] : []);
            if ($before === [] && is_array($result['before'] ?? null) && $result['before'] !== []) {
                $before = $result['before'];
            }
            if ($after === [] && is_array($result['after'] ?? null) && $result['after'] !== []) {
                $after = $result['after'];
            }
        }
        $before = $before ?: ['name' => $oldName, 'email' => $oldEmail];
        $after = $after ?: ['name' => $changes['name'] ?? $oldName, 'email' => strtolower($changes['email'] ?? $oldEmail)];
        if (isset($changes['name'])) { $request->requesterName = $changes['name']; }
        if (isset($changes['email'])) { $request->requesterEmail = strtolower($changes['email']); }
        $this->appendEvent($request, 'rectification_applied', $ctx, $ctx->user->name, 'requester', sprintf('Personal data corrected for %d field(s).', count($changes)), ['before' => $before, 'after' => $after, 'fields' => array_keys($changes)] + $counts);
        if ($request->status === 'verified') {
            $request->status = 'in_progress';
        }
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($ctx, $request);
    }

    private function applyRestriction(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $now = Dates::now();
        $subject = $this->subjectFor($ctx->tenant, $request->requesterEmail, $request->requesterName);
        $this->privacy->restrictEmail($ctx->tenant->id, $subject->email, 'privacy_request', trim((string) ($input['note'] ?? $request->reference)));
        $counts = [];
        foreach ($this->providers->all() as $provider) {
            $result = $provider->restrict($ctx, $subject, true, $request->reference, ['requestId' => $request->id]);
            $counts = PrivacyPayload::mergeCounts($counts, is_array($result['counts'] ?? null) ? $result['counts'] : []);
        }
        $request->restrictionAppliedAt = $now;
        $this->appendEvent($request, 'restriction_applied', $ctx, $ctx->user->name, 'requester', sprintf('Processing restriction applied; outbound service notifications suppressed for %d ticket(s) and %d contact(s).', $counts['tickets'] ?? 0, $counts['contacts'] ?? 0), ['tickets' => $counts['tickets'] ?? 0, 'contacts' => $counts['contacts'] ?? 0] + $counts);
        if ($request->status === 'verified') {
            $request->status = 'in_progress';
        }
        $request->updatedAt = $now;
        $this->save($request);
        $this->notifyProgress($request, $ctx);
        return $this->staffDetail($ctx, $request);
    }

    private function liftRestriction(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $now = Dates::now();
        $subject = $this->subjectFor($ctx->tenant, $request->requesterEmail, $request->requesterName);
        $this->privacy->unrestrictEmail($ctx->tenant->id, $subject->email);
        $counts = [];
        foreach ($this->providers->all() as $provider) {
            $result = $provider->restrict($ctx, $subject, false, $request->reference, ['requestId' => $request->id]);
            $counts = PrivacyPayload::mergeCounts($counts, is_array($result['counts'] ?? null) ? $result['counts'] : []);
        }
        $request->restrictionAppliedAt = null;
        $this->appendEvent($request, 'restriction_lifted', $ctx, $ctx->user->name, 'requester', 'Processing restriction lifted.', ['note' => trim((string) ($input['note'] ?? ''))] + $counts);
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($ctx, $request);
    }

    private function withdrawConsent(AuthContextDTO $ctx, PrivacyRequestDTO $request, array $input = []): array
    {
        if ($request->verifiedAt === null) {
            throw HttpException::conflict('Verify the requester identity before processing this privacy request.', 'privacy_not_verified');
        }
        $now = Dates::now();
        $subject = $this->subjectFor($ctx->tenant, $request->requesterEmail, $request->requesterName);
        $this->privacy->restrictEmail($ctx->tenant->id, $subject->email, 'consent_withdrawal', $request->reference);
        $counts = [];
        foreach ($this->providers->all() as $provider) {
            $result = $provider->withdrawConsent($ctx, $subject, $request->reference, ['requestId' => $request->id]);
            $counts = PrivacyPayload::mergeCounts($counts, is_array($result['counts'] ?? null) ? $result['counts'] : []);
        }
        $request->restrictionAppliedAt = $now;
        $this->appendEvent($request, 'consent_withdrawn', $ctx, $ctx->user->name, 'requester', sprintf('Email updates withdrawn and outbound email suppressed for %d ticket(s).', $counts['tickets'] ?? 0), ['tickets' => $counts['tickets'] ?? 0] + $counts);
        $request->updatedAt = $now;
        $this->save($request);
        return $this->staffDetail($ctx, $request);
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
        return $this->staffDetail($ctx, $request);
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
        if (!$this->canManage($ctx)) {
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
