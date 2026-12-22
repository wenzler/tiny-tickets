<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\PirRepositoryInterface;
use TinyTickets\Contracts\ReleaseRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\PirDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/** Post-incident reviews and lessons-learned records. */
final class PirService
{
    private const STATUSES = ['draft', 'in_review', 'published', 'closed'];
    public function __construct(
        private readonly PirRepositoryInterface $repo,
        private readonly TicketRepositoryInterface $tickets,
        private readonly UserRepositoryInterface $users,
        private readonly ?ChangeRepositoryInterface $changes = null,
        private readonly ?ReleaseRepositoryInterface $releases = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $operation, ?PirDTO $pir = null): bool
    {
        if ($this->authorization === null) {
            return match ($operation) {
                'read' => $ctx->can('app:tiny_tickets:improvement.view') || $ctx->can('app:tiny_tickets:problems.viewAll') || $ctx->can('app:tiny_tickets:tickets.viewAll'),
                'create', 'update' => $ctx->can('app:tiny_tickets:improvement.manage') || $ctx->can('app:tiny_tickets:problems.manage') || $ctx->can('app:tiny_tickets:tickets.viewAll'),
                default => false,
            };
        }
        return $this->authorization->can($ctx, 'pir', $operation, $pir !== null ? ImprovementPolicies::pirObject($pir) : null);
    }

    private function pirAccess(AuthContextDTO $ctx, PirDTO $pir): array
    {
        if ($this->authorization !== null) {
            return $this->authorization->accessMap($ctx, 'pir', ImprovementPolicies::pirObject($pir), ImprovementPolicies::PIR_ACCESS_OPERATIONS);
        }
        $access = [];
        foreach (ImprovementPolicies::PIR_ACCESS_OPERATIONS as $operation) {
            $access[$operation] = $this->allows($ctx, $operation, $pir);
        }
        return $access;
    }

