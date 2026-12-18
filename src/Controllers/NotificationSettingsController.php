<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\NotificationSettingsService;

final class NotificationSettingsController
{
    public function __construct(private readonly NotificationSettingsService $settings, private readonly AuthService $auth)
    {
    }

    public function show(Request $request): Response
    {
        return Response::json(['data' => $this->settings->overview($this->auth->requireContext())]);
    }

    public function update(Request $request): Response
    {
        return Response::json(['data' => $this->settings->save($this->auth->requireContext(), $request->json())]);
    }
}
