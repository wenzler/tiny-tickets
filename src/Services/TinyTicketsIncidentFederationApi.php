<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * Scoped Tiny Tickets provider operations for remote installations (e.g. a
 * Scope Crepe install linking central incidents). Intentionally narrower than
 * /api/tickets: returns minimal, non-PII incident projections, supports
 * lookup/search/read/references/link/unlink, and requires an explicit trusted
 * peer binding for actorless callers.
 */
final class TinyTicketsIncidentFederationApi
{
    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly TicketService $ticketService,
        private readonly AppGrantService $grants,
        private readonly ExternalReferenceService $references,
        private readonly AuthorizationService $authorization,
        private readonly ItsmConfig $itsm,
    ) {
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function search(AuthContextDTO $ctx, string $callingApp, array $params = []): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:read'], 'incidents.search');
        $this->requirePeerIfActorless($ctx);
        $limit = max(1, min(100, (int) ($params['limit'] ?? 25)));
        $offset = max(0, (int) ($params['offset'] ?? 0));
        $search = trim((string) ($params['search'] ?? $params['q'] ?? $params['reference'] ?? ''));
        if (mb_strlen($search) > 200) {
            throw HttpException::validation(['search' => 'Search text must be 200 characters or fewer.']);
        }
        $status = trim((string) ($params['status'] ?? ''));
        if ($status !== '' && !$this->itsm->isKnownStatus($status)) {
            throw HttpException::validation(['status' => 'Select a valid incident status.']);
        }
        $priority = trim((string) ($params['priority'] ?? ''));
        if ($priority !== '' && !in_array($priority, $this->itsm->priorityIds(), true)) {
            throw HttpException::validation(['priority' => 'Select a valid incident priority.']);
        }
        $cleanParams = [
            'search' => $search,
            'status' => $status,
            'priority' => $priority,
            'limit' => $limit,
            'offset' => $offset,
        ];
        $items = [];
        if ($ctx->isActorless()) {
            $filter = new TicketFilterDTO(
                tenantId: $ctx->tenant->id,
                scope: 'all',
                status: $status !== '' ? $status : null,
                priority: $priority !== '' ? $priority : null,
                search: $search !== '' ? $search : null,
                sort: 'updatedAt',
                order: 'desc',
            );
            $result = $this->tickets->search($filter, $offset, $limit);
            foreach ($result->items as $ticket) {
                $items[] = $this->projection($ticket, false);
            }
            $total = $result->total;
        } else {
            $listed = $this->ticketService->list($ctx, $cleanParams);
            $rows = is_array($listed['rows'] ?? null) ? $listed['rows'] : [];
            foreach ($rows as $row) {
                if (!is_array($row) || !is_string($row['id'] ?? null)) {
                    continue;
                }
                $ticket = $this->tickets->find($ctx->tenant->id, $row['id']);
                if ($ticket !== null) {
                    $items[] = $this->projection($ticket, false);
                }
            }
            $total = (int) ($listed['total'] ?? count($items));
        }
        return [
            'items' => $items,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'apiVersion' => 'v1',
        ];
    }

    /** @return array<string,mixed> */
    public function read(AuthContextDTO $ctx, string $callingApp, string $idOrReference): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:read'], 'incidents.read');
        $this->requirePeerIfActorless($ctx);
        $ticket = $this->findAccessible($ctx, $idOrReference);
        return $this->projection($ticket, true);
    }

    /** @return array<string,mixed> */
    public function references(AuthContextDTO $ctx, string $callingApp, string $idOrReference, ?string $peerId = null): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:read'], 'incidents.references');
        $this->requirePeerIfActorless($ctx);
        $ticket = $this->findAccessible($ctx, $idOrReference);
        $installFilter = $ctx->isActorless() ? $ctx->peerInstallId : null;
        $items = $this->references->forOwner($ctx->tenant->id, 'incident', $ticket->id, $installFilter);
        return ['incident' => $this->projection($ticket, false), 'items' => $items, 'total' => count($items)];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function link(AuthContextDTO $ctx, string $callingApp, array $params): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:link'], 'incidents.link');
        $this->requirePeerIfActorless($ctx);
        $id = trim((string) ($params['incidentId'] ?? $params['ticketId'] ?? $params['id'] ?? ''));
        if ($id === '') {
            throw HttpException::validation(['incidentId' => 'Select an incident to link.']);
        }
        $ticket = $this->findAccessible($ctx, $id);
        $expected = $params['expectedVersion'] ?? $params['_ifMatch'] ?? null;
        if ($expected !== null && $expected !== '') {
            $normalised = trim((string) $expected);
            $normalised = trim($normalised, '"');
            if (str_starts_with($normalised, 'W/')) {
                $normalised = trim(substr($normalised, 2), '"');
            }
            if (ctype_digit($normalised) && (int) $normalised !== $ticket->version) {
                throw new HttpException(412, 'provider_version_conflict', 'The incident changed since the supplied version.', [
                    'incidentId' => $ticket->id,
                    'expectedVersion' => (int) $normalised,
                    'currentVersion' => $ticket->version,
                ]);
            }
        }
        if ($ticket->archived) {
            throw new HttpException(409, 'record_archived', 'Archived incidents are read-only.');
        }
        $remote = [
            'installId' => $params['installId'] ?? $ctx->peerInstallId ?? '',
            'remoteTenant' => $params['remoteTenant'] ?? $params['remoteTenantSlug'] ?? $params['remoteTenantId'] ?? '',
            'remoteTenantId' => $params['remoteTenantId'] ?? null,
            'objectType' => $params['objectType'] ?? '',
            'objectId' => $params['objectId'] ?? '',
            'url' => $params['url'] ?? null,
            'label' => $params['label'] ?? null,
            'projection' => $params['projection'] ?? [],
        ];
        $idempotencyKey = isset($params['_idempotencyKey']) && is_string($params['_idempotencyKey'])
            ? $params['_idempotencyKey']
            : (is_string($params['idempotencyKey'] ?? null) ? $params['idempotencyKey'] : null);
        $result = $this->references->linkFromProvider($ctx, 'incident', $ticket->id, $remote, $idempotencyKey, $ctx->peerId);
        return [
            'reference' => $result['reference'],
            'incident' => $this->projection($ticket, false),
            'created' => $result['created'],
            'idempotent' => $result['idempotent'],
        ];
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function unlink(AuthContextDTO $ctx, string $callingApp, array $params): array
    {
        $this->authorize($ctx, $callingApp, ['incidents:link'], 'incidents.unlink');
        $this->requirePeerIfActorless($ctx);
        $id = trim((string) ($params['incidentId'] ?? $params['ticketId'] ?? $params['id'] ?? ''));
        if ($id === '') {
            throw HttpException::validation(['incidentId' => 'Select an incident to unlink.']);
        }
        $ticket = $this->findAccessible($ctx, $id);
        if ($ticket->archived) {
            throw new HttpException(409, 'record_archived', 'Archived incidents are read-only.');
        }
        $input = [
            'referenceId' => $params['referenceId'] ?? '',
            'installId' => $params['installId'] ?? $ctx->peerInstallId ?? '',
            'remoteTenant' => $params['remoteTenant'] ?? $params['remoteTenantSlug'] ?? '',
            'objectType' => $params['objectType'] ?? '',
            'objectId' => $params['objectId'] ?? '',
        ];
        $result = $this->references->unlinkFromProvider($ctx, 'incident', $ticket->id, $input, $ctx->peerId);
        return [
            'incident' => $this->projection($ticket, false),
            'unlinked' => $result['unlinked'],
            'alreadyUnlinked' => $result['alreadyUnlinked'],
            'reference' => $result['reference'],
        ];
    }

    /** @return array<string,mixed> */
    private function projection(TicketDTO $ticket, bool $detail): array
    {
        $row = [
            'id' => $ticket->id,
            'number' => $ticket->number,
            'title' => $ticket->title,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'category' => $ticket->category,
            'majorIncident' => $ticket->majorIncident,
            'archived' => $ticket->archived,
            'createdAt' => $ticket->createdAt,
            'updatedAt' => $ticket->updatedAt,
            'resolvedAt' => $ticket->resolvedAt,
            'closedAt' => $ticket->closedAt,
        ];
        if ($detail) {
            $row['description'] = mb_substr($ticket->description, 0, 4000);
            $row['version'] = $ticket->version;
        }
        return $row;
    }

    private function findAccessible(AuthContextDTO $ctx, string $idOrReference): TicketDTO
    {
        $idOrReference = trim($idOrReference);
        if ($idOrReference === '') {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        $ticket = $this->tickets->find($ctx->tenant->id, $idOrReference);
        if ($ticket === null) {
            $result = $this->tickets->search(new TicketFilterDTO(
                tenantId: $ctx->tenant->id,
                scope: 'all',
                search: $idOrReference,
                archiveScope: 'include',
                exactLookup: true,
            ), 0, 1);
            $ticket = $result->items[0] ?? null;
        }
        if ($ticket === null) {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        if (!$ctx->isActorless()) {
            if (!$this->authorization->can($ctx, 'incident', 'read', IncidentPolicies::ticketObject($ticket))) {
                throw HttpException::notFound('Incident not found.', 'ticket_not_found');
            }
        }
        return $ticket;
    }

    /** @param string[] $scopes */
    private function authorize(AuthContextDTO $ctx, string $callingApp, array $scopes, string $action): void
    {
        $this->grants->authorize($ctx, $callingApp, AppGrantService::PROVIDER_TINY_TICKETS, $scopes, $action);
    }

    private function requirePeerIfActorless(AuthContextDTO $ctx): void
    {
        if ($ctx->isActorless() && ($ctx->peerId === null || $ctx->peerId === '' || $ctx->peerInstallId === null || $ctx->peerInstallId === '')) {
            throw HttpException::forbidden('Install-to-install incident operations require a trusted peer credential.', 'peer_trust_required');
        }
    }
}
