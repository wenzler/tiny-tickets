<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\WorkPlazaApiClientInterface;
use TinyTickets\Dto\AuthContextDTO;

/**
 * In-shell adapter for the standalone-ready Work Plaza API consumer contract.
 * It forwards to Tiny Tickets' portal API boundary as the `work_plaza` calling
 * app, where grant scopes and the acting user's permissions are enforced.
 */
final class LocalWorkPlazaApiClient implements WorkPlazaApiClientInterface
{
    public function __construct(
        private readonly TinyTicketsPortalApi $portalApi,
        private readonly string $callingApp = AppGrantService::APP_WORK_PLAZA,
    ) {
    }

    public function overview(AuthContextDTO $ctx): array
    {
        return $this->portalApi->overview($ctx, $this->callingApp);
    }

    public function catalogueList(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->portalApi->catalogueList($ctx, $this->callingApp, $params);
    }

    public function categories(AuthContextDTO $ctx): array
    {
        return $this->portalApi->categories($ctx, $this->callingApp);
    }

    public function ciReferences(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->portalApi->ciReferences($ctx, $this->callingApp, $params);
    }

    public function catalogueShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->portalApi->catalogueShow($ctx, $this->callingApp, $id);
    }

    public function submitRequest(AuthContextDTO $ctx, array $input): array
    {
        return $this->portalApi->submitRequest($ctx, $this->callingApp, $input);
    }

    public function requestList(AuthContextDTO $ctx): array
    {
        return $this->portalApi->requestList($ctx, $this->callingApp);
    }

    public function requestShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->portalApi->requestShow($ctx, $this->callingApp, $id);
    }

    public function requestAction(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->portalApi->requestAction($ctx, $this->callingApp, $id, $input);
    }

    public function requestMessage(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->portalApi->requestMessage($ctx, $this->callingApp, $id, $input);
    }

    public function incidentList(AuthContextDTO $ctx): array
    {
        return $this->portalApi->incidentList($ctx, $this->callingApp);
    }

    public function incidentShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->portalApi->incidentShow($ctx, $this->callingApp, $id);
    }

    public function incidentReply(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->portalApi->incidentReply($ctx, $this->callingApp, $id, $input);
    }

    public function feedbackList(AuthContextDTO $ctx): array
    {
        return $this->portalApi->feedbackList($ctx, $this->callingApp);
    }

    public function approvalInbox(AuthContextDTO $ctx): array
    {
        return $this->portalApi->approvalInbox($ctx, $this->callingApp);
    }

    public function decideApproval(AuthContextDTO $ctx, string $approvalId, array $input): array
    {
        return $this->portalApi->decideApproval($ctx, $this->callingApp, $approvalId, $input);
    }

    public function helpList(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->portalApi->helpList($ctx, $this->callingApp, $params);
    }

    public function helpShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->portalApi->helpShow($ctx, $this->callingApp, $id);
    }
}
