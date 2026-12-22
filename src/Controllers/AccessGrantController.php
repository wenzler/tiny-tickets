<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AccessGrantDTO;
use TinyTickets\Services\AccessGrantService;
use TinyTickets\Services\AuthService;

/**
 * Generic tenant-scoped access grant CRUD endpoints. Domain apps can layer
 * their own validation/gates on the shared service; no object or ACL secrets
 * beyond grant rows are returned here.
 */
final class AccessGrantController
{
    public function __construct(
        private readonly AccessGrantService $grants,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $query = $request->query;
        $filters = [
            'appId' => $query['appId'] ?? $query['app'] ?? null,
            'objectType' => $query['objectType'] ?? $query['type'] ?? null,
            'objectId' => $query['objectId'] ?? $query['object'] ?? null,
        ];
        $rows = array_map(static fn (AccessGrantDTO $grant): array => $grant->toArray(), $this->grants->listForContext($ctx, $filters));
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $grant = $this->grants->getGrant($ctx, (string) $params['id']);
        return Response::json(['data' => $grant->toArray()]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $grant = $this->grants->createGrant($ctx, $request->json());
        return Response::json(['data' => $grant->toArray()], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $grant = $this->grants->updateGrant($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $grant->toArray()]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => ['deleted' => $this->grants->deleteGrant($ctx, (string) $params['id'])]]);
    }
}
