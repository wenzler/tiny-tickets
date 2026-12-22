<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DataAdminRegistry;

/** Shared core Data administration catalogue endpoint. */
final class DataAdminController
{
    public function __construct(private readonly DataAdminRegistry $registry, private readonly AuthService $auth)
    {
    }

    public function catalog(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if (!$this->registry->canViewCatalog($ctx)) {
            throw HttpException::forbidden('You do not have permission to view data administration resources.');
        }
        return Response::json(['data' => $this->registry->catalogForContext($ctx)]);
    }
}
