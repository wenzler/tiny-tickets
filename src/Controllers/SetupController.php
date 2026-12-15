<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Core\Session;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SetupService;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

final class SetupController
{
    public function __construct(
        private readonly SetupService $setup,
        private readonly AuthService $auth,
        private readonly Session $session,
        private readonly UserTransformer $users,
        private readonly TenantTransformer $tenants,
    ) {
    }

    public function status(Request $request): Response
    {
        return Response::json([
            'data' => [
                'initialized' => $this->setup->isInitialized(),
                'csrfToken' => $this->session->get('csrf_token'),
                'appName' => $this->setup->appName(),
                'timezones' => $this->setup->timezones(),
            ],
        ]);
    }

    public function complete(Request $request): Response
    {
        if ($this->setup->isInitialized()) {
            throw HttpException::conflict('This installation has already been set up.', 'already_initialized');
        }
        $result = $this->setup->complete($request->json());
        $ctx = $this->auth->establishSession($result['user'], $result['tenant']->id);
        return Response::json([
            'data' => [
                'initialized' => true,
                'user' => $this->users->toApi($ctx->user),
                'tenant' => $this->tenants->toApi($ctx->tenant, true),
            ],
        ], 201);
    }
}
