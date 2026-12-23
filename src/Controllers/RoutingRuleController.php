<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthorizationService;
use TinyTickets\Services\CorePolicies;
use TinyTickets\Services\RoutingRuleService;
use TinyTickets\Transformers\RoutingRuleTransformer;

final class RoutingRuleController
{
    public function __construct(
        private readonly RoutingRuleService $rules,
        private readonly GroupRepositoryInterface $groups,
        private readonly RoutingRuleTransformer $transformer,
        private readonly AuthService $auth,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->requireManager();
        $groups = $this->groupsById($ctx->tenant->id);
        $rows = array_map(
            fn ($rule): array => $this->transformer->toApi($rule, $groups),
            $this->rules->list($ctx)
        );
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->requireManager();
        $rule = $this->rules->create($ctx, $request->json());
        return Response::json(['data' => $this->transformer->toApi($rule, $this->groupsById($ctx->tenant->id))], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->requireManager();
        $rule = $this->rules->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($rule, $this->groupsById($ctx->tenant->id))]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->requireManager();
        $this->rules->delete($ctx, (string) $params['id']);
        return Response::json(['data' => ['deleted' => true, 'id' => (string) $params['id']]]);
    }

    public function test(Request $request): Response
    {
        $ctx = $this->requireManager();
        return Response::json(['data' => $this->rules->test($ctx, $request->json())]);
    }

    private function requireManager(): AuthContextDTO
    {
        $ctx = $this->auth->requireContext();
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'data_admin_resource', 'manage', CorePolicies::dataAdminResourceObject($ctx->tenant->id, [
                'id' => 'routing_rules', 'managePermissions' => ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'],
            ]))
            : $ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage routing rules.');
        }
        return $ctx;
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
