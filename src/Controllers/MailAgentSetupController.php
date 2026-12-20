<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\MailAgentSetupService;

final class MailAgentSetupController
{
    public function __construct(
        private readonly MailAgentSetupService $setup,
        private readonly AuthService $auth,
    ) {
    }

    public function show(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $profile = (string) ($request->queryString('profile', 'core') ?? 'core');
        return Response::json(['data' => $this->setup->setup($ctx, $profile)]);
    }
}
