<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\WorkPlazaApiClientInterface;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Work Plaza application facade.
 *
 * Work Plaza is an API consumer: this service has no Tiny Tickets repositories
 * or domain services injected. Every operation delegates to the injected
 * WorkPlazaApiClientInterface (in-shell local adapter today; an HTTP adapter
 * can replace it when Work Plaza runs as a standalone app). The provider side
 * enforces tenant-scoped app grants and the acting user's own permissions.
 */
final class WorkPlazaService
{
    public function __construct(private readonly WorkPlazaApiClientInterface $api)
    {
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        return $this->api->overview($ctx);
    }

    /** @return array<int, array<string, mixed>> */
    public function catalogueList(AuthContextDTO $ctx): array
    {
        return $this->api->catalogueList($ctx);
    }

    /** @return array<string, mixed> */
    public function catalogueShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->catalogueShow($ctx, $id);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function submitRequest(AuthContextDTO $ctx, array $input): array
    {
        return $this->api->submitRequest($ctx, $input);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function requestList(AuthContextDTO $ctx): array
    {
        return $this->api->requestList($ctx);
    }

    /** @return array<string, mixed> */
    public function requestShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->requestShow($ctx, $id);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestAction(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->api->requestAction($ctx, $id, $input);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestMessage(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->api->requestMessage($ctx, $id, $input);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function incidentList(AuthContextDTO $ctx): array
    {
        return $this->api->incidentList($ctx);
    }

    /** @return array<string, mixed> */
    public function incidentShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->incidentShow($ctx, $id);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function incidentReply(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->api->incidentReply($ctx, $id, $input);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function feedbackList(AuthContextDTO $ctx): array
    {
        return $this->api->feedbackList($ctx);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function approvalInbox(AuthContextDTO $ctx): array
    {
        return $this->api->approvalInbox($ctx);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function decideApproval(AuthContextDTO $ctx, string $approvalId, array $input): array
    {
        return $this->api->decideApproval($ctx, $approvalId, $input);
    }

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function helpList(AuthContextDTO $ctx, array $params = []): array
    {
        return $this->api->helpList($ctx, $params);
    }

    /** @return array<string, mixed> */
    public function helpShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->api->helpShow($ctx, $id);
    }
}
