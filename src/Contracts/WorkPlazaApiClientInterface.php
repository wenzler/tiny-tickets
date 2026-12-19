<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Consumer-facing API contract Work Plaza uses for its backend operations.
 *
 * The in-shell deployment wires LocalWorkPlazaApiClient (in-process adapter to
 * the Tiny Tickets portal API boundary). A standalone Work Plaza deployment can
 * provide an HTTP adapter implementing this same interface and authenticate to
 * Tiny Tickets with its granted app credentials, without changing the Work
 * Plaza facade or frontend.
 */
interface WorkPlazaApiClientInterface
{
    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array;

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int} */
    public function catalogueList(AuthContextDTO $ctx, array $params = []): array;

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function categories(AuthContextDTO $ctx): array;

    /** @param array<string, mixed> $params @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int} */
    public function ciReferences(AuthContextDTO $ctx, array $params = []): array;

    /** @return array<string, mixed> */
    public function catalogueShow(AuthContextDTO $ctx, string $id): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function submitRequest(AuthContextDTO $ctx, array $input): array;

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function requestList(AuthContextDTO $ctx): array;

    /** @return array<string, mixed> */
    public function requestShow(AuthContextDTO $ctx, string $id): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestAction(AuthContextDTO $ctx, string $id, array $input): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function requestMessage(AuthContextDTO $ctx, string $id, array $input): array;

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function incidentList(AuthContextDTO $ctx): array;

    /** @return array<string, mixed> */
    public function incidentShow(AuthContextDTO $ctx, string $id): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function incidentReply(AuthContextDTO $ctx, string $id, array $input): array;

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function feedbackList(AuthContextDTO $ctx): array;

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function approvalInbox(AuthContextDTO $ctx): array;

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function decideApproval(AuthContextDTO $ctx, string $approvalId, array $input): array;

    /** @return array{items:array<int,array<string,mixed>>,counts:array<string,int>} */
    public function helpList(AuthContextDTO $ctx, array $params = []): array;

    /** @return array<string, mixed> */
    public function helpShow(AuthContextDTO $ctx, string $id): array;
}
