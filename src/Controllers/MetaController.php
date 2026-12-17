<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Forms\FormRegistry;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SetupService;

/**
 * Serves the data-driven form templates discovered from config/forms/*.json.
 * Forms are per-type files owned by their module; dropping in a new JSON file
 * makes it available without modifying this controller. The setup form is
 * public until the installation is initialised; every other template requires
 * an authenticated session.
 */
final class MetaController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly SetupService $setup,
        private readonly FormRegistry $forms,
    ) {
    }

    public function form(Request $request, array $params): Response
    {
        $name = (string) ($params['name'] ?? '');
        if (!$this->forms->has($name)) {
            throw HttpException::notFound('Form template not found.', 'form_not_found');
        }
        if ($name === 'setup') {
            if ($this->setup->isInitialized()) {
                throw HttpException::notFound('Form template not found.', 'form_not_found');
            }
        } elseif ($this->auth->currentContext() === null) {
            throw HttpException::unauthorized();
        }

        return Response::json(['data' => $this->forms->get($name)]);
    }
}
