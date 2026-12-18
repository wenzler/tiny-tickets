<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;
use TinyTickets\Core\Request; use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService; use TinyTickets\Services\ReportingService;
final class ReportingController
{
    public function __construct(private readonly ReportingService $reports, private readonly AuthService $auth) {}
    public function serviceOwner(Request $r): Response { $c=$this->auth->requireContext(); $serviceId=$r->queryString('serviceId','') ?? ''; return Response::json(['data'=>$this->reports->serviceOwnerReport($c, $serviceId !== '' ? $serviceId : null)]); }
}
