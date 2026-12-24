<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AttachmentDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\AttachmentStorage;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Shared attachment service for all workspace entity types.
 *
 * Security properties:
 *  - tenant scoping and entity-level read authorization on every operation;
 *  - uploads require the entity's write/manage capability (or the entity's
 *    creating role for requesters) and the attachment limit;
 *  - blob bytes live outside the web root under random ids with no original
 *    extension; metadata is separate;
 *  - content type is verified from magic bytes/finfo, and the allow-list
 *    rejects executable/active formats (HTML, SVG, scripts, PHP, etc.);
 *  - SHA-256 is stored at upload and re-verified before every download;
 *  - downloads are always served as attachments with nosniff + sandbox CSP;
 *  - original filenames are sanitised for display and encoded again when
 *    written to Content-Disposition;
 *  - deletion is limited to the uploader or an actor with write/manage rights.
 */
final class AttachmentService
{
    public function __construct(
        private readonly AttachmentRepositoryInterface $attachments,
        private readonly AttachmentStorage $storage,
        private readonly ItsmConfig $config,
        private readonly TicketService $tickets,
        private readonly ChangeService $changes,
        private readonly ProblemService $problems,
        private readonly ServiceRequestService $serviceRequests,
        private readonly KnowledgeService $knowledge,
        private readonly AssetService $assets,
        private readonly ?SaleSailRepositoryInterface $saleSail = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
        private readonly ?TenantQuotaService $quotas = null,
        private readonly ?AttachmentScannerService $scanner = null,
        private readonly ?AttachmentAuditService $audit = null,
    ) {
    }

    /** @return array<string,mixed> */
    private function config(): array
    {
        $cfg = $this->config->get('attachments', []);
        return is_array($cfg) ? $cfg : [];
    }

    /** @return array<string,array<string,mixed>> */
    public function entityTypes(): array
    {
        $entities = $this->config()['entities'] ?? [];
        return is_array($entities) ? $entities : [];
    }

    /** @return array{label:string,maxBytes:int,maxPerEntity:int} */
    public function limitsFor(string $entityType): array
    {
        $entities = $this->entityTypes();
        if (!isset($entities[$entityType]) || !is_array($entities[$entityType])) {
            throw HttpException::validation(['entityType' => 'Select a valid workspace entity type.']);
        }
        $global = $this->config();
        $entity = $entities[$entityType];
        $globalMax = (int) ($global['maxBytes'] ?? 10_485_760);
        $entityMax = (int) ($entity['maxBytes'] ?? $globalMax);
        return [
            'label' => (string) ($entity['label'] ?? $entityType),
            'maxBytes' => max(1, min($globalMax, $entityMax)),
            'maxPerEntity' => max(1, (int) ($entity['maxPerEntity'] ?? ($global['maxPerEntity'] ?? 20))),
        ];
    }

    /** @return string[]|null */
    private function allowedExtensionsFor(string $entityType): ?array
    {
        $entities = $this->entityTypes();
        $entity = $entities[$entityType] ?? null;
        if (!is_array($entity) || !is_array($entity['extensions'] ?? null)) {
            return null;
        }
        $exts = [];
        foreach ($entity['extensions'] as $ext) {
            if (is_string($ext) && trim($ext) !== '') {
                $exts[] = strtolower(ltrim(trim($ext), '.'));
            }
        }
        return $exts !== [] ? array_values(array_unique($exts)) : null;
    }

    /** @param array<string,string> $errors */
    private function enforceEntityExtension(string $entityType, string $extension, array &$errors): bool
    {
        $allowed = $this->allowedExtensionsFor($entityType);
        if ($allowed === null || in_array($extension, $allowed, true)) {
            return true;
        }
        $errors['file'] = 'This record accepts only ' . strtoupper(implode('/', $allowed)) . ' files.';
        return false;
    }

    /** @return array<string, mixed> */
    public function list(AuthContextDTO $ctx, string $entityType, string $entityId): array
    {
        $entityType = strtolower(trim($entityType));
        $limits = $this->limitsFor($entityType);
        $this->assertCanViewEntity($ctx, $entityType, $entityId);
        $items = [];
        foreach ($this->attachments->forEntity($ctx->tenant->id, $entityType, $entityId) as $attachment) {
            $items[] = $this->toPublic($ctx, $attachment);
        }
        return [
            'entityType' => $entityType,
            'entityId' => $entityId,
            'items' => $items,
            'limits' => $limits,
            'canUpload' => $this->canUploadEntity($ctx, $entityType),
        ];
    }

