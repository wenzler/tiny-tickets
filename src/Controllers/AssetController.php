<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\AssetService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TicketService;
use TinyTickets\Transformers\AssetTransformer;

final class AssetController
{
    public function __construct(
        private readonly AssetService $assets,
        private readonly TicketService $tickets,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly AssetTransformer $transformer,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $assets = $this->assets->list($ctx);
        $refs = $this->refs($ctx);
        $rows = array_map(fn (AssetDTO $asset): array => $this->transformer->toApi($asset, $ctx, $refs), $assets);
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $asset = $this->assets->get($ctx, (string) $params['id']);
        $data = $this->transformer->toApi($asset, $ctx, $this->refs($ctx));

        // Linked incidents are resolved with the caller's normal ticket scope,
        // so agents only see linked incidents they are allowed to open.
        $linked = $this->tickets->list($ctx, [
            'assetId' => $asset->id,
            'limit' => 50,
            'offset' => 0,
            'sort' => 'updatedAt',
            'order' => 'desc',
        ]);
        $data['linkedIncidents'] = $linked['rows'];
        $data['linkedTotal'] = $linked['total'];
        return Response::json(['data' => $data]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $asset = $this->assets->create($ctx, $request->json());
        return Response::json(['data' => $this->transformer->toApi($asset, $ctx, $this->refs($ctx))], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $asset = $this->assets->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($asset, $ctx, $this->refs($ctx))]);
    }

    public function decommission(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $asset = $this->assets->decommission($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($asset, $ctx, $this->refs($ctx))]);
    }

    public function reactivate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $asset = $this->assets->reactivate($ctx, (string) $params['id']);
        return Response::json(['data' => $this->transformer->toApi($asset, $ctx, $this->refs($ctx))]);
    }

    /**
     * @return array{
     *   usersById:array<string,UserDTO>,
     *   groupsById:array<string,GroupDTO>,
     *   linkStats:array<string,array{total:int,open:int}>
     * }
     */
    private function refs(AuthContextDTO $ctx): array
    {
        $usersById = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $usersById[$user->id] = $user;
        }
        $groupsById = [];
        foreach ($this->groups->forTenant($ctx->tenant->id) as $group) {
            $groupsById[$group->id] = $group;
        }
        return [
            'usersById' => $usersById,
            'groupsById' => $groupsById,
            'linkStats' => $this->assets->stats($ctx),
        ];
    }
}
