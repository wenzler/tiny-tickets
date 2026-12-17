<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TenantTransferService;
use TinyTickets\Support\Input;

final class TenantTransferController
{
    public function __construct(private readonly TenantTransferService $transfer, private readonly AuthService $auth)
    {
    }

    public function export(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $bundle = $this->transfer->export($ctx, (string) $params['id'], [
            'mode' => $request->queryString('mode', 'blueprint') ?? 'blueprint',
            'includeAttachments' => ($request->queryString('attachments', '1') ?? '1') !== '0',
        ]);
        return Response::json(['data' => $bundle]);
    }

    public function import(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $body = $request->json();
        $bundle = $body['bundle'] ?? null;
        if (!is_array($bundle)) {
            throw HttpException::validation(['bundle' => 'Paste or upload a Tiny Tickets tenant export bundle.']);
        }
        $result = $this->transfer->importInto($ctx, (string) $params['id'], $bundle, [
            'dryRun' => Input::bool($body['dryRun'] ?? false, false),
            'includeUsers' => Input::bool($body['includeUsers'] ?? true, true),
            'includeTransactions' => Input::bool($body['includeTransactions'] ?? true, true),
        ]);
        return Response::json(['data' => $result]);
    }

    public function cloneTenant(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $body = $request->json();
        $bundle = $body['bundle'] ?? null;
        if (!is_array($bundle)) {
            throw HttpException::validation(['bundle' => 'Paste or upload a Tiny Tickets tenant export bundle.']);
        }
        $result = $this->transfer->cloneTenant($ctx, $bundle, [
            'name' => Input::str($body, 'name', '') ?? '',
            'slug' => Input::str($body, 'slug', '') ?? '',
            'dryRun' => Input::bool($body['dryRun'] ?? false, false),
            'includeUsers' => Input::bool($body['includeUsers'] ?? true, true),
            'includeTransactions' => Input::bool($body['includeTransactions'] ?? true, true),
        ]);
        return Response::json(['data' => $result], !empty($result['dryRun']) ? 200 : 201);
    }
}
