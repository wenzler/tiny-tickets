<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\ApiTokenDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\UserService;
use TinyTickets\Transformers\UserTransformer;

final class UserController
{
    public function __construct(
        private readonly UserService $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly UserTransformer $transformer,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $rows = [];
        $groups = $this->groupsById($ctx->tenant->id);
        foreach ($this->users->list($ctx) as $user) {
            $rows[] = $this->transformer->toApi($user, $groups);
        }
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->create($ctx, $request->json());
        return Response::json(['data' => $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id))], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id))]);
    }

    public function deactivate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->deactivate($ctx, (string) $params['id']);
        return Response::json(['data' => $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id))]);
    }


    public function lookup(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $query = $request->queryString('search', '') ?? ($request->queryString('q', '') ?? '');
        $rows = $this->users->lookupContacts($ctx, $query);
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function contact(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->contact($ctx, (string) $params['id']);
        return Response::json(['data' => $this->transformer->toContact($user, $this->groupsById($ctx->tenant->id))]);
    }

    public function tokens(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tokens = $this->users->listApiTokens($ctx, (string) $params['id']);
        $rows = array_map(static fn (ApiTokenDTO $t): array => [
            'id' => $t->id,
            'name' => $t->name,
            'type' => $t->type,
            'typeLabel' => ApiTokenDTO::typeLabel($t->type),
            'abilities' => $t->abilities,
            'createdAt' => $t->createdAt,
            'lastUsedAt' => $t->lastUsedAt,
        ], $tokens);
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function createToken(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $result = $this->users->createApiToken($ctx, (string) $params['id'], $request->json());
        $token = $result['apiToken'];
        return Response::json([
            'data' => [
                'token' => $result['token'],
                'apiToken' => [
                    'id' => $token->id,
                    'name' => $token->name,
                    'type' => $token->type,
                    'typeLabel' => ApiTokenDTO::typeLabel($token->type),
                    'abilities' => $token->abilities,
                    'createdAt' => $token->createdAt,
                    'lastUsedAt' => $token->lastUsedAt,
                ],
            ],
        ], 201);
    }

    public function revokeToken(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->revokeApiToken($ctx, (string) $params['id'], (string) $params['tokenId']);
        return Response::json(['data' => $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id))]);
    }

    /** @return array<string, GroupDTO> */
    private function groupsById(string $tenantId): array
    {
        $out = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $out[$group->id] = $group;
        }
        return $out;
    }
}
