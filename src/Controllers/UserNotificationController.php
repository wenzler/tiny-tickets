<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\UserNotificationService;

final class UserNotificationController
{
    public function __construct(
        private readonly UserNotificationService $notifications,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $limit = $request->queryInt('limit', UserNotificationService::DEFAULT_LIMIT, 1, UserNotificationService::MAX_LIMIT);
        return Response::json(['data' => $this->notifications->listFor($ctx, $limit)]);
    }

    public function markRead(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->notifications->markRead($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function markAllRead(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->notifications->markAllRead($ctx)]);
    }
}
