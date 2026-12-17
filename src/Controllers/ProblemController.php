<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request; use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService; use TinyTickets\Services\ProblemService;
final class ProblemController
{
    public function __construct(private readonly ProblemService $problems, private readonly AuthService $auth) {}
    public function index(Request $r): Response { $c=$this->auth->requireContext(); return Response::json(['data'=>$this->problems->overview($c,$r->query)]); }
    public function show(Request $r,array $p): Response { $c=$this->auth->requireContext(); return Response::json(['data'=>$this->problems->show($c,(string)$p['id'])]); }
    public function create(Request $r): Response { $c=$this->auth->requireContext(); $p=$this->problems->create($c,$r->json()); return Response::json(['data'=>$this->problems->show($c,$p->id)],201); }
    public function update(Request $r,array $p): Response { $c=$this->auth->requireContext(); $x=$this->problems->update($c,(string)$p['id'],$r->json()); return Response::json(['data'=>$this->problems->show($c,$x->id)]); }
    public function transition(Request $r,array $p): Response { $c=$this->auth->requireContext(); $x=$this->problems->transition($c,(string)$p['id'],$r->json()); return Response::json(['data'=>$this->problems->show($c,$x->id)]); }
}
