<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request; use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService; use TinyTickets\Services\SlaLevelService;
final class SlaLevelController
{
    public function __construct(private readonly SlaLevelService $levels, private readonly AuthService $auth) {}
    public function index(Request $request): Response { $ctx=$this->auth->requireContext(); return Response::json(['data'=>['levels'=>$this->levels->listFor($ctx)]]); }
    public function update(Request $request,array $params): Response { $ctx=$this->auth->requireContext(); return Response::json(['data'=>$this->levels->update($ctx,(string)$params['id'],$request->json())->toArray()]); }
}
