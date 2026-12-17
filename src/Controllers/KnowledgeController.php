<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request; use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService; use TinyTickets\Services\KnowledgeService;
final class KnowledgeController
{
    public function __construct(private readonly KnowledgeService $articles, private readonly AuthService $auth) {}
    public function index(Request $r): Response { $c=$this->auth->requireContext(); return Response::json(['data'=>$this->articles->overview($c,['search'=>$r->queryString('search','')??'','status'=>$r->queryString('status','')??'','category'=>$r->queryString('category','')??'','mine'=>$r->queryString('mine','')??''])]); }
    public function show(Request $r,array $p): Response { $c=$this->auth->requireContext(); return Response::json(['data'=>$this->articles->show($c,(string)$p['id'])]); }
    public function create(Request $r): Response { $c=$this->auth->requireContext(); $a=$this->articles->create($c,$r->json()); return Response::json(['data'=>$this->articles->show($c,$a->id)],201); }
    public function update(Request $r,array $p): Response { $c=$this->auth->requireContext(); $a=$this->articles->update($c,(string)$p['id'],$r->json()); return Response::json(['data'=>$this->articles->show($c,$a->id)]); }
    public function action(Request $r,array $p): Response { $c=$this->auth->requireContext(); $a=$this->articles->action($c,(string)$p['id'],$r->json()); return Response::json(['data'=>$this->articles->show($c,$a->id)]); }
}