    /**
     * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file
     */
    public function upload(AuthContextDTO $ctx, string $entityType, string $entityId, array $file, string $description = ''): AttachmentDTO
    {
        $entityType = strtolower(trim($entityType));
        $limits = $this->limitsFor($entityType);
        $this->assertCanViewEntity($ctx, $entityType, $entityId);
        if (!$this->canUploadEntity($ctx, $entityType)) {
            throw HttpException::forbidden('You do not have permission to attach files to this record.');
        }
        if ($entityType === 'sale_sail_mail_message') {
            $message = $this->saleSail?->findMailMessage($ctx->tenant->id, $entityId);
            if ($message === null) {
                throw HttpException::notFound('The related mail message was not found.', 'attachment_entity_not_found');
            }
            if ($message->status !== 'draft') {
                throw new HttpException(409, 'mail_not_draft', 'Attachments can only be added to draft Sale Sail mail.');
            }
            if (!self::saleSailMessageManageable($ctx, $message)) {
                throw new HttpException(403, 'sale_sail_record_forbidden', 'This mail message belongs to another sales owner.');
            }
        }
        if ($entityType === 'sale_sail_offer') {
            $offer = $this->saleSail?->findOffer($ctx->tenant->id, $entityId);
            if ($offer === null) {
                throw HttpException::notFound('The related offer was not found.', 'attachment_entity_not_found');
            }
            if (!$this->saleSailOfferManageable($ctx, $offer)) {
                throw new HttpException(403, 'sale_sail_record_forbidden', 'This offer belongs to another sales owner.');
            }
            if (!in_array($offer->status, ['draft', 'changes_requested'], true)) {
                throw new HttpException(409, 'offer_locked', 'Offer attachments can only be changed while the offer is a draft or has changes requested.');
            }
        }

        $description = trim($description);
        $errors = [];
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Attachment description must be 500 characters or fewer.';
        }
        $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($uploadError !== UPLOAD_ERR_OK) {
            $errors['file'] = match ($uploadError) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is too large for the server upload limit.',
                UPLOAD_ERR_NO_FILE => 'Choose a file to upload.',
                UPLOAD_ERR_PARTIAL => 'The file upload was interrupted. Please try again.',
                default => 'The file could not be uploaded.',
            };
        }
        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if (!isset($errors['file']) && ($tmpPath === '' || !is_file($tmpPath) || !is_readable($tmpPath))) {
            $errors['file'] = 'The uploaded file is not available.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $existing = $this->attachments->forEntity($ctx->tenant->id, $entityType, $entityId);
        if (count($existing) >= $limits['maxPerEntity']) {
            throw HttpException::validation(['file' => sprintf('This record already has the maximum of %d attachments. Remove an attachment before uploading another.', $limits['maxPerEntity'])]);
        }

        $size = filesize($tmpPath);
        if ($size === false || $size <= 0) {
            throw HttpException::validation(['file' => 'The file is empty.']);
        }
        if ($size > $limits['maxBytes']) {
            throw HttpException::validation(['file' => sprintf('The file exceeds the %s MB limit for %s attachments.', rtrim(rtrim(number_format($limits['maxBytes'] / 1_048_576, 2, '.', ''), '0'), '.'), $entityType)]);
        }

        $bytes = file_get_contents($tmpPath);
        if ($bytes === false || $bytes === '' || strlen($bytes) > $limits['maxBytes']) {
            throw HttpException::validation(['file' => 'The file could not be read or exceeds the size limit.']);
        }

        $filename = $this->safeFilename((string) ($file['name'] ?? 'file'));
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $spec = $this->allowedSpecForExtension($extension);
        if ($spec === null) {
            throw HttpException::validation(['file' => 'This file type is not allowed. Allowed: PDF, images (PNG/JPEG/GIF/WebP), text/CSV/JSON, Office documents and ZIP archives.']);
        }
        if (!$this->enforceEntityExtension($entityType, $extension, $errors)) {
            throw HttpException::validation($errors);
        }
        $this->verifyContent($bytes, $extension, $spec, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->quotas?->assertCanStoreAttachment($ctx->tenant->id, strlen($bytes));
        $scan = $this->scanUpload($ctx, $bytes, $filename);

        $id = Ids::new('att');
        $sha256 = hash('sha256', $bytes);
        $now = Dates::now();
        $attachment = new AttachmentDTO(
            id: $id,
            tenantId: $ctx->tenant->id,
            entityType: $entityType,
            entityId: $entityId,
            filename: $filename,
            mime: (string) ($spec['mimes'][0] ?? 'application/octet-stream'),
            extension: $extension,
            sizeBytes: strlen($bytes),
            sha256: $sha256,
            description: $description,
            uploadedById: $ctx->user->id,
            uploadedByName: $ctx->user->name,
            uploadedAt: $now,
            scanStatus: $scan['status'],
            scanError: ($scan['ok'] ?? true) ? null : (string) ($scan['message'] ?? ''),
        );

        $this->storage->write($id, $bytes, $ctx->tenant->id, AttachmentStorage::appForEntityType($entityType));
        try {
            $this->attachments->save($attachment);
        } catch (\Throwable $e) {
            $this->storage->delete($id, $ctx->tenant->id, AttachmentStorage::appForEntityType($entityType));
            throw $e;
        }
        $this->emitUploaded($ctx, $attachment);
        return $attachment;
    }

    /**
     * Trusted server-side attachment storage for inbound mail agents. The
     * caller has already authenticated the inbound message; content rules,
     * allow-list, size/count limits and SHA-256 storage still apply.
     */
    public function storeBytes(AuthContextDTO $ctx, string $entityType, string $entityId, string $filename, string $bytes, string $description = ''): AttachmentDTO
    {
        $entityType = strtolower(trim($entityType));
        if (!isset($this->entityTypes()[$entityType])) {
            throw HttpException::validation(['entityType' => 'Select a valid workspace entity type.']);
        }
        if ($this->saleSail !== null && $entityType === 'sale_sail_mail_message') {
            $message = $this->saleSail->findMailMessage($ctx->tenant->id, $entityId);
            if ($message === null) {
                throw HttpException::notFound('The related mail message was not found.', 'attachment_entity_not_found');
            }
        }
        if ($this->saleSail !== null && $entityType === 'sale_sail_offer') {
            if ($this->saleSail->findOffer($ctx->tenant->id, $entityId) === null) {
                throw HttpException::notFound('The related offer was not found.', 'attachment_entity_not_found');
            }
        }
        $limits = $this->limitsFor($entityType);
        if (count($this->attachments->forEntity($ctx->tenant->id, $entityType, $entityId)) >= $limits['maxPerEntity']) {
            throw HttpException::validation(['file' => sprintf('This record already has the maximum of %d attachments.', $limits['maxPerEntity'])]);
        }
        $errors = [];
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Attachment description must be 500 characters or fewer.';
        }
        if ($bytes === '') {
            $errors['file'] = 'The file is empty.';
        } elseif (strlen($bytes) > $limits['maxBytes']) {
            $errors['file'] = sprintf('The file exceeds the %s MB limit.', rtrim(rtrim(number_format($limits['maxBytes'] / 1_048_576, 2, '.', ''), '0'), '.'));
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $filename = $this->safeFilename($filename);
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        $spec = $this->allowedSpecForExtension($extension);
        if ($spec === null) {
            throw HttpException::validation(['file' => 'This file type is not allowed. Allowed: PDF, images (PNG/JPEG/GIF/WebP), text/CSV/JSON, Office documents and ZIP archives.']);
        }
        if (!$this->enforceEntityExtension($entityType, $extension, $errors)) {
            throw HttpException::validation($errors);
        }
        $this->verifyContent($bytes, $extension, $spec, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->quotas?->assertCanStoreAttachment($ctx->tenant->id, strlen($bytes));
        $scan = $this->scanUpload($ctx, $bytes, $this->safeFilename($filename));
        $id = Ids::new('att');
        $attachment = new AttachmentDTO(
            id: $id,
            tenantId: $ctx->tenant->id,
            entityType: $entityType,
            entityId: $entityId,
            filename: $filename,
            mime: (string) ($spec['mimes'][0] ?? 'application/octet-stream'),
            extension: $extension,
            sizeBytes: strlen($bytes),
            sha256: hash('sha256', $bytes),
            description: trim($description),
            uploadedById: $ctx->user->id,
            uploadedByName: $ctx->user->name,
            uploadedAt: Dates::now(),
            scanStatus: $scan['status'],
            scanError: ($scan['ok'] ?? true) ? null : (string) ($scan['message'] ?? ''),
        );
        $this->storage->write($id, $bytes, $ctx->tenant->id, AttachmentStorage::appForEntityType($entityType));
        try {
            $this->attachments->save($attachment);
        } catch (\Throwable $e) {
            $this->storage->delete($id, $ctx->tenant->id, AttachmentStorage::appForEntityType($entityType));
            throw $e;
        }
        $this->emitUploaded($ctx, $attachment);
        return $attachment;
    }

    /** @return AttachmentDTO[] */
    public function itemsForEntity(string $tenantId, string $entityType, string $entityId): array
    {
        return $this->attachments->forEntity($tenantId, $entityType, $entityId);
    }

    /** @return array<int, array{id:string,filename:string,mime:string,sizeBytes:int,sha256:string,contentBase64:string}> */
    public function payloadsForEntity(string $tenantId, string $entityType, string $entityId): array
    {
        $rows = [];
        foreach ($this->attachments->forEntity($tenantId, $entityType, $entityId) as $attachment) {
            $bytes = $this->storage->read($attachment->id, $attachment->tenantId, AttachmentStorage::appForEntityType($attachment->entityType));
            if ($bytes === null || strlen($bytes) !== $attachment->sizeBytes || !hash_equals($attachment->sha256, hash('sha256', $bytes))) {
                throw new HttpException(500, 'attachment_integrity_failed', 'This attachment failed its integrity check and was not served.');
            }
            $rows[] = [
                'id' => $attachment->id,
                'filename' => $attachment->filename,
                'mime' => $attachment->mime,
                'sizeBytes' => $attachment->sizeBytes,
                'sha256' => $attachment->sha256,
                'contentBase64' => base64_encode($bytes),
            ];
        }
        return $rows;
    }

    /** @return array{filename:string,mime:string,contentType:string,bytes:string,sizeBytes:int,attachment:AttachmentDTO} */
    public function download(AuthContextDTO $ctx, string $id): array
    {
        $attachment = $this->findOrFail($ctx, $id);
        $this->assertCanViewEntity($ctx, $attachment->entityType, $attachment->entityId);
        $bytes = $this->storage->read($attachment->id, $attachment->tenantId, AttachmentStorage::appForEntityType($attachment->entityType));
        if ($bytes === null) {
            throw new HttpException(500, 'attachment_integrity_failed', 'This attachment is missing from storage and cannot be served.');
        }
        if (strlen($bytes) !== $attachment->sizeBytes || !hash_equals($attachment->sha256, hash('sha256', $bytes))) {
            throw new HttpException(500, 'attachment_integrity_failed', 'This attachment failed its integrity check and was not served. Ask the uploader to upload it again.');
        }
        $spec = $this->allowedSpecForExtension($attachment->extension);
        $contentType = is_array($spec) ? (string) ($spec['contentType'] ?? 'application/octet-stream') : 'application/octet-stream';
        $this->audit?->record($ctx->tenant->id, 'downloaded', $attachment->id, $ctx->user->id, [
            'filename' => $attachment->filename, 'entityType' => $attachment->entityType,
            'entityId' => $attachment->entityId, 'sizeBytes' => $attachment->sizeBytes, 'sha256' => $attachment->sha256,
        ]);
        return [
            'filename' => $attachment->filename,
            'mime' => $attachment->mime,
            'contentType' => $contentType,
            'bytes' => $bytes,
            'sizeBytes' => strlen($bytes),
            'attachment' => $attachment,
        ];
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $attachment = $this->findOrFail($ctx, $id);
        $this->assertCanViewEntity($ctx, $attachment->entityType, $attachment->entityId);
        if ($attachment->uploadedById !== $ctx->user->id && !$this->canManageEntity($ctx, $attachment->entityType)) {
            throw HttpException::forbidden('You do not have permission to remove this attachment.');
        }
        if ($attachment->entityType === 'sale_sail_offer' && $this->saleSail !== null) {
            $offer = $this->saleSail->findOffer($ctx->tenant->id, $attachment->entityId);
            if ($offer === null) {
                throw HttpException::notFound('The related offer was not found.', 'attachment_entity_not_found');
            }
            if (!$this->saleSailOfferManageable($ctx, $offer)) {
                throw new HttpException(403, 'sale_sail_record_forbidden', 'This offer belongs to another sales owner.');
            }
            if (!in_array($offer->status, ['draft', 'changes_requested'], true)) {
                throw new HttpException(409, 'offer_locked', 'Offer attachments can only be changed while the offer is a draft or has changes requested.');
            }
        }
        $this->attachments->delete($ctx->tenant->id, $attachment->id);
        $this->storage->delete($attachment->id, $attachment->tenantId, AttachmentStorage::appForEntityType($attachment->entityType));
        $this->audit?->record($ctx->tenant->id, 'deleted', $attachment->id, $ctx->user->id, [
            'filename' => $attachment->filename, 'entityType' => $attachment->entityType, 'entityId' => $attachment->entityId,
        ]);
        $this->events?->emit($ctx, 'tiny_tickets', 'attachment.deleted', [
            'attachmentId' => $attachment->id,
            'entityType' => $attachment->entityType,
            'entityId' => $attachment->entityId,
            'filename' => $attachment->filename,
        ], 'attachment.deleted:' . $attachment->id);
    }

    private function emitUploaded(AuthContextDTO $ctx, AttachmentDTO $attachment): void
    {
        $this->audit?->record($ctx->tenant->id, 'uploaded', $attachment->id, $ctx->user->id, [
            'filename' => $attachment->filename, 'entityType' => $attachment->entityType,
            'entityId' => $attachment->entityId, 'sizeBytes' => $attachment->sizeBytes,
            'sha256' => $attachment->sha256, 'scanStatus' => $attachment->scanStatus ?? 'skipped',
        ]);
        $this->events?->emit($ctx, 'tiny_tickets', 'attachment.uploaded', [
            'attachmentId' => $attachment->id,
            'entityType' => $attachment->entityType,
            'entityId' => $attachment->entityId,
            'filename' => $attachment->filename,
            'mime' => $attachment->mime,
            'sizeBytes' => $attachment->sizeBytes,
            'sha256' => $attachment->sha256,
        ], 'attachment.uploaded:' . $attachment->id);
    }

    /** Remove every attachment metadata row and stored blob for an entity (e.g. cascade deletion). */
    public function purgeForEntity(string $tenantId, string $entityType, string $entityId): int
    {
        $removed = 0;
        foreach ($this->attachments->forEntity($tenantId, $entityType, $entityId) as $attachment) {
            $this->attachments->delete($tenantId, $attachment->id);
            $this->storage->delete($attachment->id, $attachment->tenantId, AttachmentStorage::appForEntityType($attachment->entityType));
            $removed++;
        }
        return $removed;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): AttachmentDTO
    {
        $attachment = $this->attachments->find($ctx->tenant->id, $id);
        if ($attachment === null) {
            throw HttpException::notFound('Attachment not found.', 'attachment_not_found');
        }
        return $attachment;
    }

    /** @return array<string,mixed> */
    private function toPublic(AuthContextDTO $ctx, AttachmentDTO $attachment): array
    {
        $canDelete = $attachment->uploadedById === $ctx->user->id || $this->canManageEntity($ctx, $attachment->entityType);
        return [
            'id' => $attachment->id,
            'entityType' => $attachment->entityType,
            'entityId' => $attachment->entityId,
            'filename' => $attachment->filename,
            'mime' => $attachment->mime,
            'extension' => $attachment->extension,
            'sizeBytes' => $attachment->sizeBytes,
            'description' => $attachment->description,
            'uploadedById' => $attachment->uploadedById,
            'uploadedByName' => $attachment->uploadedByName,
            'uploadedAt' => $attachment->uploadedAt,
            'scanStatus' => $attachment->scanStatus,
            'scanError' => $attachment->scanError,
            'canDelete' => $canDelete,
            'access' => ['read' => true, 'delete' => $canDelete],
        ];
    }

    /** @return array<string,mixed>|null */
    private function allowedSpecForExtension(string $extension): ?array
    {
        if ($extension === '') {
            return null;
        }
        foreach (($this->config()['allowed'] ?? []) as $spec) {
            if (!is_array($spec)) {
                continue;
            }
            foreach (($spec['extensions'] ?? []) as $ext) {
                if (strtolower((string) $ext) === $extension) {
                    return $spec;
                }
            }
        }
        return null;
    }

    /** @param array<string,mixed> $spec @param array<string,string> $errors */
    private function verifyContent(string $bytes, string $extension, array $spec, array &$errors): void
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detected = strtolower(trim((string) $finfo->buffer($bytes)));
        $detected = trim(explode(';', $detected)[0]);
        $allowedMimes = array_map(static fn ($m): string => strtolower(trim((string) $m)), (array) ($spec['mimes'] ?? []));
        $textOnly = (bool) ($spec['textOnly'] ?? false);
        $magic = (string) ($spec['requiresMagic'] ?? '');

        if ($magic === 'pdf' && !str_starts_with($bytes, '%PDF-')) {
            $errors['file'] = 'The file content is not a valid PDF document.';
            return;
        }
        if ($magic === 'image') {
            $info = @getimagesizefromstring($bytes);
            $expected = match ($extension) {
                'png' => IMAGETYPE_PNG,
                'jpg', 'jpeg' => IMAGETYPE_JPEG,
                'gif' => IMAGETYPE_GIF,
                'webp' => IMAGETYPE_WEBP,
                default => null,
            };
            if ($info === false || $expected === null || $info[2] !== $expected) {
                $errors['file'] = 'The image content does not match its filename extension.';
                return;
            }
        }
        if ($extension === 'json') {
            json_decode($bytes, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $errors['file'] = 'The JSON attachment is not valid JSON.';
                return;
            }
        }
        if ($textOnly || in_array('text/plain', $allowedMimes, true)) {
            if (str_contains($bytes, "\0") || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F]/', $bytes) === 1) {
                $errors['file'] = 'The text attachment contains binary/control characters.';
                return;
            }
        }
        if (!in_array($detected, $allowedMimes, true)) {
            // Some environments detect Office/text files as generic zip/text.
            $lenient = ($detected === 'application/zip' && in_array('application/zip', $allowedMimes, true))
                || ($textOnly && str_starts_with($detected, 'text/'))
                || ($magic === 'pdf' && $detected === 'application/octet-stream' && str_starts_with($bytes, '%PDF-'));
            if (!$lenient) {
                $errors['file'] = 'The file content does not match an allowed file type.';
                return;
            }
        }
        if (in_array($extension, ['docx', 'xlsx', 'pptx', 'zip'], true) && !str_starts_with($bytes, "PK\x03\x04") && !str_starts_with($bytes, "PK\x05\x06")) {
            $errors['file'] = 'The archive/document content is not a valid ZIP-based file.';
        }
    }

    /** @return array{status:string,ok:bool,message:string} */
    private function scanUpload(AuthContextDTO $ctx, string $bytes, string $filename): array
    {
        if ($this->scanner === null) {
            return ['status' => 'skipped', 'ok' => true, 'message' => 'Attachment scanner is unavailable.'];
        }
        try {
            $result = $this->scanner->scan($bytes, $filename);
            $this->audit?->record($ctx->tenant->id, 'scanned', null, $ctx->user->id, [
                'filename' => $filename, 'status' => $result['status'], 'message' => $result['message'],
            ]);
            return $result;
        } catch (HttpException $e) {
            $this->audit?->record($ctx->tenant->id, 'scan_rejected', null, $ctx->user->id, [
                'filename' => $filename, 'reason' => $e->errorCode, 'message' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function safeFilename(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = basename($name);
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name, " .\t\n\r\0\x0B");
        if ($name === '' || $name === '.' || $name === '..') {
            $name = 'attachment';
        }
        if (mb_strlen($name) > 180) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $stem = mb_substr(pathinfo($name, PATHINFO_FILENAME), 0, 170);
            $name = $ext !== '' ? $stem . '.' . mb_substr($ext, 0, 10) : $stem;
        }
        return $name;
    }

    private function assertCanViewEntity(AuthContextDTO $ctx, string $entityType, string $entityId): void
    {
        if ($entityId === '') {
            throw HttpException::validation(['entityId' => 'Select a record.']);
        }
        try {
            match ($entityType) {
                'ticket' => $this->tickets->show($ctx, $entityId),
                'change' => $this->changes->show($ctx, $entityId),
                'problem' => $this->problems->show($ctx, $entityId),
                'service_request' => $this->serviceRequests->show($ctx, $entityId),
                'knowledge' => $this->knowledge->show($ctx, $entityId),
                'asset' => $this->assets->get($ctx, $entityId),
                'sale_sail_mail_message' => $this->assertSaleSailMessageAccess($ctx, $entityId),
                'sale_sail_offer' => $this->assertSaleSailOfferAccess($ctx, $entityId),
                default => throw HttpException::validation(['entityType' => 'Select a valid workspace entity type.']),
            };
        } catch (HttpException $e) {
            if (in_array($e->status, [403, 404], true)) {
                throw HttpException::notFound('The related record was not found or you do not have access to it.', 'attachment_entity_not_found');
            }
            throw $e;
        }
    }

    private function canManageEntity(AuthContextDTO $ctx, string $entityType): bool
    {
        $policyMap = [
            'asset' => 'asset',
            'problem' => 'problem',
            'knowledge' => 'knowledge_article',
        ];
        if ($this->authorization !== null && isset($policyMap[$entityType])) {
            return $this->authorization->can($ctx, $policyMap[$entityType], 'delete_attachment');
        }
        return match ($entityType) {
            'ticket' => $ctx->can('app:tiny_tickets:tickets.update'),
            'change' => $ctx->can('app:tiny_tickets:changes.manage'),
            'problem' => $ctx->can('app:tiny_tickets:problems.manage'),
            'service_request' => $ctx->can('app:tiny_tickets:service_requests.manage'),
            'knowledge' => $ctx->can('app:tiny_tickets:knowledge.manage'),
            'asset' => $ctx->can('app:tiny_tickets:assets.manage') || $ctx->can('app:tiny_tickets:ci.updateAny'),
            'sale_sail_mail_message' => $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage'),
            'sale_sail_offer' => $ctx->can('app:sale_sail:manage'),
            default => false,
        };
    }

    private function assertSaleSailMessageAccess(AuthContextDTO $ctx, string $entityId): void
    {
        $message = $this->saleSail?->findMailMessage($ctx->tenant->id, $entityId);
        if ($this->saleSail === null || $message === null) {
            throw HttpException::notFound('Mail message not found.');
        }
        if (!$ctx->can('app:sale_sail:view') && !$ctx->can('app:sale_sail:mail.use') && !$ctx->can('app:sale_sail:manage') && !$ctx->can('app:sale_sail:mail.manage')) {
            throw HttpException::forbidden('You do not have permission to view this mail message.');
        }
        if (!$this->saleSailMessageVisible($ctx, $message)) {
            throw HttpException::notFound('Mail message not found.');
        }
    }

    private function assertSaleSailOfferAccess(AuthContextDTO $ctx, string $entityId): void
    {
        $offer = $this->saleSail?->findOffer($ctx->tenant->id, $entityId);
        if ($this->saleSail === null || $offer === null) {
            throw HttpException::notFound('Offer not found.', 'sale_sail_offer_not_found');
        }
        if (!$ctx->can('app:sale_sail:view') && !$ctx->can('app:sale_sail:manage')) {
            throw HttpException::forbidden('You do not have permission to view this offer.');
        }
        if ($ctx->can('app:sale_sail:viewAll')) {
            return;
        }
        $visible = false;
        $linked = false;
        if ($offer->leadId !== null) {
            $linked = true;
            $lead = $this->saleSail->findLead($ctx->tenant->id, $offer->leadId);
            if ($lead !== null && ($lead->ownerId === null || $lead->ownerId === $ctx->user->id)) {
                $visible = true;
            }
        }
        if ($offer->opportunityId !== null) {
            $linked = true;
            $opportunity = $this->saleSail->findOpportunity($ctx->tenant->id, $offer->opportunityId);
            if ($opportunity !== null && ($opportunity->ownerId === null || $opportunity->ownerId === $ctx->user->id)) {
                $visible = true;
            }
        }
        if (!$linked || !$visible) {
            throw HttpException::notFound('Offer not found.', 'sale_sail_offer_not_found');
        }
    }

    private function saleSailOfferManageable(AuthContextDTO $ctx, \TinyTickets\Dto\SaleSailOfferDTO $offer): bool
    {
        if (!$ctx->can('app:sale_sail:manage')) {
            return false;
        }
        if ($ctx->can('app:sale_sail:viewAll')) {
            return true;
        }
        if ($offer->leadId !== null && $this->saleSail !== null) {
            $lead = $this->saleSail->findLead($ctx->tenant->id, $offer->leadId);
            if ($lead !== null && $lead->ownerId === $ctx->user->id) {
                return true;
            }
        }
        if ($offer->opportunityId !== null && $this->saleSail !== null) {
            $opportunity = $this->saleSail->findOpportunity($ctx->tenant->id, $offer->opportunityId);
            if ($opportunity !== null && $opportunity->ownerId === $ctx->user->id) {
                return true;
            }
        }
        return false;
    }

    private function saleSailMessageVisible(AuthContextDTO $ctx, \TinyTickets\Dto\SaleSailMailMessageDTO $message): bool
    {
        if ($ctx->can('app:sale_sail:viewAll')) {
            return true;
        }
        if ($this->saleSail === null) {
            return false;
        }
        $ownerVisible = static fn (?string $ownerId): bool => $ownerId === null || $ownerId === $ctx->user->id;
        $thread = $this->saleSail->findMailThread($ctx->tenant->id, $message->threadId);
        if ($thread !== null) {
            if ($thread->leadId !== null) {
                $lead = $this->saleSail->findLead($ctx->tenant->id, $thread->leadId);
                if ($lead !== null) {
                    return $ownerVisible($lead->ownerId);
                }
            }
            if ($thread->opportunityId !== null) {
                $opportunity = $this->saleSail->findOpportunity($ctx->tenant->id, $thread->opportunityId);
                if ($opportunity !== null) {
                    return $ownerVisible($opportunity->ownerId);
                }
            }
            return $ownerVisible($thread->ownerId);
        }
        return $ownerVisible($message->ownerId);
    }

    private static function saleSailMessageManageable(AuthContextDTO $ctx, \TinyTickets\Dto\SaleSailMailMessageDTO $message): bool
    {
        if (!$ctx->can('app:sale_sail:mail.use') && !$ctx->can('app:sale_sail:manage') && !$ctx->can('app:sale_sail:mail.manage')) {
            return false;
        }
        return $ctx->can('app:sale_sail:viewAll') || ($message->ownerId !== null && $message->ownerId === $ctx->user->id);
    }

    private function canUploadEntity(AuthContextDTO $ctx, string $entityType): bool
    {
        $policyMap = [
            'asset' => 'asset',
            'problem' => 'problem',
            'knowledge' => 'knowledge_article',
        ];
        if ($this->authorization !== null && isset($policyMap[$entityType])) {
            return $this->authorization->can($ctx, $policyMap[$entityType], 'upload_attachment');
        }
        if ($this->canManageEntity($ctx, $entityType)) {
            return true;
        }
        return match ($entityType) {
            'ticket' => $ctx->can('app:tiny_tickets:tickets.create'),
            'problem' => $ctx->can('app:tiny_tickets:problems.create'),
            'service_request' => $ctx->can('app:tiny_tickets:service_requests.create'),
            'knowledge' => $ctx->can('app:tiny_tickets:knowledge.create'),
            'sale_sail_mail_message' => $ctx->can('app:sale_sail:mail.use') || $ctx->can('app:sale_sail:manage') || $ctx->can('app:sale_sail:mail.manage'),
            'sale_sail_offer' => $ctx->can('app:sale_sail:manage'),
            default => false,
        };
    }
}
