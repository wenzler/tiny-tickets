<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DataChangeService;

final class DataChangeController
{
    public function __construct(
        private readonly DataChangeService $changes,
        private readonly AuthService $auth,
        private readonly App $app,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => [
            'changes' => $this->changes->listFor($ctx),
            'permissions' => [
                'canSubmit' => $this->changes->canSubmit($ctx),
                'canApprove' => $this->changes->canApprove($ctx),
            ],
            'access' => $this->changes->accessPayload($ctx),
        ]]);
    }

    public function approve(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = $ctx->tenant->id;
        $id = (string) ($params['id'] ?? '');
        $change = $this->changes->find($tenantId, $id);
        if ($change === null) {
            throw HttpException::notFound('Data change request not found.', 'data_change_not_found');
        }
        if (($change['status'] ?? '') !== 'pending') {
            throw HttpException::conflict('This data change has already been decided.', 'data_change_decided');
        }
        $body = $request->json();
        $note = trim((string) ($body['note'] ?? ''));
        // Validate approval permission before applying.
        $this->changes->requireApprove($ctx);
        $payload = is_array($change['body'] ?? null) ? $change['body'] : [];
        $synthetic = new Request(
            (string) ($change['method'] ?? 'POST'),
            (string) ($change['path'] ?? '/'),
            is_array($change['query'] ?? null) ? $change['query'] : [],
            ['content-type' => 'application/json', 'accept' => 'application/json'],
            json_encode($payload, JSON_THROW_ON_ERROR),
            [],
            $request->ip,
        );
        $result = $this->app->dispatchInternal($synthetic);
        if ($result->status >= 400) {
            $error = is_array($result->data) ? ($result->data['error'] ?? []) : [];
            throw new HttpException(
                $result->status,
                (string) ($error['code'] ?? 'data_change_failed'),
                (string) ($error['message'] ?? 'Unable to apply the data change.'),
                is_array($error['details'] ?? null) ? $error['details'] : [],
            );
        }
        $updated = $this->changes->approve($ctx, $id, is_array($result->data) ? ($result->data['data'] ?? $result->data) : $result->data, $note);
        $this->logDecision($ctx, 'approved', $change, $note, $result->data);
        return Response::json(['data' => ['change' => $updated, 'result' => $result->data]]);
    }

    public function reject(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $id = (string) ($params['id'] ?? '');
        $body = $request->json();
        $note = (string) ($body['note'] ?? '');
        $change = $this->changes->find($ctx->tenant->id, $id);
        if ($change === null) {
            throw HttpException::notFound('Data change request not found.', 'data_change_not_found');
        }
        $updated = $this->changes->reject($ctx, $id, $note);
        $this->logDecision($ctx, 'rejected', $change, $note, null);
        return Response::json(['data' => ['change' => $updated]]);
    }

    public function log(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $entries = $this->app->dataAuditService->listFor($ctx);
        return Response::json(['data' => [
            'entries' => $entries,
            'total' => count($entries),
            'permissions' => ['canView' => true],
            'access' => $this->app->dataAuditService->accessPayload($ctx),
        ]]);
    }

    private function logDecision(AuthContextDTO $ctx, string $event, array $change, string $note, mixed $result): void
    {
        $this->app->dataAuditService->record(
            $ctx,
            $event,
            (string) ($change['method'] ?? 'POST'),
            (string) ($change['path'] ?? ''),
            is_array($change['query'] ?? null) ? $change['query'] : [],
            is_array($change['body'] ?? null) ? $change['body'] : [],
            [
                'summary' => (string) ($change['summary'] ?? ''),
                'changeId' => (string) ($change['id'] ?? ''),
                'decisionNote' => $note,
                'result' => $result,
            ]
        );
    }
}
