<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\PrivacyService;
use TinyTickets\Support\Input;

final class PrivacyController
{
    public function __construct(private readonly PrivacyService $privacy)
    {
    }

    public function unsubscribe(Request $request): Response
    {
        $token = Input::str($request->json(), 'token', '') ?? '';
        if ($token === '') {
            throw HttpException::validation(['token' => 'The unsubscribe token is missing.']);
        }
        return Response::json(['data' => $this->privacy->unsubscribe($token)]);
    }
}
