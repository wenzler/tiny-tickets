<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SetupService;

/**
 * Serves the data-driven form templates from config/forms/*.json.
 * The setup form is public until the installation is initialised; every
 * other template requires an authenticated session.
 */
final class MetaController
{
    private const FORMS = ['setup', 'ticket_create', 'ticket_update', 'comment', 'user', 'group', 'routing_rule', 'routing_test', 'tenant', 'asset', 'decommission_asset', 'change', 'change_reason', 'change_complete', 'mail_queue', 'directory', 'problem', 'service_request', 'knowledge', 'category', 'sla_level'];

    public function __construct(
        private readonly AuthService $auth,
        private readonly SetupService $setup,
        private readonly string $formsDir,
    ) {
    }

    public function form(Request $request, array $params): Response
    {
        $name = (string) ($params['name'] ?? '');
        if (!in_array($name, self::FORMS, true)) {
            throw HttpException::notFound('Form template not found.', 'form_not_found');
        }
        if ($name === 'setup') {
            if ($this->setup->isInitialized()) {
                throw HttpException::notFound('Form template not found.', 'form_not_found');
            }
        } elseif ($this->auth->currentContext() === null) {
            throw HttpException::unauthorized();
        }

        $path = rtrim($this->formsDir, '/') . '/' . $name . '.json';
        if (!is_file($path)) {
            throw HttpException::notFound('Form template not found.', 'form_not_found');
        }
        $template = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($template)) {
            throw new \RuntimeException('Form template is invalid: ' . $name);
        }
        return Response::json(['data' => $template]);
    }
}
