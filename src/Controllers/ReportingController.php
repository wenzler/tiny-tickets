<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ReportingService;

final class ReportingController
{
    public function __construct(
        private readonly ReportingService $reports,
        private readonly AuthService $auth,
    ) {
    }

    public function serviceOwner(Request $r): Response
    {
        $c = $this->auth->requireContext();
        $serviceId = $r->queryString('serviceId', '') ?? '';
        return Response::json(['data' => $this->reports->serviceOwnerReport($c, $serviceId !== '' ? $serviceId : null)]);
    }

    public function definitions(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->can('app:tiny_tickets:reports.view')) {
            throw HttpException::forbidden('Reports are restricted to manager roles with reports.view.');
        }
        return Response::json(['data' => $this->reports->reportDefinitions()]);
    }

    public function kpis(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        $params = is_array($r->query) ? $r->query : [];
        if (strtolower((string) ($params['format'] ?? '')) === 'csv') {
            return $this->csvResponse($this->reports->kpiCsv($ctx, $params));
        }
        return Response::json(['data' => $this->reports->kpiReport($ctx, $params)]);
    }

    public function export(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        $params = is_array($r->query) ? $r->query : [];
        $format = strtolower(trim((string) ($params['format'] ?? 'csv')));
        if (!in_array($format, ['csv', ''], true)) {
            throw HttpException::validation(['format' => 'Only CSV export is supported.']);
        }
        return $this->csvResponse($this->reports->kpiCsv($ctx, $params));
    }

    /** @param array{filename:string,content:string,contentType:string} $csv */
    private function csvResponse(array $csv): Response
    {
        return (new Response(200, [
            'Content-Type' => $csv['contentType'],
            'Content-Disposition' => 'attachment; filename="' . $csv['filename'] . '"',
            'Cache-Control' => 'no-store',
        ], $csv['content']));
    }
}