    /** @return array<int, array<string, mixed>> */
    public function listApi(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $users = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $users[$user->id] = $user->name;
        }
        return array_map(fn (PirDTO $p): array => $this->toApi($p, $users, $ctx), $this->repo->forTenant($ctx->tenant->id));
    }

    public function showApi(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $pir = $this->findOrFail($ctx, $id);
        $users = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $users[$user->id] = $user->name;
        }
        return $this->toApi($pir, $users, $ctx);
    }

    public function create(AuthContextDTO $ctx, array $input): PirDTO
    {
        $this->requireManage($ctx, 'create');
        $now = Dates::now();
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $ticket = null;
        if ($clean['ticketId'] !== null) {
            $ticket = $this->tickets->find($ctx->tenant->id, $clean['ticketId']);
            if ($ticket === null) {
                throw HttpException::validation(['ticketId' => 'Select an incident in this tenant.']);
            }
            if (!in_array($ticket->status, ['resolved', 'closed'], true)) {
                throw HttpException::validation(['ticketId' => 'A PIR can only be linked to a resolved or closed incident.']);
            }
            if ($this->repo->findForTicket($ctx->tenant->id, $ticket->id) !== null) {
                throw HttpException::conflict('A PIR already exists for this incident.', 'pir_exists');
            }
        }
        $pir = new PirDTO(
            id: Ids::new('pir'),
            tenantId: $ctx->tenant->id,
            ticketId: $ticket?->id,
            ticketNumber: $ticket?->number ?? '',
            title: $clean['title'] !== '' ? $clean['title'] : ($ticket !== null ? mb_substr('Post-incident review - ' . $ticket->title, 0, 160) : ''),
            status: $clean['status'],
            summary: $clean['summary'],
            timelineNotes: $clean['timelineNotes'],
            rootCause: $clean['rootCause'],
            whatWentWell: $clean['whatWentWell'],
            whatWentPoorly: $clean['whatWentPoorly'],
            lessonsLearned: $clean['lessonsLearned'],
            facilitatorId: $clean['facilitatorId'],
            publishedAt: $clean['status'] === 'published' ? $now : null,
            createdById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
            releaseId: $clean['releaseId'],
            changeId: $clean['changeId'],
        );
        $this->repo->save($pir);
        return $pir;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): PirDTO
    {
        $this->requireManage($ctx, 'update');
        $existing = $this->findOrFail($ctx, $id);
        $raw = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validate($ctx, $raw, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $status = $clean['status'];
        $pir = new PirDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            ticketId: $existing->ticketId,
            ticketNumber: $existing->ticketNumber,
            title: $clean['title'],
            status: $status,
            summary: $clean['summary'],
            timelineNotes: $clean['timelineNotes'],
            rootCause: $clean['rootCause'],
            whatWentWell: $clean['whatWentWell'],
            whatWentPoorly: $clean['whatWentPoorly'],
            lessonsLearned: $clean['lessonsLearned'],
            facilitatorId: $clean['facilitatorId'],
            publishedAt: $status === 'published' ? ($existing->publishedAt ?? $now) : $existing->publishedAt,
            createdById: $existing->createdById,
            createdAt: $existing->createdAt,
            updatedAt: $now,
            releaseId: $clean['releaseId'],
            changeId: $clean['changeId'],
        );
        $this->repo->save($pir);
        return $pir;
    }

    public function findForTicket(string $tenantId, string $ticketId): ?PirDTO
    {
        return $this->repo->findForTicket($tenantId, $ticketId);
    }

    /** Create a draft PIR automatically for a resolved/closed major incident. */
    public function ensureDraftForTicket(TicketDTO $ticket, AuthContextDTO $ctx): ?PirDTO
    {
        if (!$ticket->majorIncident || !in_array($ticket->status, ['resolved', 'closed'], true)) {
            return null;
        }
        $existing = $this->repo->findForTicket($ticket->tenantId, $ticket->id);
        if ($existing !== null) {
            return $existing;
        }
        $now = Dates::now();
        $pir = new PirDTO(
            id: Ids::new('pir'),
            tenantId: $ticket->tenantId,
            ticketId: $ticket->id,
            ticketNumber: $ticket->number,
            title: mb_substr('Post-incident review - ' . $ticket->title, 0, 160),
            status: 'draft',
            summary: '',
            timelineNotes: '',
            rootCause: '',
            whatWentWell: '',
            whatWentPoorly: '',
            lessonsLearned: '',
            facilitatorId: null,
            publishedAt: null,
            createdById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->save($pir);
        return $pir;
    }

    /** @param array<string,string> $users */
    public function toApi(PirDTO $pir, array $users = [], ?AuthContextDTO $ctx = null): array
    {
        $data = $pir->toArray();
        $data['facilitatorName'] = $pir->facilitatorId !== null ? ($users[$pir->facilitatorId] ?? null) : null;
        $data['createdByName'] = $users[$pir->createdById] ?? null;
        if ($ctx !== null) {
            $data['access'] = $this->pirAccess($ctx, $pir);
        }
        return $data;
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'read')) {
            throw HttpException::forbidden('You do not have permission to view post-incident reviews.');
        }
    }

    private function requireManage(AuthContextDTO $ctx, string $operation = 'update'): void
    {
        if (!$this->allows($ctx, $operation)) {
            throw HttpException::forbidden('You do not have permission to manage post-incident reviews.');
        }
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): PirDTO
    {
        $pir = $this->repo->find($ctx->tenant->id, $id);
        if ($pir === null) {
            throw HttpException::notFound('Post-incident review not found.', 'pir_not_found');
        }
        return $pir;
    }

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?PirDTO $existing, ?array &$errors): array
    {
        $errors = [];
        $title = Input::str($input, 'title', '') ?? '';
        if (mb_strlen($title) > 0 && (mb_strlen($title) < 5 || mb_strlen($title) > 160)) {
            $errors['title'] = 'Title must be between 5 and 160 characters.';
        }
        if ($title === '' && ($existing !== null || Input::str($input, 'ticketId', '') === '')) {
            $errors['title'] = 'Enter a PIR title.';
        }
        $status = Input::str($input, 'status', $existing?->status ?? 'draft') ?? 'draft';
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'Select a valid PIR status.';
        }
        $fields = ['summary' => 5000, 'timelineNotes' => 10000, 'rootCause' => 5000, 'whatWentWell' => 5000, 'whatWentPoorly' => 5000, 'lessonsLearned' => 5000];
        $clean = ['title' => trim($title), 'status' => $status, 'ticketId' => $existing?->ticketId ?? null];
        foreach ($fields as $key => $max) {
            $value = Input::str($input, $key, $existing !== null ? $existing->{$key} : '') ?? '';
            if (mb_strlen($value) > $max) {
                $errors[$key] = ucfirst($key) . " must be {$max} characters or fewer.";
            }
            $clean[$key] = $value;
        }
        $ticketIdRaw = Input::str($input, 'ticketId', '') ?? '';
        if ($existing === null) {
            $clean['ticketId'] = $ticketIdRaw !== '' ? $ticketIdRaw : null;
        }
        $facilitatorId = Input::str($input, 'facilitatorId', '') ?? '';
        if ($facilitatorId !== '') {
            $facilitator = $this->users->findById($facilitatorId);
            if ($facilitator === null || $facilitator->tenantId !== $ctx->tenant->id) {
                $errors['facilitatorId'] = 'Select a facilitator from this tenant.';
            }
        }
        $clean['facilitatorId'] = $facilitatorId !== '' ? $facilitatorId : null;
        $releaseId = Input::str($input, 'releaseId', $existing?->releaseId ?? '') ?? '';
        if ($releaseId !== '' && $this->releases !== null && $this->releases->find($ctx->tenant->id, $releaseId) === null) {
            $errors['releaseId'] = 'Select a release in this tenant.';
        }
        $changeId = Input::str($input, 'changeId', $existing?->changeId ?? '') ?? '';
        if ($changeId !== '' && $this->changes !== null && $this->changes->find($ctx->tenant->id, $changeId) === null) {
            $errors['changeId'] = 'Select a change in this tenant.';
        }
        $clean['releaseId'] = $releaseId !== '' ? $releaseId : null;
        $clean['changeId'] = $changeId !== '' ? $changeId : null;
        return $clean;
    }
}
