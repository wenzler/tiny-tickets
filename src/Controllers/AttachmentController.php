<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AttachmentService;
use TinyTickets\Services\AttachmentAuditService;
use TinyTickets\Services\AuthService;

final class AttachmentController
{
    public function __construct(
        private readonly AttachmentService $attachments,
        private readonly AuthService $auth,
        private readonly ?AttachmentAuditService $audit = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $entityType = $request->queryString('entityType', '') ?? '';
        $entityId = $request->queryString('entityId', '') ?? '';
        return Response::json(['data' => $this->attachments->list($ctx, $entityType, $entityId)]);
    }

    public function upload(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $file = $request->file('file');
        if ($file === null) {
            throw HttpException::validation(['file' => 'Choose a file to upload.']);
        }
        $attachment = $this->attachments->upload(
            $ctx,
            $request->formValue('entityType'),
            $request->formValue('entityId'),
            $file,
            $request->formValue('description')
        );
        return Response::json(['data' => [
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
            'canDelete' => true,
            'access' => ['read' => true, 'delete' => true],
        ]], 201);
    }

    public function download(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $payload = $this->attachments->download($ctx, (string) ($params['id'] ?? ''));
        $filename = $payload['filename'];
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?? 'attachment';
        $ascii = str_replace(['\\', '"'], ['_', "'"], $ascii);
        $disposition = sprintf("attachment; filename=\"%s\"; filename*=UTF-8''%s", $ascii, rawurlencode($filename));
        $headers = [
            'Content-Type' => $payload['contentType'],
            'Content-Length' => (string) $payload['sizeBytes'],
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        return new Response(200, $headers, $payload['bytes']);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $this->attachments->delete($ctx, (string) ($params['id'] ?? ''));
        return Response::json(['data' => ['deleted' => true]]);
    }

    public function audit(Request $request): Response
    {
        if ($this->audit === null) {
            throw new HttpException(500, 'server_error', 'Attachment audit service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->audit->list($ctx, $request->query)]);
    }
}
