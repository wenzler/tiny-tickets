<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request; use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService; use TinyTickets\Services\CategoryService;
final class CategoryController
{
    public function __construct(private readonly CategoryService $categories, private readonly AuthService $auth) {}
    public function index(Request $request): Response {
        $ctx=$this->auth->requireContext();
        $type=$request->queryString('objectType','incident')??'incident';
        return Response::json(['data'=>['objectTypes'=>$this->categories->objectTypes(),'objectType'=>$type,'categories'=>$this->categories->listFor($ctx,$type,true)]]);
    }
    public function create(Request $request): Response { $ctx=$this->auth->requireContext(); return Response::json(['data'=>$this->categories->create($ctx,$request->json())->toArray()],201); }
    public function update(Request $request,array $params): Response { $ctx=$this->auth->requireContext(); return Response::json(['data'=>$this->categories->update($ctx,(string)$params['id'],$request->json())->toArray()]); }
    public function deactivate(Request $request,array $params): Response { $ctx=$this->auth->requireContext(); return Response::json(['data'=>$this->categories->deactivate($ctx,(string)$params['id'])->toArray()]); }
}
