<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\FeedbackService;
use TinyTickets\Support\Input;

final class FeedbackController
{
    public function __construct(private readonly FeedbackService $feedback, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->feedback->staffOverview($ctx, $request->query)]);
    }

    public function show(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->feedback->publicView((string) $params['token'])]);
    }

    public function submit(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->feedback->submit((string) $params['token'], $request->json())]);
    }
}
