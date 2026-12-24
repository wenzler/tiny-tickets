<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ScimService;

/** SCIM 2.0 provisioning API for tenant users and groups. */
final class ScimController
{
    public function __construct(
        private readonly ScimService $scim,
        private readonly AuthService $auth,
    ) {
    }

    private function scimResponse(mixed $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/scim+json; charset=utf-8'], $data);
    }

    private function run(callable $fn): Response
    {
        try {
            $ctx = $this->auth->requireContext();
            $result = $fn($ctx);
            if ($result instanceof Response) {
                return $result;
            }
            if (is_array($result) && isset($result['scimBody'])) {
                return $this->scimResponse($result['scimBody'], (int) ($result['status'] ?? 200));
            }
            return $this->scimResponse($result, 200);
        } catch (HttpException $e) {
            return $this->scimResponse([
                'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
                'detail' => $e->getMessage(),
                'status' => (string) $e->status,
            ], $e->status);
        } catch (\Throwable $e) {
            error_log('[tiny-tickets] SCIM request failed: ' . $e->getMessage());
            return $this->scimResponse([
                'schemas' => ['urn:ietf:params:scim:api:messages:2.0:Error'],
                'detail' => 'An unexpected SCIM error occurred.',
                'status' => '500',
            ], 500);
        }
    }

    public function listUsers(Request $request): Response
    {
        return $this->run(fn ($ctx) => $this->scim->listUsers($ctx, $request->query));
    }

    public function createUser(Request $request): Response
    {
        return $this->run(function ($ctx) use ($request) {
            $result = $this->scim->createUser($ctx, $request->json());
            return ['scimBody' => $result['resource'], 'status' => $result['created'] ? 201 : 200];
        });
    }

    public function getUser(Request $request, array $params): Response
    {
        return $this->run(fn ($ctx) => $this->scim->getUser($ctx, (string) ($params['id'] ?? '')));
    }

    public function replaceUser(Request $request, array $params): Response
    {
        return $this->run(fn ($ctx) => $this->scim->replaceUser($ctx, (string) ($params['id'] ?? ''), $request->json()));
    }

    public function patchUser(Request $request, array $params): Response
    {
        return $this->run(fn ($ctx) => $this->scim->patchUser($ctx, (string) ($params['id'] ?? ''), $request->json()));
    }

    public function deleteUser(Request $request, array $params): Response
    {
        return $this->run(function ($ctx) use ($params) {
            $this->scim->deleteUser($ctx, (string) ($params['id'] ?? ''));
            return Response::noContent();
        });
    }

    public function listGroups(Request $request): Response
    {
        return $this->run(fn ($ctx) => $this->scim->listGroups($ctx, $request->query));
    }

    public function createGroup(Request $request): Response
    {
        return $this->run(function ($ctx) use ($request) {
            $result = $this->scim->createGroup($ctx, $request->json());
            return ['scimBody' => $result['resource'], 'status' => $result['created'] ? 201 : 200];
        });
    }

    public function getGroup(Request $request, array $params): Response
    {
        return $this->run(fn ($ctx) => $this->scim->getGroup($ctx, (string) ($params['id'] ?? '')));
    }

    public function replaceGroup(Request $request, array $params): Response
    {
        return $this->run(fn ($ctx) => $this->scim->replaceGroup($ctx, (string) ($params['id'] ?? ''), $request->json()));
    }

    public function patchGroup(Request $request, array $params): Response
    {
        return $this->run(fn ($ctx) => $this->scim->patchGroup($ctx, (string) ($params['id'] ?? ''), $request->json()));
    }

    public function deleteGroup(Request $request, array $params): Response
    {
        return $this->run(function ($ctx) use ($params) {
            $this->scim->deleteGroup($ctx, (string) ($params['id'] ?? ''));
            return Response::noContent();
        });
    }
}
