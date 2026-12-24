<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\ApiTokenDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthSecurityService;
use TinyTickets\Services\FieldAccessService;
use TinyTickets\Services\UserService;
use TinyTickets\Transformers\UserTransformer;

final class UserController
{
    public function __construct(
        private readonly UserService $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly UserTransformer $transformer,
        private readonly AuthService $auth,
        private readonly ?AuthSecurityService $security = null,
        private readonly ?FieldAccessService $fields = null,
    ) {
    }

    public function invite(Request $request, array $params): Response
    {
        if ($this->security === null) {
            throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Authentication security service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->security->inviteUser($ctx, (string) ($params['id'] ?? ''), $request->ip)]);
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $rows = [];
        $groups = $this->groupsById($ctx->tenant->id);
        foreach ($this->users->list($ctx) as $user) {
            $rows[] = $this->projectAuditFields($ctx, $this->transformer->toApi($user, $groups), $user->id);
        }
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->create($ctx, $request->json());
        return Response::json(['data' => $this->projectAuditFields($ctx, $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id)), $user->id)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->projectAuditFields($ctx, $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id)), $user->id)]);
    }

    public function deactivate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $user = $this->users->deactivate($ctx, (string) $params['id']);
        return Response::json(['data' => $this->projectAuditFields($ctx, $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id)), $user->id)]);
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
        return Response::json(['data' => $this->projectAuditFields($ctx, $this->transformer->toApi($user, $this->groupsById($ctx->tenant->id)), $user->id)]);
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function projectAuditFields(AuthContextDTO $ctx, array $row, string $userId): array
    {
        if ($this->fields === null) {
            return $row;
        }
        $self = $userId === $ctx->user->id;
        $row['fieldAccess'] = $this->fields->accessMap($ctx, $self);
        return $this->fields->redact($row, $ctx, 'auditMetadata', ['apiTokens', 'lastLoginAt', 'directoryGroupsSyncedAt', 'directoryGroupsSyncError'], $self);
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
