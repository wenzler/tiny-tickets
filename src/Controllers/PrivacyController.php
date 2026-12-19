<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\PrivacyRequestService;
use TinyTickets\Services\PrivacyService;
use TinyTickets\Support\Input;

final class PrivacyController
{
    public function __construct(
        private readonly PrivacyService $privacy,
        private readonly PrivacyRequestService $privacyRequests,
        private readonly AuthService $auth,
    ) {
    }

    public function unsubscribe(Request $request): Response
    {
        $token = Input::str($request->json(), 'token', '') ?? '';
        if ($token === '') {
            throw HttpException::validation(['token' => 'The unsubscribe token is missing.']);
        }
        return Response::json(['data' => $this->privacy->unsubscribe($token)]);
    }

    public function requestOptions(Request $request): Response
    {
        $tenant = $request->queryString('tenant', '') ?? $request->queryString('tenantSlug', '') ?? '';
        return Response::json(['data' => $this->privacyRequests->publicOptions($tenant !== '' ? $tenant : null)]);
    }

    public function submitRequest(Request $request): Response
    {
        return Response::json(['data' => $this->privacyRequests->submit($request->json(), $request->ip)], 202);
    }

    public function requestStatus(Request $request): Response
    {
        $token = $request->queryString('token', '') ?? '';
        if ($token === '') {
            throw HttpException::validation(['token' => 'A privacy request status token is required.']);
        }
        return Response::json(['data' => $this->privacyRequests->statusByToken($token)]);
    }

    public function verifyRequest(Request $request): Response
    {
        $body = $request->json();
        $token = trim((string) ($body['token'] ?? $request->queryString('token', '') ?? ''));
        if ($token === '') {
            throw HttpException::validation(['token' => 'A privacy request verification token is required.']);
        }
        return Response::json(['data' => $this->privacyRequests->verifyByToken($token)]);
    }

    public function downloadRequestExport(Request $request): Response
    {
        $token = $request->queryString('token', '') ?? '';
        if ($token === '') {
            throw HttpException::validation(['token' => 'An export token is required.']);
        }
        $result = $this->privacyRequests->downloadExportByToken($token);
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
        ], $result['content']);
    }

    public function listRequests(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->listRequests($ctx, $request->query)]);
    }

    public function showRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->showRequest($ctx, (string) $params['id'])]);
    }

    public function updateRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->update($ctx, (string) $params['id'], $request->json())]);
    }

    public function verifyStaff(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->manualVerify($ctx, (string) $params['id'], $request->json())]);
    }

    public function prepareExport(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->prepareExport($ctx, (string) $params['id'], $request->json())]);
    }

    public function downloadStaffExport(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $result = $this->privacyRequests->downloadExportStaff($ctx, (string) $params['id']);
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
        ], $result['content']);
    }

    public function erasurePreview(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->erasurePreview($ctx, (string) $params['id'])]);
    }

    public function erasureExecute(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->executeErasure($ctx, (string) $params['id'], $request->json())]);
    }

    public function linkPreview(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->linkPreview($ctx, (string) $params['id'])]);
    }
}
