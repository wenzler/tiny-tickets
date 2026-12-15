<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\GroupService;
use TinyTickets\Transformers\GroupTransformer;

final class GroupController
{
    public function __construct(
        private readonly GroupService $groups,
        private readonly UserRepositoryInterface $users,
        private readonly GroupTransformer $transformer,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantUsers = $this->users->forTenant($ctx->tenant->id);
        $rows = array_map(
            fn (GroupDTO $group): array => $this->transformer->toApi($group, $tenantUsers),
            $this->groups->list($ctx)
        );
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $group = $this->groups->create($ctx, $request->json());
        return Response::json(['data' => $this->transformer->toApi($group, $this->users->forTenant($ctx->tenant->id))], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $group = $this->groups->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($group, $this->users->forTenant($ctx->tenant->id))]);
    }

    public function deactivate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $group = $this->groups->deactivate($ctx, (string) $params['id']);
        return Response::json(['data' => $this->transformer->toApi($group, $this->users->forTenant($ctx->tenant->id))]);
    }
}
