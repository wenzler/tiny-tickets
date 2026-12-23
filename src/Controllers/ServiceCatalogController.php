<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ServiceCatalogService;

final class ServiceCatalogController
{
    public function __construct(
        private readonly ServiceCatalogService $catalog,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $manage = $request->queryString('manage', '') === '1';
        if ($manage) {
            if ($this->catalog->canManage($ctx)) {
                return Response::json(['data' => ['items' => $this->catalog->listAll($ctx), 'permissions' => ['canManage' => true, 'canManageOwn' => $this->catalog->canManageOwn($ctx)], 'access' => ['read' => true, 'manage' => true, 'manage_own' => $this->catalog->canManageOwn($ctx)]]]);
            }
            if ($this->catalog->canManageOwn($ctx)) {
                return Response::json(['data' => ['items' => $this->catalog->listOwned($ctx), 'permissions' => ['canManage' => false, 'canManageOwn' => true], 'access' => ['read' => true, 'manage' => false, 'manage_own' => true]]]);
            }
            return Response::json(['data' => ['items' => $this->catalog->listForRequester($ctx, $this->context($request)), 'permissions' => ['canManage' => false, 'canManageOwn' => false], 'access' => ['read' => true, 'manage' => false, 'manage_own' => false]]]);
        }
        return Response::json(['data' => [
            'items' => $this->catalog->listForRequester($ctx, $this->context($request)),
            'permissions' => ['canManage' => $this->catalog->canManage($ctx)],
        ]]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $item = $this->catalog->find($ctx->tenant->id, (string) ($params['id'] ?? ''));
        if ($item === null) {
            return Response::json(['error' => ['code' => 'service_catalog_item_not_found', 'message' => 'Catalogue item not found.', 'details' => []]], 404);
        }
        return Response::json(['data' => $item->toArray()]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $item = $this->catalog->create($ctx, $request->json());
        return Response::json(['data' => $item->toArray()], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $item = $this->catalog->update($ctx, (string) ($params['id'] ?? ''), $request->json());
        return Response::json(['data' => $item->toArray()]);
    }

    public function deactivate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $item = $this->catalog->deactivate($ctx, (string) ($params['id'] ?? ''));
        return Response::json(['data' => $item->toArray()]);
    }

    /** @return array<string, mixed> */
    private function context(Request $request): array
    {
        return [
            'requesterLocation' => $request->queryString('location', '') ?? '',
            'customerOrganisationId' => $request->queryString('organisationId', '') ?? '',
            'contractId' => $request->queryString('contractId', '') ?? '',
            'assetIds' => $request->queryString('ciId', '') !== '' ? [$request->queryString('ciId', '')] : [],
        ];
    }
}
