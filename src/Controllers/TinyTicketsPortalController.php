<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;

/**
 * Compatibility wrapper for the legacy Tiny Tickets portal paths. Each method
 * delegates to the generic ProviderOperationController alias dispatcher so
 * payloads, statuses and error codes remain identical to /api/apps/....
 */
final class TinyTicketsPortalController
{
    public function __construct(private readonly ProviderOperationController $operations)
    {
    }

    public function overview(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'overview');
    }

    public function categories(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'catalogue.categories');
    }

    public function ciReferences(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'cmdb.reference');
    }

    public function catalogue(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'catalogue.list');
    }

    public function catalogueShow(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'catalogue.show', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function requests(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'request.list');
    }

    public function createRequest(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'request.create');
    }

    public function showRequest(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'request.show', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function actionRequest(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'request.action', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function messageRequest(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'request.message', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function incidents(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'incident.list');
    }

    public function showIncident(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'incident.show', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function replyIncident(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'incident.reply', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function feedback(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'feedback.list');
    }

    public function approvals(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'approval.inbox');
    }

    public function decideApproval(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'approval.decide', ['id' => (string) ($params['id'] ?? '')]);
    }

    public function help(Request $request): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'help.list');
    }

    public function helpShow(Request $request, array $params): Response
    {
        return $this->operations->dispatchAlias($request, 'tiny_tickets', 'help.show', ['id' => (string) ($params['id'] ?? '')]);
    }
}
