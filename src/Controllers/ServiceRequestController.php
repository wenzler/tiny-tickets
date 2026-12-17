<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request; use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService; use TinyTickets\Services\ServiceRequestService;
final class ServiceRequestController
{
    public function __construct(private readonly ServiceRequestService $requests, private readonly AuthService $auth) {}
    public function index(Request $r): Response { $c=$this->auth->requireContext(); return Response::json(['data'=>$this->requests->overview($c,$r->query)]); }
    public function show(Request $r,array $p): Response { $c=$this->auth->requireContext(); return Response::json(['data'=>$this->requests->show($c,(string)$p['id'])]); }
    public function create(Request $r): Response { $c=$this->auth->requireContext(); $x=$this->requests->create($c,$r->json()); return Response::json(['data'=>$this->requests->show($c,$x->id)],201); }
    public function action(Request $r,array $p): Response { $c=$this->auth->requireContext(); $x=$this->requests->action($c,(string)$p['id'],$r->json()); return Response::json(['data'=>$this->requests->show($c,$x->id)]); }
}
