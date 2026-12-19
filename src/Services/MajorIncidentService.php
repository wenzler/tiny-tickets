<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\MajorIncidentUpdateRepositoryInterface;
use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\MajorIncidentUpdateDTO;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\ProblemDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Html;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Major incident command surface: declaration, command roles, structured
 * stakeholder/internal updates, related-record links and PIR linkage.
 */
final class MajorIncidentService
{
    public const STATUSES = ['declared', 'monitoring', 'resolving', 'resolved'];
    private const STATUS_LABELS = [
        'declared' => 'Declared',
        'monitoring' => 'Monitoring',
        'resolving' => 'Resolving',
        'resolved' => 'Resolved',
    ];
    private const VISIBILITY_LABELS = [
        'public' => 'Public',
        'stakeholder' => 'Stakeholder',
        'internal' => 'Internal only',
    ];
    private const CHANNEL_LABELS = [
        'portal' => 'Self-service portal',
        'email' => 'Email',
        'phone' => 'Phone',
        'status_page' => 'Status page',
        'other' => 'Other',
    ];

    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly TicketService $ticketService,
        private readonly MajorIncidentUpdateRepositoryInterface $updates,
        private readonly UserRepositoryInterface $users,
        private readonly AssetRepositoryInterface $assets,
        private readonly ProblemRepositoryInterface $problems,
        private readonly ChangeRepositoryInterface $changes,
        private readonly ChangeCalendarWindowService $calendarWindows,
        private readonly NotificationService $notifications,
        private readonly ItsmConfig $config,
        private readonly ?PirService $pirs = null,
    ) {
    }

    /**
     * Command panel data for the incident detail page.
     *
     * @return array<string, mixed>
     */
    public function panel(AuthContextDTO $ctx, string $ticketId): array
    {
        $this->ticketService->show($ctx, $ticketId);
        $ticket = $this->findTicket($ctx, $ticketId);
        $staff = $this->isStaff($ctx);
        $canSeeInternal = $ctx->can('app:tiny_tickets:tickets.commentInternal');
        $canManage = $staff && $ctx->can('app:tiny_tickets:major_incidents.manage') && !$ticket->archived;
        $canPostUpdate = $staff && $this->canPostUpdate($ctx, $ticket);

        $updates = [];
        foreach ($this->updates->forTicket($ticket->tenantId, $ticket->id) as $update) {
            if ($update->visibility === 'internal' && !$canSeeInternal) {
                continue;
            }
            $updates[] = $this->transformUpdate($update);
        }

        $panel = [
            'ticketId' => $ticket->id,
            'reference' => $ticket->number,
            'title' => $ticket->title,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'majorIncident' => $ticket->majorIncident,
            'majorStatus' => $ticket->majorStatus,
            'majorStatusLabel' => $ticket->majorStatus !== null ? (self::STATUS_LABELS[$ticket->majorStatus] ?? ucfirst($ticket->majorStatus)) : null,
            'majorIncidentDeclaredAt' => $ticket->majorIncidentDeclaredAt,
            'majorIncidentDeclaredById' => $ticket->majorIncidentDeclaredById,
            'stakeholderSummary' => $ticket->stakeholderSummary,
            'nextUpdateDueAt' => $ticket->nextUpdateDueAt,
            'updates' => $updates,
            'permissions' => [
                'canManage' => $canManage,
                'canPostUpdate' => $canPostUpdate,
                'canPostInternal' => $canPostUpdate && $ctx->can('app:tiny_tickets:tickets.commentInternal'),
            ],
        ];

        if (!$staff) {
            return $panel + [
                'majorIncidentDeclaredByName' => null,
                'incidentCommanderId' => null,
                'incidentCommanderName' => null,
                'commsLeadId' => null,
                'commsLeadName' => null,
                'scribeId' => null,
                'scribeName' => null,
                'links' => ['problems' => [], 'knownErrors' => [], 'changes' => [], 'changeFreezes' => [], 'cis' => [], 'children' => []],
                'availableChildIncidents' => [],
                'pir' => null,
            ];
        }

        $users = [];
        foreach ($this->users->forTenant($ticket->tenantId) as $user) {
            $users[$user->id] = $user;
        }
        $nameOf = static fn (?string $id): ?string => $id !== null && isset($users[$id]) ? $users[$id]->name : null;

        $assetsMap = [];
        foreach ($this->assets->forTenant($ticket->tenantId) as $asset) {
            $assetsMap[$asset->id] = $asset;
        }

        $links = [
            'problems' => [],
            'knownErrors' => [],
            'changes' => [],
            'changeFreezes' => [],
            'cis' => [],
            'children' => [],
        ];

        if ($ctx->canAny(['app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:problems.manage', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.close'])) {
            foreach ($this->problems->forTenant($ticket->tenantId) as $problem) {
                if ($problem->archived || !in_array($ticket->id, $problem->incidentIds, true)) {
                    continue;
                }
                $links['problems'][] = $this->problemRow($problem);
                if ($problem->status === 'known_error') {
                    $links['knownErrors'][] = $this->problemRow($problem);
                }
            }
        }

        if ($ctx->canAny(['app:tiny_tickets:changes.viewBasic', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'])) {
            foreach ($this->changes->forTenant($ticket->tenantId) as $change) {
                if ($change->archived || array_intersect($ticket->assetIds, $change->assetIds) === []) {
                    continue;
                }
                $freezes = in_array($change->status, ['draft', 'submitted', 'approved', 'in_progress'], true)
                    ? $this->calendarWindows->freezeConflicts($change, $assetsMap)
                    : [];
                $links['changes'][] = [
                    'id' => $change->id,
                    'reference' => $change->reference,
                    'title' => $change->title,
                    'status' => $change->status,
                    'statusLabel' => $this->config->changeStatusLabel($change->status),
                    'type' => $change->type,
                    'typeLabel' => $this->config->changeTypeLabel($change->type),
                    'risk' => $change->risk,
                    'riskLabel' => $this->config->changeRiskLabel($change->risk),
                    'plannedStart' => $change->plannedStart,
                    'plannedEnd' => $change->plannedEnd,
                    'freezeConflicts' => $freezes,
                ];
            }
            $now = Dates::now();
            foreach ($this->calendarWindows->allForTenant($ticket->tenantId, true) as $window) {
                if ($window->type !== ChangeCalendarWindowService::TYPE_FREEZE || $window->end < $now) {
                    continue;
                }
                if ($window->assetIds !== [] && array_intersect($ticket->assetIds, $window->assetIds) === []) {
                    continue;
                }
                $links['changeFreezes'][] = $this->calendarWindows->toApi($window, $assetsMap);
            }
        }

        if ($ctx->canAny(['app:tiny_tickets:assets.view', 'app:tiny_tickets:assets.manage', 'app:tiny_tickets:tickets.update', 'app:tiny_tickets:tickets.viewAll'])) {
            foreach ($ticket->assetIds as $assetId) {
                $asset = $assetsMap[$assetId] ?? null;
                if ($asset !== null) {
                    $links['cis'][] = ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name, 'type' => $asset->type];
                }
            }
        }

        $linkedChildIds = [];
        foreach ($this->tickets->forTenant($ticket->tenantId) as $other) {
            if ($other->archived || $other->duplicateOfTicketId !== $ticket->id) {
                continue;
            }
            try {
                $this->ticketService->show($ctx, $other->id);
            } catch (HttpException) {
                continue;
            }
            $linkedChildIds[] = $other->id;
            $links['children'][] = [
                'id' => $other->id,
                'number' => $other->number,
                'reference' => $other->number,
                'title' => $other->title,
                'status' => $other->status,
                'statusLabel' => $this->config->statusLabel($other->status),
                'priority' => $other->priority,
            ];
        }

        $availableChildren = [];
        if ($canManage) {
            $visible = $this->ticketService->list($ctx, ['limit' => 100, 'sort' => 'updatedAt', 'order' => 'desc']);
            foreach (($visible['rows'] ?? []) as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '' || $id === $ticket->id || in_array($id, $linkedChildIds, true)) {
                    continue;
                }
                $availableChildren[] = [
                    'id' => $id,
                    'reference' => (string) ($row['number'] ?? $row['reference'] ?? ''),
                    'title' => (string) ($row['title'] ?? ''),
                    'status' => (string) ($row['status'] ?? ''),
                ];
                if (count($availableChildren) >= 50) {
                    break;
                }
            }
        }

        $pir = $this->pirs?->findForTicket($ticket->tenantId, $ticket->id);
        $panel['majorIncidentDeclaredByName'] = $nameOf($ticket->majorIncidentDeclaredById);
        $panel['incidentCommanderId'] = $ticket->incidentCommanderId;
        $panel['incidentCommanderName'] = $nameOf($ticket->incidentCommanderId);
        $panel['commsLeadId'] = $ticket->commsLeadId;
        $panel['commsLeadName'] = $nameOf($ticket->commsLeadId);
        $panel['scribeId'] = $ticket->scribeId;
        $panel['scribeName'] = $nameOf($ticket->scribeId);
        $panel['links'] = $links;
        $panel['availableChildIncidents'] = $availableChildren;
        $panel['pir'] = $pir !== null ? ['id' => $pir->id, 'status' => $pir->status, 'title' => $pir->title] : null;

        return $panel;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function declare(AuthContextDTO $ctx, string $ticketId, array $input = []): array
    {
        $this->requireManage($ctx);
        $ticket = $this->mutableTicket($ctx, $ticketId);
        if ($ticket->majorIncident) {
            throw HttpException::conflict('This incident is already a major incident.', 'already_major_incident');
        }
        $errors = [];
        $fields = $this->commandFields($ctx, $input, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $ticket->majorIncident = true;
        $ticket->majorIncidentDeclaredAt = $now;
        $ticket->majorIncidentDeclaredById = $ctx->user->id;
        $ticket->majorStatus = $fields['majorStatus'] ?? 'declared';
        unset($fields['majorStatus']);
        foreach ($fields as $key => $value) {
            $ticket->{$key} = $value;
        }
        $ticket->priority = $this->config->derivePriority($ticket->impact, $ticket->urgency, true);
        $this->addEvent(
            $ticket,
            'major_incident_declared',
            $ctx,
            TimelineEventDTO::VISIBILITY_INTERNAL,
            sprintf('Major incident declared (P1 Critical). Commander: %s; comms lead: %s; scribe: %s.', $this->roleLabel($ticket->incidentCommanderId), $this->roleLabel($ticket->commsLeadId), $this->roleLabel($ticket->scribeId)),
            ['incidentCommanderId' => $ticket->incidentCommanderId, 'commsLeadId' => $ticket->commsLeadId, 'scribeId' => $ticket->scribeId],
            $now
        );
        $this->saveTicket($ticket, $now);
        return $this->panel($ctx, $ticketId);
    }

    /** @return array<string, mixed> */
    public function undeclare(AuthContextDTO $ctx, string $ticketId): array
    {
        $this->requireManage($ctx);
        $ticket = $this->mutableTicket($ctx, $ticketId);
        if (!$ticket->majorIncident) {
            throw HttpException::conflict('This incident is not a major incident.', 'not_major_incident');
        }
        $now = Dates::now();
        $ticket->majorIncident = false;
        $ticket->majorIncidentDeclaredAt = null;
        $ticket->majorIncidentDeclaredById = null;
        $ticket->incidentCommanderId = null;
        $ticket->commsLeadId = null;
        $ticket->scribeId = null;
        $ticket->stakeholderSummary = '';
        $ticket->nextUpdateDueAt = null;
        $ticket->majorStatus = null;
        $ticket->priority = $this->config->derivePriority($ticket->impact, $ticket->urgency, false);
        $this->addEvent($ticket, 'major_incident_undeclared', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Major incident declaration removed.', [], $now);
        $this->saveTicket($ticket, $now);
        return $this->panel($ctx, $ticketId);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateCommand(AuthContextDTO $ctx, string $ticketId, array $input): array
    {
        $this->requireManage($ctx);
        $ticket = $this->mutableTicket($ctx, $ticketId);
        if (!$ticket->majorIncident) {
            throw HttpException::conflict('Declare the incident as major before assigning command roles.', 'not_major_incident');
        }
        $errors = [];
        $fields = $this->commandFields($ctx, $input, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($fields === []) {
            return $this->panel($ctx, $ticketId);
        }
        $now = Dates::now();
        $changed = false;
        foreach ($fields as $key => $value) {
            if ($ticket->{$key} !== $value) {
                $ticket->{$key} = $value;
                $changed = true;
            }
        }
        if (!$changed) {
            return $this->panel($ctx, $ticketId);
        }
        $this->addEvent($ticket, 'major_incident_command_updated', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Major incident command details updated.', ['incidentCommanderId' => $ticket->incidentCommanderId, 'commsLeadId' => $ticket->commsLeadId, 'scribeId' => $ticket->scribeId, 'majorStatus' => $ticket->majorStatus], $now);
        $this->saveTicket($ticket, $now);
        return $this->panel($ctx, $ticketId);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function addUpdate(AuthContextDTO $ctx, string $ticketId, array $input): array
    {
        $ticket = $this->mutableTicket($ctx, $ticketId);
        if (!$ticket->majorIncident) {
            throw HttpException::conflict('Major incident updates can only be posted on a declared major incident.', 'not_major_incident');
        }
        if (!$this->canPostUpdate($ctx, $ticket) || !$this->isStaff($ctx)) {
            throw HttpException::forbidden('You do not have permission to post updates on this major incident.');
        }

        $errors = [];
        $visibility = is_string($input['visibility'] ?? null) ? trim((string) $input['visibility']) : 'public';
        if (!in_array($visibility, MajorIncidentUpdateDTO::VISIBILITIES, true)) {
            $errors['visibility'] = 'Select a valid visibility.';
        }
        $channel = is_string($input['channel'] ?? null) ? trim((string) $input['channel']) : 'portal';
        if (!in_array($channel, MajorIncidentUpdateDTO::CHANNELS, true)) {
            $errors['channel'] = 'Select a valid update channel.';
        }
        $title = is_string($input['title'] ?? null) ? trim((string) $input['title']) : '';
        if (mb_strlen($title) > 160) {
            $errors['title'] = 'Title must be 160 characters or fewer.';
        }
        $bodyRaw = $input['body'] ?? '';
        $body = is_string($bodyRaw) ? trim($bodyRaw) : '';
        if (mb_strlen($body) < 3 || mb_strlen($body) > 5000) {
            $errors['body'] = 'Enter an update between 3 and 5000 characters.';
        }
        $dueProvided = array_key_exists('nextUpdateDueAt', $input);
        $due = null;
        if ($dueProvided) {
            [$valid, $due] = $this->normalizeDate($input['nextUpdateDueAt']);
            if (!$valid) {
                $errors['nextUpdateDueAt'] = 'Enter a valid UTC date and time.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $now = Dates::now();
        if ($visibility === 'internal' && !$ctx->can('app:tiny_tickets:tickets.commentInternal')) {
            throw HttpException::forbidden('You do not have permission to post internal major incident updates.');
        }
        $effectiveTitle = $title !== '' ? $title : 'Major incident update';
        $update = new MajorIncidentUpdateDTO(
            id: Ids::new('miu'),
            tenantId: $ticket->tenantId,
            ticketId: $ticket->id,
            title: $effectiveTitle,
            body: $body,
            visibility: $visibility,
            channel: $channel,
            nextUpdateDueAt: $due,
            authorId: $ctx->user->id,
            authorName: $ctx->user->name,
            createdAt: $now,
        );
        $this->updates->save($update);

        $eventMessage = $visibility === 'internal'
            ? 'Internal major incident update recorded.'
            : sprintf('Major incident %s update posted via %s: %s', $visibility, self::CHANNEL_LABELS[$channel], $effectiveTitle);
        $this->addEvent($ticket, 'major_incident_update_posted', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, $eventMessage, [
            'updateId' => $update->id, 'visibility' => $visibility, 'channel' => $channel, 'nextUpdateDueAt' => $due,
        ], $now);

        if ($visibility !== 'internal' && $dueProvided) {
            $ticket->nextUpdateDueAt = $due;
        }
        if ($visibility !== 'internal') {
            if ($ticket->requester->notifyRequester) {
                $message = $this->notifications->queue($ticket, $ctx->tenant, 'major_incident_update', [
                    'updateTitle' => $effectiveTitle,
                    'updateBody' => $body,
                    'visibility' => $visibility,
                ]);
                if ($message !== null) {
                    $ticket->events[] = $this->notificationEvent($message, 'major_incident_update');
                }
            } else {
                $this->addEvent($ticket, 'notification_skipped', null, TimelineEventDTO::VISIBILITY_INTERNAL, 'No email sent: the requester is not subscribed to update emails.', ['kind' => 'major_incident_update'], $now);
            }
        }
        $this->saveTicket($ticket, $now);
        return $this->panel($ctx, $ticketId);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function linkChild(AuthContextDTO $ctx, string $ticketId, array $input): array
    {
        $this->requireManage($ctx);
        $ticket = $this->mutableTicket($ctx, $ticketId);
        if (!$ticket->majorIncident) {
            throw HttpException::conflict('Declare the incident as major before linking child incidents.', 'not_major_incident');
        }
        $childId = is_string($input['ticketId'] ?? null) ? trim((string) $input['ticketId']) : (is_string($input['childTicketId'] ?? null) ? trim((string) $input['childTicketId']) : '');
        if ($childId === '') {
            throw HttpException::validation(['ticketId' => 'Select a child or duplicate incident.']);
        }
        if ($childId === $ticket->id) {
            throw HttpException::validation(['ticketId' => 'An incident cannot be linked to itself.']);
        }
        $child = $this->tickets->find($ctx->tenant->id, $childId);
        if ($child === null) {
            throw HttpException::validation(['ticketId' => 'Select an incident from this tenant.']);
        }
        $this->ticketService->show($ctx, $child->id);
        if ($child->archived) {
            throw HttpException::conflict('Archived incidents cannot be linked.', 'record_archived');
        }
        if ($child->majorIncident) {
            throw HttpException::validation(['ticketId' => 'A major incident cannot be linked as a child incident.']);
        }
        if ($child->duplicateOfTicketId !== null && $child->duplicateOfTicketId !== $ticket->id) {
            throw HttpException::validation(['ticketId' => 'This incident is already linked to another major incident.']);
        }
        if ($child->duplicateOfTicketId === $ticket->id) {
            return $this->panel($ctx, $ticketId);
        }
        $now = Dates::now();
        $child->duplicateOfTicketId = $ticket->id;
        $this->addEvent($child, 'major_incident_child_linked', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Linked as a child/duplicate of major incident %s.', $ticket->number), ['majorTicketId' => $ticket->id], $now);
        $this->saveTicket($child, $now);
        $this->addEvent($ticket, 'major_incident_child_linked', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Linked child/duplicate incident %s.', $child->number), ['childTicketId' => $child->id], $now);
        $this->saveTicket($ticket, $now);
        return $this->panel($ctx, $ticketId);
    }

    /** @return array<string, mixed> */
    public function unlinkChild(AuthContextDTO $ctx, string $ticketId, string $childId): array
    {
        $this->requireManage($ctx);
        $ticket = $this->mutableTicket($ctx, $ticketId);
        $child = $this->tickets->find($ctx->tenant->id, $childId);
        if ($child === null || $child->duplicateOfTicketId !== $ticket->id) {
            throw HttpException::notFound('Linked incident not found.', 'ticket_not_found');
        }
        $now = Dates::now();
        $child->duplicateOfTicketId = null;
        $this->addEvent($child, 'major_incident_child_unlinked', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Unlinked from major incident %s.', $ticket->number), ['majorTicketId' => $ticket->id], $now);
        $this->saveTicket($child, $now);
        $this->addEvent($ticket, 'major_incident_child_unlinked', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Unlinked child/duplicate incident %s.', $child->number), ['childTicketId' => $child->id], $now);
        $this->saveTicket($ticket, $now);
        return $this->panel($ctx, $ticketId);
    }

    private function isStaff(AuthContextDTO $ctx): bool
    {
        return $ctx->canAny(['app:tiny_tickets:tickets.viewAll', 'app:tiny_tickets:tickets.viewGroup', 'app:tiny_tickets:tickets.update', 'app:tiny_tickets:major_incidents.manage']);
    }

    private function canPostUpdate(AuthContextDTO $ctx, TicketDTO $ticket): bool
    {
        if (!$ticket->majorIncident || $ticket->archived) {
            return false;
        }
        if (!$ctx->can('app:tiny_tickets:major_incidents.manage') && !$ctx->can('app:tiny_tickets:tickets.update')) {
            return false;
        }
        if ($ctx->can('app:tiny_tickets:major_incidents.manage')) {
            return true;
        }
        $assigned = array_values(array_filter([$ticket->incidentCommanderId, $ticket->commsLeadId, $ticket->scribeId], static fn (?string $id): bool => $id !== null && $id !== ''));
        return in_array($ctx->user->id, $assigned, true);
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->can('app:tiny_tickets:major_incidents.manage')) {
            throw HttpException::forbidden('You do not have permission to manage major incidents.');
        }
    }

    private function findTicket(AuthContextDTO $ctx, string $ticketId): TicketDTO
    {
        $ticket = $this->tickets->find($ctx->tenant->id, $ticketId);
        if ($ticket === null) {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        return $ticket;
    }

    private function mutableTicket(AuthContextDTO $ctx, string $ticketId): TicketDTO
    {
        $this->ticketService->show($ctx, $ticketId);
        $ticket = $this->findTicket($ctx, $ticketId);
        if ($ticket->archived) {
            throw HttpException::conflict('Archived incidents are read-only.', 'record_archived');
        }
        return $ticket;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function commandFields(AuthContextDTO $ctx, array $input, array &$errors): array
    {
        $out = [];
        foreach (['incidentCommanderId', 'commsLeadId', 'scribeId'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $raw = $input[$field];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $out[$field] = null;
                continue;
            }
            if (!is_string($raw)) {
                $errors[$field] = 'Select a valid user.';
                continue;
            }
            $id = trim($raw);
            $user = $this->users->findById($id);
            if ($user === null || $user->tenantId !== $ctx->tenant->id) {
                $errors[$field] = 'Select a user from this tenant.';
            } elseif (!$user->active) {
                $errors[$field] = 'Select an active user.';
            } else {
                $out[$field] = $id;
            }
        }
        if (array_key_exists('stakeholderSummary', $input)) {
            $value = is_string($input['stakeholderSummary']) ? trim($input['stakeholderSummary']) : '';
            if (mb_strlen($value) > 2000) {
                $errors['stakeholderSummary'] = 'Stakeholder summary must be 2000 characters or fewer.';
            }
            $out['stakeholderSummary'] = $value;
        }
        if (array_key_exists('nextUpdateDueAt', $input)) {
            [$valid, $value] = $this->normalizeDate($input['nextUpdateDueAt']);
            if (!$valid) {
                $errors['nextUpdateDueAt'] = 'Enter a valid UTC date and time.';
            } else {
                $out['nextUpdateDueAt'] = $value;
            }
        }
        if (array_key_exists('majorStatus', $input)) {
            $value = is_string($input['majorStatus']) ? trim($input['majorStatus']) : '';
            if ($value !== '' && !in_array($value, self::STATUSES, true)) {
                $errors['majorStatus'] = 'Select a valid major incident status.';
            } elseif ($value !== '') {
                $out['majorStatus'] = $value;
            }
        }
        return $out;
    }

    /** @return array{0:bool,1:?string} */
    private function normalizeDate(mixed $value): array
    {
        if ($value === null) {
            return [true, null];
        }
        if (!is_string($value)) {
            return [false, null];
        }
        $value = trim($value);
        if ($value === '') {
            return [true, null];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) === 1) {
            $value .= ':00Z';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $value) !== 1) {
            return [false, null];
        }
        try {
            $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (\Throwable) {
            return [false, null];
        }
        return [true, $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z')];
    }

    private function roleLabel(?string $userId): string
    {
        if ($userId === null) {
            return 'Unassigned';
        }
        $user = $this->users->findById($userId);
        return $user !== null ? $user->name : $userId;
    }

    /** @return array<string, mixed> */
    private function transformUpdate(MajorIncidentUpdateDTO $update): array
    {
        return $update->toArray() + [
            'visibilityLabel' => self::VISIBILITY_LABELS[$update->visibility] ?? ucfirst($update->visibility),
            'channelLabel' => self::CHANNEL_LABELS[$update->channel] ?? ucfirst($update->channel),
        ];
    }

    /** @return array<string, mixed> */
    private function problemRow(ProblemDTO $problem): array
    {
        return [
            'id' => $problem->id,
            'reference' => $problem->reference,
            'title' => $problem->title,
            'status' => $problem->status,
            'statusLabel' => ucfirst(str_replace('_', ' ', $problem->status)),
            'priority' => $problem->priority,
            'isKnownError' => $problem->status === 'known_error',
            'workaround' => $problem->status === 'known_error' ? $problem->workaround : '',
        ];
    }

    /** @param array<string, mixed> $meta */
    private function addEvent(TicketDTO $ticket, string $type, ?AuthContextDTO $ctx, string $visibility, string $message, array $meta, string $at): void
    {
        $ticket->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: $type,
            at: $at,
            actorId: $ctx?->user->id,
            actorName: $ctx?->user->name ?? 'System',
            visibility: $visibility,
            message: $message,
            meta: $meta,
        );
    }

    private function notificationEvent(OutboxMessageDTO $message, string $kind): TimelineEventDTO
    {
        $recipient = Html::maskEmail($message->toEmail);
        $type = $message->status === OutboxMessageDTO::STATUS_SENT
            ? 'notification_sent'
            : (in_array($message->status, [OutboxMessageDTO::STATUS_QUEUED, OutboxMessageDTO::STATUS_LEASED], true) ? 'notification_queued' : 'notification_failed');
        $text = match ($type) {
            'notification_sent' => sprintf('Update email sent to %s via %s.', $recipient, $message->transport ?? 'agent'),
            'notification_queued' => sprintf('Update email queued for %s.', $recipient),
            default => sprintf('Update email to %s failed via %s: %s', $recipient, $message->transport ?? 'agent', $message->error ?? 'delivery failed'),
        };
        return new TimelineEventDTO(
            id: Ids::new('evt'),
            type: $type,
            at: Dates::now(),
            actorId: null,
            actorName: 'System',
            visibility: TimelineEventDTO::VISIBILITY_INTERNAL,
            message: $text,
            meta: ['outboxId' => $message->id, 'notificationStatus' => $message->status, 'kind' => $kind, 'transport' => $message->transport],
        );
    }

    private function saveTicket(TicketDTO $ticket, string $now): void
    {
        $ticket->version++;
        $ticket->updatedAt = $now;
        $this->tickets->save($ticket);
    }
}
