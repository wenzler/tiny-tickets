<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\I18nCatalogService;

final class I18nController
{
    public function __construct(
        private readonly I18nCatalogService $catalogs,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json(['data' => $this->catalogs->overview($this->auth->requireContext())]);
    }

    public function update(Request $request, array $params = []): Response
    {
        return Response::json(['data' => $this->catalogs->update(
            $this->auth->requireContext(),
            (string) ($params['locale'] ?? $request->json()['locale'] ?? ''),
            $request->json()
        )]);
    }
}
