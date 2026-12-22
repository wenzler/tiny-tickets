<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DataListService;
final class DataListController
{
    public function __construct(private readonly DataListService $lists, private readonly AuthService $auth) {}
    public function index(Request $request): Response
    {
        $ctx=$this->auth->requireContext();
        $keys=$this->lists->listKeys($ctx->tenant->id);
        $listKey=$request->queryString('listKey',$keys[0]??'asset_locations')??'';
        if (!in_array($listKey,$keys,true)) $listKey=$keys[0]??'';
        return Response::json(['data'=>[
            'listKeys'=>array_values($this->lists->descriptors($ctx)),
            'listKey'=>$listKey,
            'entries'=>$listKey!==''?$this->lists->listFor($ctx,$listKey,true):[],
        ]]);
    }
    public function create(Request $request): Response
    {
        $ctx=$this->auth->requireContext();
        return Response::json(['data'=>$this->lists->create($ctx,$request->json())->toPublicArray()],201);
    }
    public function update(Request $request,array $params): Response
    {
        $ctx=$this->auth->requireContext();
        return Response::json(['data'=>$this->lists->update($ctx,(string)$params['listKey'],(string)$params['id'],$request->json())->toPublicArray()]);
    }
    public function deactivate(Request $request,array $params): Response
    {
        $ctx=$this->auth->requireContext();
        return Response::json(['data'=>$this->lists->deactivate($ctx,(string)$params['listKey'],(string)$params['id'])->toPublicArray()]);
    }
}
