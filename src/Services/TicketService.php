<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ProjectReferenceContractInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\KnowledgeRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\KnowledgeArticleDTO;
use TinyTickets\Dto\CommentDTO;
use TinyTickets\Dto\OutboxMessageDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Routing\RoutingEngine;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Html;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Transformers\TicketInputTransformer;
use TinyTickets\Transformers\TicketTransformer;

/**
 * Incident application service: creation, workflow enforcement, SLA handling,
 * routing, comments, notifications and dashboard statistics.
 *
 * Access scopes:
 *  - app:tiny_tickets:tickets.viewAll at tenant scope (core:tenant_administrator, app:tiny_tickets:incident_manager, core:master_administrator / scoped): every incident in
 *    the active tenant.
 *  - app:tiny_tickets:tickets.viewGroup / app:tiny_tickets:tickets.update (agent): incidents assigned to them,
 *    routed to one of their support groups, or requested by them.
 *  - everyone else (requester): incidents where requester email matches theirs.
 */
final class TicketService
{
    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly GroupRepositoryInterface $groups,
        private readonly UserRepositoryInterface $users,
        private readonly AssetRepositoryInterface $assets,
        private readonly SequenceRepositoryInterface $sequences,
        private readonly RoutingEngine $routing,
        private readonly TicketInputTransformer $input,
        private readonly TicketTransformer $transformer,
        private readonly SlaService $sla,
        private readonly NotificationService $notifications,
        private readonly ItsmConfig $config,
        private readonly ?CategoryService $categories = null,
        private readonly ?FeedbackService $feedback = null,
        private readonly ?PirService $pirs = null,
        private readonly ?CustomerService $customers = null,
        private readonly ?DirectoryProvisioningService $directoryProvisioning = null,
        private readonly ?ProjectReferenceContractInterface $projectReferences = null,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
        private readonly ?TenantQuotaService $quotas = null,
        private readonly ?FieldAccessService $fields = null,
        private readonly ?KnowledgeRepositoryInterface $knowledge = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?DomainEventPipeline $domainEvents = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null
            ? $this->authorization->allowsCapability($ctx, $permission)
            : $ctx->can($permission);
    }

    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool
    {
        return $this->authorization !== null
            ? $this->authorization->allowsAnyCapability($ctx, $permissions)
            : $ctx->canAny($permissions);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function withTicketAccess(array $data, AuthContextDTO $ctx, TicketDTO $ticket): array
    {
        $object = IncidentPolicies::ticketObject($ticket);
        $can = fn (string $operation): bool => $this->authorization !== null
            ? $this->authorization->can($ctx, 'incident', $operation, $object)
            : false;
        $notCancelled = $ticket->status !== 'cancelled';
        $transitionsOk = !isset($data['allowedTransitions']) || $data['allowedTransitions'] !== [];
        $canManageMajor = $this->authorization !== null
            ? $this->authorization->can($ctx, 'incident', 'major_manage', $object) && !$ticket->archived
            : false;
        $data['access'] = [
            'read' => true,
            'update' => !$ticket->archived && $transitionsOk && $can('update'),
            'comment' => !$ticket->archived && $notCancelled && $can('comment'),
            'comment_internal' => !$ticket->archived && $notCancelled && $can('comment_internal'),
            'assign' => !$ticket->archived && $notCancelled && $can('assign'),
            'major_manage' => $canManageMajor,
        ];
        if ($this->fields !== null) {
            $self = strcasecmp($ctx->user->email, $ticket->requester->email) === 0;
            $data['fieldAccess'] = $this->fields->accessMap($ctx, $self);
            $data = $this->fields->redact($data, $ctx, 'requesterContact', ['requesterEmail', 'requesterPhone', 'requesterLocation', 'requesterJobTitle'], $self);
            if (!$this->fields->canRead($ctx, 'internalNotes', false)) {
                foreach (['comments', 'events', 'timeline'] as $key) {
                    if (!is_array($data[$key] ?? null)) {
                        continue;
                    }
                    $data[$key] = array_values(array_filter($data[$key], static fn ($row): bool => !is_array($row) || ($row['visibility'] ?? 'public') === 'public'));
                }
            }
        }
        $linked = $this->linkedKnowledgeArticles($ctx, $ticket);
        $data['knowledgeArticles'] = $linked;
        if (!$this->isStaffActor($ctx)) {
            $data['knowledgeArticleIds'] = array_column($linked, 'id');
        }
        return $data;
    }

    private function isStaffActor(AuthContextDTO $ctx): bool
    {
        return $ctx->canAny([
            'app:tiny_tickets:tickets.update',
            'app:tiny_tickets:tickets.viewAll',
            'app:tiny_tickets:tickets.viewGroup',
            'app:tiny_tickets:tickets.commentInternal',
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    private function linkedKnowledgeArticles(AuthContextDTO $ctx, TicketDTO $ticket): array
    {
        if ($this->knowledge === null || $ticket->knowledgeArticleIds === []) {
            return [];
        }
        $staff = $this->isStaffActor($ctx);
        $out = [];
        foreach ($ticket->knowledgeArticleIds as $articleId) {
            $article = $this->knowledge->find($ticket->tenantId, $articleId);
            if ($article === null || $article->status !== 'published' || $article->archivedAt !== null) {
                continue;
            }
            if (!$staff && $article->audience !== 'end_user') {
                continue;
            }
            $out[] = [
                'id' => $article->id,
                'reference' => $article->reference,
                'title' => $article->title,
                'summary' => $article->summary,
                'category' => $article->category,
                'audience' => $article->audience,
                'updatedAt' => $article->updatedAt,
            ];
        }
        return $out;
    }

    /** @param string[] $ids @return string[] */
    private function validateKnowledgeArticleIds(array $ids, string $tenantId): array
    {
        $errors = [];
        if ($this->knowledge === null) {
            return $ids === [] ? [] : ['Linked knowledge articles are unavailable.'];
        }
        foreach ($ids as $id) {
            $article = $this->knowledge->find($tenantId, $id);
            if ($article === null || $article->status !== 'published' || $article->archivedAt !== null) {
                $errors['knowledgeArticleIds'] = 'Select published knowledge articles from this tenant.';
                break;
            }
        }
        return $errors;
    }

    /**
     * @param array<string, mixed> $params bootstrap-table compatible query
     * @return array{total:int, rows:array<int, array<string, mixed>>}
     */
    public function list(AuthContextDTO $ctx, array $params): array
    {
        $filter = $this->buildFilter($ctx, $params);
        $offset = max(0, Input::int($params['offset'] ?? 0, 0) ?? 0);
        $limit = Input::int($params['limit'] ?? 25, 25) ?? 25;
        $limit = max(1, min(100, $limit));

        $result = $this->tickets->search($filter, $offset, $limit);
        $refs = $this->buildRefs($ctx->tenant->id);
        $now = Dates::now();
        $rows = [];
        foreach ($result->items as $ticket) {
            $rows[] = $this->withTicketAccess($this->transformer->toListItem($ticket, $refs, $now), $ctx, $ticket);
        }

        return ['total' => $result->total, 'rows' => $rows];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(AuthContextDTO $ctx, string $id): array
    {
        $ticket = $this->findAccessible($ctx, $id);
        $detail = $this->decorateDetail($this->transformer->toApi($ticket, $ctx, $this->buildRefs($ctx->tenant->id)), $ctx, $ticket->id);
        return $this->withTicketAccess($detail, $ctx, $ticket);
    }

    /**
     * Counters and lists for the dashboard, computed from the caller's scope.
     *
     * @return array<string, mixed>
     */
    public function dashboard(AuthContextDTO $ctx): array
    {
        $now = Dates::now();
        $today = Dates::day($now);
        $filter = $this->buildFilter($ctx, ['sort' => 'updatedAt', 'order' => 'desc']);
        $result = $this->tickets->search($filter, 0, 1_000_000);
        $refs = $this->buildRefs($ctx->tenant->id);
        $active = $this->config->activeStatuses();

        $stats = [
            'open' => 0,
            'unassigned' => 0,
            'breached' => 0,
            'atRisk' => 0,
            'resolvedToday' => 0,
            'majorOpen' => 0,
            'myOpen' => 0,
            'byStatus' => array_fill_keys($this->config->statusIds(), 0),
            'byPriority' => array_fill_keys($this->config->priorityIds(), 0),
        ];
        $attention = [];
        $myOpen = [];
        $recent = [];
        $majorIncidents = [];

        foreach ($result->items as $ticket) {
            $isOpen = in_array($ticket->status, $active, true);
            $slaState = $this->sla->describe($ticket->sla, $ticket, $now);
            if ($isOpen) {
                $stats['open']++;
                $stats['byStatus'][$ticket->status] = ($stats['byStatus'][$ticket->status] ?? 0) + 1;
                $stats['byPriority'][$ticket->priority] = ($stats['byPriority'][$ticket->priority] ?? 0) + 1;
                if ($ticket->assigneeId === null) {
                    $stats['unassigned']++;
                }
                if ($slaState['breached']) {
                    $stats['breached']++;
                } elseif ($slaState['atRisk']) {
                    $stats['atRisk']++;
                }
                if ($ticket->majorIncident) {
                    $stats['majorOpen']++;
                    if (count($majorIncidents) < 10) {
                        $majorIncidents[] = $this->transformer->toListItem($ticket, $refs, $now);
                    }
                }
                if ($ticket->assigneeId === $ctx->user->id) {
                    $stats['myOpen']++;
                    if (count($myOpen) < 5) {
                        $myOpen[] = $this->transformer->toListItem($ticket, $refs, $now);
                    }
                }
                if ($slaState['breached'] || $slaState['atRisk']) {
                    $attention[] = ['ticket' => $ticket, 'state' => $slaState];
                }
            }
            if ($ticket->resolvedAt !== null && Dates::day($ticket->resolvedAt) === $today
                && in_array($ticket->status, ['resolved', 'closed'], true)) {
                $stats['resolvedToday']++;
            }
        }

        usort($attention, static function (array $a, array $b): int {
            $aBreached = $a['state']['breached'] ? 0 : 1;
            $bBreached = $b['state']['breached'] ? 0 : 1;
            return [$aBreached, $a['state']['resolutionRemainingMs']] <=> [$bBreached, $b['state']['resolutionRemainingMs']];
        });
        $attention = array_map(
            fn (array $row): array => $this->transformer->toListItem($row['ticket'], $refs, $now),
            array_slice($attention, 0, 5)
        );
        $recent = array_map(
            fn (TicketDTO $ticket): array => $this->transformer->toListItem($ticket, $refs, $now),
            array_slice($result->items, 0, 5)
        );

        return ['stats' => $stats, 'recent' => $recent, 'attention' => $attention, 'myOpen' => $myOpen, 'majorIncidents' => $majorIncidents];
    }

    /**
     * Create an incident, derive priority, apply routing rules, start SLA
     * clocks and send the acknowledgement email when allowed.
     *
     * @return array<string, mixed> detail DTO
     */
    public function create(AuthContextDTO $ctx, array $input): array
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:tickets.create')) {
            throw HttpException::forbidden('You do not have permission to report incidents.');
        }
        $this->quotas?->assertCanCreateTicket($ctx->tenant->id);

        $now = Dates::now();
        $id = Ids::new('tkt');
        $ticket = $this->input->fromCreate($input, $ctx, $id, $now);
        if ($ticket->majorIncident) {
            $ticket->majorIncidentDeclaredAt = $now;
            $ticket->majorIncidentDeclaredById = $ctx->user->id;
            $ticket->majorStatus = $ticket->majorStatus ?? 'declared';
        }

        $errors = $this->validateNewTicket($ticket);
        $assetErrors = $this->validateAssetIds($ticket->assetIds, [], $ctx->tenant->id);
        if ($ticket->knowledgeArticleIds !== []) {
            $errors = array_merge($errors, $this->validateKnowledgeArticleIds($ticket->knowledgeArticleIds, $ctx->tenant->id));
        }
        $this->applyProjectPointer($ctx, $ticket, $ticket->projectId, $ticket->workItemId, $ctx->user->id, Dates::now(), $errors);
        if ($errors !== [] || $assetErrors !== []) {
            throw HttpException::validation(array_merge($errors, $assetErrors));
        }

        // Agent action for a directory user: provision only this requester on
        // demand when the tenant's LDAP tree scope/filter resolves them.
        if ($this->directoryProvisioning !== null
            && $this->allowsAny($ctx, ['app:tiny_tickets:tickets.createOnBehalf', 'app:tiny_tickets:tickets.update'])
            && strcasecmp($ticket->requester->email, $ctx->user->email) !== 0) {
            $this->directoryProvisioning->ensureRequesterFromDirectory($ctx, $ticket->requester->email);
        }
        $links = ['values' => ['customerOrganisationId' => null, 'customerContactId' => null, 'siteId' => null, 'contractId' => null], 'override' => ['responseMinutes' => null, 'resolutionMinutes' => null]];
        if ($this->customers !== null) {
            $links = $this->customers->resolveLinks($ctx, [
                'customerOrganisationId' => $ticket->customerOrganisationId,
                'customerContactId' => $ticket->customerContactId,
                'siteId' => $ticket->siteId,
                'contractId' => $ticket->contractId,
            ], $ticket->assetIds);
            $ticket->customerOrganisationId = $links['values']['customerOrganisationId'];
            $ticket->customerContactId = $links['values']['customerContactId'];
            $ticket->siteId = $links['values']['siteId'];
            $ticket->contractId = $links['values']['contractId'];
            if ($ticket->customerContactId !== null
                && !array_key_exists('requesterEmail', $input) && !array_key_exists('requesterName', $input)) {
                $contact = $this->customers->findContact($ctx->tenant->id, $ticket->customerContactId);
                if ($contact !== null) {
                    $ticket->requester->name = $contact->name;
                    $ticket->requester->email = $contact->email;
                    if ($contact->phone !== null) {
                        $ticket->requester->phone = $contact->phone;
                    }
                    if ($contact->location !== null) {
                        $ticket->requester->location = $contact->location;
                    }
                    if ($contact->jobTitle !== null) {
                        $ticket->requester->jobTitle = $contact->jobTitle;
                    }
                }
            }
        }
        $ticket->priority = $this->config->derivePriority($ticket->impact, $ticket->urgency, $ticket->majorIncident);
        $ticket->number = $this->sequences->nextTicketNumber($ctx->tenant->id);

        $sameRequester = strtolower($ticket->requester->email) === strtolower($ctx->user->email);
        $reportedBy = $sameRequester
            ? sprintf('Incident reported by %s via %s.', $ticket->requester->name, $this->config->channelLabel($ticket->channel))
            : sprintf(
                'Incident reported for %s by %s via %s.',
                $ticket->requester->name,
                $ctx->user->name,
                $this->config->channelLabel($ticket->channel)
            );
        $this->addEvent(
            $ticket,
            'created',
            $ctx,
            TimelineEventDTO::VISIBILITY_PUBLIC,
            $reportedBy,
            ['priority' => $ticket->priority],
            $now
        );
        if ($ticket->knowledgeArticleIds !== []) {
            $this->addEvent(
                $ticket,
                'knowledge_linked',
                $ctx,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                'Published knowledge articles linked to the incident.',
                ['articleIds' => array_values($ticket->knowledgeArticleIds)],
                $now
            );
        }
        if ($ticket->assetIds !== []) {
            $this->addAssetLinkEvent($ticket, $ctx, $ticket->assetIds, [], $now);
        }

        $decision = $this->routing->route($ticket, $ctx);
        if ($decision !== null) {
            $ticket->groupId = $decision->groupId;
            $ticket->assigneeId = $decision->assigneeId;
            if ($ticket->groupId !== null || $ticket->assigneeId !== null) {
                $ticket->status = 'assigned';
            }
            $this->addEvent(
                $ticket,
                'routed',
                $ctx,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                $decision->explanation,
                [
                    'ruleId' => $decision->ruleId,
                    'ruleName' => $decision->ruleName,
                    'groupId' => $decision->groupId,
                    'assigneeId' => $decision->assigneeId,
                    'strategy' => $decision->strategy,
                ],
                $now
            );
            if ($decision->assigneeId !== null) {
                $assignee = $this->users->findById($decision->assigneeId);
                $this->addEvent(
                    $ticket,
                    'assigned',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    sprintf('Auto-assigned to %s.', $assignee?->name ?? 'an agent'),
                    ['assigneeId' => $decision->assigneeId, 'automatic' => true],
                    $now
                );
            }
        } else {
            $this->addEvent(
                $ticket,
                'routing_skipped',
                $ctx,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                'No active routing rule matched; the incident remains in the general queue.',
                [],
                $now
            );
        }

        $ticket->sla = $this->sla->initial(
            $ticket->priority,
            $now,
            $links['override'],
            $ctx->tenant->id,
            $ticket->contractId,
            $ticket->assetIds,
            $ticket->groupId
        );

        // Acknowledgement email (GDPR-minimal; never contains routing details).
        if ($ticket->requester->notifyRequester) {
            $message = $this->notifications->queue($ticket, $ctx->tenant, 'created');
            if ($message !== null) {
                $ticket->events[] = $this->notificationEvent($message, 'created');
            }
        } else {
            $this->addEvent(
                $ticket,
                'notification_skipped',
                null,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                'No email sent: the requester is not subscribed to update emails.',
                ['kind' => 'created'],
                $now
            );
        }

        // Staff notification for new incidents (assignee and support queue members).
        $this->queueAgentNotification(
            $ticket,
            $ctx,
            'agent_created',
            'A new incident was logged and routed to your support queue.',
            $ctx->user->id
        );

        $this->tickets->save($ticket);
        $this->notifyTicketAssignment($ticket, $ctx, 'created', true);
        $this->publishDomainEvent($ctx, 'tiny_tickets', 'ticket.created', [
            'ticketId' => $ticket->id,
            'reference' => $ticket->number,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'groupId' => $ticket->groupId,
        ], 'ticket.created:' . $ticket->id);
        return $this->detailFor($ctx, $ticket->id);
    }

    /**
     * Apply a partial update. Only provided fields are validated and changed.
     *
     * @return array<string, mixed> detail DTO
     */
    public function update(AuthContextDTO $ctx, string $id, array $input): array
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:tickets.update')) {
            throw HttpException::forbidden('You do not have permission to update incidents.');
        }
        $ticket = $this->findAccessible($ctx, $id);
        if ($ticket->archived) throw HttpException::conflict('Archived incidents are read-only.', 'record_archived');
        if (!$this->canWorkTicket($ctx, $ticket)) {
            throw HttpException::forbidden('You do not have permission to update this incident.');
        }

        if (array_key_exists('version', $input) && $input['version'] !== null) {
            $expected = Input::int($input['version']);
            if ($expected !== null && $expected !== $ticket->version) {
                throw HttpException::conflict(
                    'This incident was changed by someone else. Reload it and try again.',
                    'version_conflict',
                    ['currentVersion' => $ticket->version]
                );
            }
        }
        if ($ticket->status === 'cancelled') {
            throw HttpException::conflict('Cancelled incidents cannot be changed.', 'ticket_cancelled');
        }

        $changes = $this->input->normalizePatch($input);
        if ($changes === []) {
            return $this->detailFor($ctx, $ticket->id);
        }

        $now = Dates::now();
        $old = $ticket->copy();
        $errors = [];

        // --- Basic fields -------------------------------------------------
        if (array_key_exists('title', $changes)) {
            $value = $this->requireString($changes['title'], 'title', 'Title', $errors);
            if ($value !== null) {
                if (mb_strlen($value) < 5 || mb_strlen($value) > 160) {
                    $errors['title'] = 'Title must be between 5 and 160 characters.';
                } elseif ($value !== $ticket->title) {
                    $ticket->title = $value;
                    $this->addEvent($ticket, 'field_changed', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Summary updated.', ['field' => 'title'], $now);
                }
            }
        }
        if (array_key_exists('description', $changes)) {
            $value = $this->requireString($changes['description'], 'description', 'Description', $errors);
            if ($value !== null) {
                if (mb_strlen($value) < 10 || mb_strlen($value) > 5000) {
                    $errors['description'] = 'Description must be between 10 and 5000 characters.';
                } elseif ($value !== $ticket->description) {
                    $ticket->description = $value;
                    $this->addEvent($ticket, 'field_changed', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Description updated.', ['field' => 'description'], $now);
                }
            }
        }
        if (array_key_exists('channel', $changes)) {
            $value = $this->requireString($changes['channel'], 'channel', 'Channel', $errors);
            if ($value !== null) {
                if ($this->config->channel($value) === null) {
                    $errors['channel'] = 'Select a valid channel.';
                } elseif ($value !== $ticket->channel) {
                    $oldLabel = $this->config->channelLabel($ticket->channel);
                    $ticket->channel = $value;
                    $this->addEvent(
                        $ticket,
                        'field_changed',
                        $ctx,
                        TimelineEventDTO::VISIBILITY_INTERNAL,
                        sprintf('Channel changed from %s to %s.', $oldLabel, $this->config->channelLabel($value)),
                        ['field' => 'channel', 'from' => $old->channel, 'to' => $value],
                        $now
                    );
                }
            }
        }

        // --- Classification ----------------------------------------------
        $categoryChanged = false;
        if (array_key_exists('category', $changes)) {
            $value = $this->requireString($changes['category'], 'category', 'Category', $errors);
            if ($value !== null) {
                if ($this->config->category($value) === null && !($this->categories?->isValid($ctx->tenant->id, 'incident', $value) ?? false)) {
                    $errors['category'] = 'Select a valid category.';
                } elseif ($value !== $old->category) {
                    $oldLabel = $this->config->categoryLabel($old->category);
                    $ticket->category = $value;
                    $categoryChanged = true;
                    if (!array_key_exists('subcategory', $changes)) {
                        $ticket->subcategory = null;
                    }
                    $this->addEvent(
                        $ticket,
                        'field_changed',
                        $ctx,
                        TimelineEventDTO::VISIBILITY_INTERNAL,
                        sprintf('Category changed from %s to %s.', $oldLabel, $this->config->categoryLabel($value)),
                        ['field' => 'category', 'from' => $old->category, 'to' => $value],
                        $now
                    );
                }
            }
        }
        if (array_key_exists('subcategory', $changes)) {
            $value = $changes['subcategory'];
            if ($value === null || $value === '') {
                if (!$categoryChanged && $ticket->subcategory !== null) {
                    $ticket->subcategory = null;
                    $this->addEvent($ticket, 'field_changed', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Subcategory cleared.', ['field' => 'subcategory'], $now);
                }
            } elseif (!is_string($value)) {
                $errors['subcategory'] = 'Select a valid subcategory.';
            } elseif ($this->config->subcategory($ticket->category, $value) === null) {
                $errors['subcategory'] = 'Select a subcategory that belongs to the chosen category.';
            } elseif ($value !== $old->subcategory) {
                $ticket->subcategory = $value;
                $this->addEvent(
                    $ticket,
                    'field_changed',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    sprintf('Subcategory set to %s.', $this->config->subcategoryLabel($ticket->category, $value)),
                    ['field' => 'subcategory', 'from' => $old->subcategory, 'to' => $value],
                    $now
                );
            }
        }

        $impactIds = array_map(static fn (array $i): string => (string) $i['id'], $this->config->impacts());
        $urgencyIds = array_map(static fn (array $u): string => (string) $u['id'], $this->config->urgencies());
        if (array_key_exists('impact', $changes)) {
            $value = $this->requireString($changes['impact'], 'impact', 'Impact', $errors);
            if ($value !== null) {
                if (!in_array($value, $impactIds, true)) {
                    $errors['impact'] = 'Select a valid impact.';
                } else {
                    $ticket->impact = $value;
                }
            }
        }
        if (array_key_exists('urgency', $changes)) {
            $value = $this->requireString($changes['urgency'], 'urgency', 'Urgency', $errors);
            if ($value !== null) {
                if (!in_array($value, $urgencyIds, true)) {
                    $errors['urgency'] = 'Select a valid urgency.';
                } else {
                    $ticket->urgency = $value;
                }
            }
        }
        if (array_key_exists('majorIncident', $changes)) {
            $ticket->majorIncident = (bool) $changes['majorIncident'];
            if ($ticket->majorIncident !== $old->majorIncident) {
                if ($ticket->majorIncident) {
                    $ticket->majorIncidentDeclaredAt = $now;
                    $ticket->majorIncidentDeclaredById = $ctx->user->id;
                    $ticket->majorStatus = 'declared';
                } else {
                    $ticket->majorIncidentDeclaredAt = null;
                    $ticket->majorIncidentDeclaredById = null;
                    $ticket->incidentCommanderId = null;
                    $ticket->commsLeadId = null;
                    $ticket->scribeId = null;
                    $ticket->stakeholderSummary = '';
                    $ticket->nextUpdateDueAt = null;
                    $ticket->majorStatus = null;
                }
                $this->addEvent(
                    $ticket,
                    'field_changed',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    $ticket->majorIncident ? 'Marked as a major incident.' : 'Major incident flag cleared.',
                    ['field' => 'majorIncident', 'from' => $old->majorIncident, 'to' => $ticket->majorIncident],
                    $now
                );
            }
        }

        $derivedPriority = $this->config->derivePriority($ticket->impact, $ticket->urgency, $ticket->majorIncident);
        $priorityChanged = false;
        if (!isset($errors['impact']) && !isset($errors['urgency']) && $derivedPriority !== $old->priority) {
            $ticket->priority = $derivedPriority;
            $priorityChanged = true;
            $this->addEvent(
                $ticket,
                'priority_changed',
                $ctx,
                TimelineEventDTO::VISIBILITY_INTERNAL,
                sprintf(
                    'Priority recalculated from %s to %s.',
                    $this->config->priorityLabel($old->priority),
                    $this->config->priorityLabel($derivedPriority)
                ),
                ['from' => $old->priority, 'to' => $derivedPriority],
                $now
            );
        }

        // --- Linked configuration items (CMDB) ---------------------------
        $assetsChanged = false;
        if (array_key_exists('assetIds', $changes)) {
            $proposed = is_array($changes['assetIds']) ? array_values($changes['assetIds']) : [];
            $assetErrors = $this->validateAssetIds($proposed, $old->assetIds, $ctx->tenant->id);
            if (isset($assetErrors['assetIds'])) {
                $errors['assetIds'] = $assetErrors['assetIds'];
            } elseif ($this->assetIdListsDiffer($proposed, $old->assetIds)) {
                $added = array_values(array_diff($proposed, $old->assetIds));
                $removed = array_values(array_diff($old->assetIds, $proposed));
                $ticket->assetIds = $proposed;
                $assetsChanged = true;
                $this->addAssetLinkEvent($ticket, $ctx, $added, $removed, $now);
            }
        }

        // --- Linked published KCS articles --------------------------------
        if (array_key_exists('knowledgeArticleIds', $changes)) {
            $proposed = is_array($changes['knowledgeArticleIds']) ? array_values(array_unique(array_map('strval', $changes['knowledgeArticleIds']))) : [];
            $knowledgeErrors = $this->validateKnowledgeArticleIds($proposed, $ctx->tenant->id);
            if ($knowledgeErrors !== []) {
                $errors['knowledgeArticleIds'] = $knowledgeErrors['knowledgeArticleIds'];
            } elseif ($proposed !== $old->knowledgeArticleIds) {
                $ticket->knowledgeArticleIds = $proposed;
                $this->addEvent(
                    $ticket,
                    'knowledge_linked',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    $proposed === [] ? 'Linked knowledge articles cleared.' : 'Linked published knowledge articles updated.',
                    ['from' => array_values($old->knowledgeArticleIds), 'to' => $proposed],
                    $now
                );
            }
        }

        // --- Customer organisation / contact / site / contract links -------
        $customerFields = ['customerOrganisationId', 'customerContactId', 'siteId', 'contractId'];
        $linkChanged = false;
        $hasLinkChanges = false;
        foreach ($customerFields as $field) {
            if (array_key_exists($field, $changes)) {
                $hasLinkChanges = true;
                break;
            }
        }
        if ($hasLinkChanges && $this->customers !== null) {
            $orgChanging = array_key_exists('customerOrganisationId', $changes);
            $linkInput = [
                'customerOrganisationId' => $orgChanging ? (is_string($changes['customerOrganisationId']) ? trim($changes['customerOrganisationId']) : null) : $ticket->customerOrganisationId,
                'customerContactId' => array_key_exists('customerContactId', $changes) ? (is_string($changes['customerContactId']) ? trim($changes['customerContactId']) : null) : ($orgChanging ? null : $ticket->customerContactId),
                'siteId' => array_key_exists('siteId', $changes) ? (is_string($changes['siteId']) ? trim($changes['siteId']) : null) : ($orgChanging ? null : $ticket->siteId),
                'contractId' => array_key_exists('contractId', $changes) ? (is_string($changes['contractId']) ? trim($changes['contractId']) : null) : ($orgChanging ? null : $ticket->contractId),
            ];
            try {
                $resolved = $this->customers->resolveLinks($ctx, $linkInput, $ticket->assetIds);
                $ticket->customerOrganisationId = $resolved['values']['customerOrganisationId'];
                $ticket->customerContactId = $resolved['values']['customerContactId'];
                $ticket->siteId = $resolved['values']['siteId'];
                $ticket->contractId = $resolved['values']['contractId'];
                if ($ticket->customerOrganisationId !== $old->customerOrganisationId
                    || $ticket->customerContactId !== $old->customerContactId
                    || $ticket->siteId !== $old->siteId
                    || $ticket->contractId !== $old->contractId) {
                    $linkChanged = true;
                    $this->addEvent(
                        $ticket,
                        'customer_links_changed',
                        $ctx,
                        TimelineEventDTO::VISIBILITY_INTERNAL,
                        'Customer organisation, contact, site or contract links updated.',
                        [
                            'customerOrganisationId' => $ticket->customerOrganisationId,
                            'customerContactId' => $ticket->customerContactId,
                            'siteId' => $ticket->siteId,
                            'contractId' => $ticket->contractId,
                        ],
                        $now
                    );
                }
            } catch (HttpException $e) {
                if ($e->errorCode !== 'validation_failed') {
                    throw $e;
                }
                foreach (($e->details['fields'] ?? []) as $field => $message) {
                    $errors[$field] = $message;
                }
            }
        }
        // --- Group and assignee ------------------------------------------
        $groupChanged = false;
        if (array_key_exists('groupId', $changes)) {
            $raw = $changes['groupId'];
            if ($raw === null || $raw === '') {
                if ($ticket->groupId !== null) {
                    $oldGroupName = $this->groups->find($ctx->tenant->id, $old->groupId)?->name ?? 'previous group';
                    $ticket->groupId = null;
                    $groupChanged = true;
                    $this->addEvent($ticket, 'field_changed', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Support group cleared; incident returned to the general queue.', ['field' => 'groupId', 'from' => $old->groupId, 'fromName' => $oldGroupName, 'to' => null], $now);
                }
            } elseif (!is_string($raw)) {
                $errors['groupId'] = 'Select a valid support group.';
            } else {
                $group = $this->groups->find($ctx->tenant->id, $raw);
                if ($group === null) {
                    $errors['groupId'] = 'Select an existing support group.';
                } elseif (!$group->active && $raw !== $old->groupId) {
                    $errors['groupId'] = 'Select an active support group.';
                } elseif ($raw !== $old->groupId) {
                    $oldName = $old->groupId !== null ? ($this->groups->find($ctx->tenant->id, $old->groupId)?->name ?? 'previous group') : 'none';
                    $ticket->groupId = $raw;
                    $groupChanged = true;
                    $this->addEvent(
                        $ticket,
                        'group_changed',
                        $ctx,
                        TimelineEventDTO::VISIBILITY_INTERNAL,
                        sprintf('Support group changed from %s to %s.', $oldName, $group->name),
                        ['from' => $old->groupId, 'fromName' => $oldName, 'to' => $raw, 'toName' => $group->name],
                        $now
                    );
                }
            }
        }

        $assigneeChanged = false;
        if (array_key_exists('assigneeId', $changes)) {
            $raw = $changes['assigneeId'];
            if ($raw === null || $raw === '') {
                if ($ticket->assigneeId !== null) {
                    $oldAssigneeName = $old->assigneeId !== null ? ($this->users->findById($old->assigneeId)?->name ?? 'previous assignee') : 'Unassigned';
                    $ticket->assigneeId = null;
                    $assigneeChanged = true;
                    $this->addEvent($ticket, 'assigned', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Incident unassigned.', ['from' => $old->assigneeId, 'fromName' => $oldAssigneeName, 'to' => null], $now);
                }
            } elseif (!is_string($raw)) {
                $errors['assigneeId'] = 'Select a valid assignee.';
            } else {
                $user = $this->users->findById($raw);
                if ($user === null || $user->tenantId !== $ctx->tenant->id || !$this->userCanBeAssigned($user)) {
                    $errors['assigneeId'] = 'Select a user who can work on incidents.';
                } elseif (!$user->active && $raw !== $old->assigneeId) {
                    $errors['assigneeId'] = 'Select an active user.';
                } elseif ($raw !== $old->assigneeId) {
                    $oldName = $old->assigneeId !== null ? ($this->users->findById($old->assigneeId)?->name ?? 'previous assignee') : 'Unassigned';
                    $ticket->assigneeId = $raw;
                    $assigneeChanged = true;
                    $this->addEvent(
                        $ticket,
                        'assigned',
                        $ctx,
                        TimelineEventDTO::VISIBILITY_INTERNAL,
                        sprintf('Incident assigned to %s (was %s).', $user->name, $oldName),
                        ['from' => $old->assigneeId, 'fromName' => $oldName, 'to' => $raw, 'toName' => $user->name],
                        $now
                    );
                }
            }
        }

        $contractOverride = null;
        if ($this->customers !== null && $ticket->contractId !== null) {
            $contract = $this->customers->findContract($ctx->tenant->id, $ticket->contractId);
            if ($contract !== null) {
                $contractOverride = $contract->slaOverride();
            }
        }
        if ($priorityChanged || $linkChanged || $groupChanged || $assetsChanged) {
            $this->sla->onPriorityChanged($ticket, $ticket->priority, $now, $contractOverride);
        }

        // --- Status and workflow -----------------------------------------
        $requestedStatus = null;
        if (array_key_exists('status', $changes)) {
            $value = $this->requireString($changes['status'], 'status', 'Status', $errors);
            if ($value !== null) {
                if (!$this->config->isKnownStatus($value)) {
                    $errors['status'] = 'Select a valid status.';
                } else {
                    $requestedStatus = $value;
                }
            }
        }

        $oldStatus = $old->status;
        $targetStatus = $oldStatus;
        if ($requestedStatus !== null && $requestedStatus !== $oldStatus) {
            if (!$this->config->canTransition($oldStatus, $requestedStatus)) {
                $errors['status'] = sprintf(
                    'An incident cannot move from %s to %s.',
                    $this->config->statusLabel($oldStatus),
                    $this->config->statusLabel($requestedStatus)
                );
            } else {
                $targetStatus = $requestedStatus;
            }
        } elseif ($oldStatus === 'new' && ($assigneeChanged || $groupChanged) && ($ticket->assigneeId !== null || $ticket->groupId !== null)) {
            // Assigning a New incident moves it to Assigned automatically.
            $targetStatus = 'assigned';
        }

        $reopened = in_array($oldStatus, ['resolved', 'closed'], true) && $targetStatus === 'in_progress';
        $newResolutionCode = $ticket->resolutionCode;
        $newResolutionNotes = $ticket->resolutionNotes;

        if (in_array($targetStatus, ['resolved', 'closed'], true)) {
            if (array_key_exists('resolutionCode', $changes)) {
                $newResolutionCode = $changes['resolutionCode'] === null ? null : (is_string($changes['resolutionCode']) ? $changes['resolutionCode'] : '');
                if ($newResolutionCode === '') {
                    $newResolutionCode = null;
                }
            }
            if ($newResolutionCode === null) {
                $errors['resolutionCode'] = 'Select a resolution code.';
            } elseif ($this->config->resolutionCode($newResolutionCode) === null) {
                $errors['resolutionCode'] = 'Select a valid resolution code.';
            }

            if (array_key_exists('resolutionNotes', $changes)) {
                $newResolutionNotes = $changes['resolutionNotes'] === null ? null : (is_string($changes['resolutionNotes']) ? trim($changes['resolutionNotes']) : '');
                if ($newResolutionNotes === '') {
                    $newResolutionNotes = null;
                }
            }
            if (!is_string($newResolutionNotes) || mb_strlen(trim($newResolutionNotes)) < 5) {
                $errors['resolutionNotes'] = 'Enter resolution notes (at least 5 characters).';
            } elseif (mb_strlen($newResolutionNotes) > 4000) {
                $errors['resolutionNotes'] = 'Resolution notes must be 4000 characters or fewer.';
            }
        }

        $statusChanged = $targetStatus !== $oldStatus;
        if ($statusChanged) {
            $ticket->status = $targetStatus;
            $this->sla->onTransition($ticket, $oldStatus, $targetStatus, $now);

            if ($reopened) {
                $ticket->resolvedAt = null;
                $ticket->closedAt = null;
                $ticket->resolutionCode = null;
                $ticket->resolutionNotes = null;
                if ($ticket->majorIncident && $ticket->majorStatus === 'resolved') {
                    $ticket->majorStatus = 'monitoring';
                }
                $this->addEvent(
                    $ticket,
                    'reopened',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_PUBLIC,
                    sprintf('Incident reopened (was %s). Resolution cleared and the resolution SLA clock resumed.', $this->config->statusLabel($oldStatus)),
                    ['from' => $oldStatus, 'to' => $targetStatus],
                    $now
                );
            } elseif ($targetStatus === 'resolved') {
                if ($ticket->majorIncident) {
                    $ticket->majorStatus = 'resolved';
                }
                $ticket->resolvedAt = $now;
                $ticket->closedAt = null;
                $ticket->resolutionCode = $newResolutionCode;
                $ticket->resolutionNotes = $newResolutionNotes;
                $this->addEvent(
                    $ticket,
                    'resolved',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_PUBLIC,
                    sprintf('Incident resolved with code: %s.', $this->config->resolutionCodeLabel($newResolutionCode) ?? 'Resolved'),
                    ['resolutionCode' => $newResolutionCode, 'from' => $oldStatus, 'to' => $targetStatus],
                    $now
                );
            } elseif ($targetStatus === 'closed') {
                if ($ticket->majorIncident) {
                    $ticket->majorStatus = 'resolved';
                }
                $ticket->closedAt = $now;
                $ticket->resolutionCode = $newResolutionCode;
                $ticket->resolutionNotes = $newResolutionNotes;
                $this->addEvent(
                    $ticket,
                    'closed',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_PUBLIC,
                    'Incident closed.',
                    ['from' => $oldStatus, 'to' => $targetStatus],
                    $now
                );
            } elseif ($targetStatus === 'cancelled') {
                $ticket->resolvedAt = null;
                $ticket->closedAt = $now;
                $ticket->resolutionCode = null;
                $ticket->resolutionNotes = null;
                $this->addEvent(
                    $ticket,
                    'cancelled',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_PUBLIC,
                    sprintf('Incident cancelled (was %s).', $this->config->statusLabel($oldStatus)),
                    ['from' => $oldStatus, 'to' => $targetStatus],
                    $now
                );
            } else {
                $this->addEvent(
                    $ticket,
                    'status_changed',
                    $ctx,
                    TimelineEventDTO::VISIBILITY_PUBLIC,
                    sprintf('Status changed from %s to %s.', $this->config->statusLabel($oldStatus), $this->config->statusLabel($targetStatus)),
                    ['from' => $oldStatus, 'to' => $targetStatus],
                    $now
                );
            }
        } elseif (in_array($targetStatus, ['resolved', 'closed'], true)) {
            // Resolution details can be corrected while Resolved or Closed.
            $resolutionChanged = $newResolutionCode !== $old->resolutionCode || $newResolutionNotes !== $old->resolutionNotes;
            if ($resolutionChanged && !isset($errors['resolutionCode']) && !isset($errors['resolutionNotes'])) {
                $ticket->resolutionCode = $newResolutionCode;
                $ticket->resolutionNotes = $newResolutionNotes;
                $this->addEvent($ticket, 'field_changed', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Resolution details updated.', ['field' => 'resolution'], $now);
            }
        }

        if (array_key_exists('projectId', $changes) || array_key_exists('workItemId', $changes)) {
            $projectId = array_key_exists('projectId', $changes) ? (is_string($changes['projectId']) && trim($changes['projectId']) !== '' ? trim($changes['projectId']) : null) : $ticket->projectId;
            $workItemId = array_key_exists('workItemId', $changes) ? (is_string($changes['workItemId']) && trim($changes['workItemId']) !== '' ? trim($changes['workItemId']) : null) : $ticket->workItemId;
            if (!isset($errors['projectId']) && !isset($errors['workItemId'])) {
                $this->applyProjectPointer($ctx, $ticket, $projectId, $workItemId, $old->projectId, $old->workItemId, $errors);
                if (!isset($errors['projectId']) && !isset($errors['workItemId']) && ($ticket->projectId !== $old->projectId || $ticket->workItemId !== $old->workItemId)) {
                    $this->addEvent($ticket, 'project_pointer_changed', $ctx, TimelineEventDTO::VISIBILITY_INTERNAL, 'Project pointer updated.', ['projectId' => $ticket->projectId, 'workItemId' => $ticket->workItemId], $now);
                }
            }
        }

        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        if ($ticket->toArray() === $old->toArray()) {
            return $this->detailFor($ctx, $ticket->id);
        }

        // --- Requester notification on public status changes --------------
        $feedbackToken = null;
        if ($statusChanged && in_array($targetStatus, ['resolved', 'closed'], true) && $this->feedback !== null) {
            $ensured = $this->feedback->ensureForTicket($ticket);
            $feedbackToken = $this->feedback->tokenFor($ensured['feedback']);
        }
        if ($statusChanged) {
            if ($ticket->requester->notifyRequester) {
                $message = $this->notifications->queue($ticket, $ctx->tenant, 'status_changed', [
                    'toStatus' => $targetStatus,
                    'reopened' => $reopened,
                    'feedbackToken' => $feedbackToken,
                ]);
                if ($message !== null) {
                    $ticket->events[] = $this->notificationEvent($message, 'status_changed');
                }
            } else {
                $this->addEvent(
                    $ticket,
                    'notification_skipped',
                    null,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    'No email sent: the requester is not subscribed to update emails.',
                    ['kind' => 'status_changed'],
                    $now
                );
            }
        }

        // Staff notification for status / assignment / support group changes.
        $agentEventParts = [];
        if ($statusChanged) {
            $agentEventParts[] = sprintf(
                'Status changed from %s to %s.',
                $this->config->statusLabel($oldStatus),
                $this->config->statusLabel($targetStatus)
            );
        }
        if ($assigneeChanged) {
            $agentEventParts[] = 'Incident assignment changed.';
        }
        if ($groupChanged) {
            $agentEventParts[] = 'Support group changed.';
        }
        if ($agentEventParts !== []) {
            $this->queueAgentNotification(
                $ticket,
                $ctx,
                'agent_update',
                implode(' ', $agentEventParts),
                $ctx->user->id
            );
        }

        $ticket->version = $old->version + 1;
        $ticket->updatedAt = $now;
        $this->tickets->save($ticket);
        if ($statusChanged) {
            $requesterId = $this->requesterUserId($ticket);
            if ($requesterId !== null) {
                $this->notifyTicketRecipients($ticket, $ctx, 'ticket_status', [$requesterId], 'ticket:' . $ticket->id . ':status:' . $ticket->version, [
                    'status' => $targetStatus,
                    'fromStatus' => $oldStatus,
                    'toStatus' => $targetStatus,
                ]);
            }
        }
        if ($assigneeChanged || $groupChanged) {
            $this->notifyTicketAssignment($ticket, $ctx, 'updated', false, $assigneeChanged, $groupChanged);
        }
        $eventType = $statusChanged && $targetStatus === 'closed' ? 'ticket.closed' : 'ticket.updated';
        $this->publishDomainEvent($ctx, 'tiny_tickets', $eventType, [
            'ticketId' => $ticket->id,
            'reference' => $ticket->number,
            'status' => $ticket->status,
            'previousStatus' => $oldStatus,
            'version' => $ticket->version,
        ], $eventType . ':' . $ticket->id . ':' . $ticket->version);
        if ($statusChanged) {
            $this->publishDomainEvent($ctx, 'tiny_tickets', 'ticket.status_changed', [
                'ticketId' => $ticket->id,
                'reference' => $ticket->number,
                'fromStatus' => $oldStatus,
                'toStatus' => $ticket->status,
                'status' => $ticket->status,
                'version' => $ticket->version,
            ], 'ticket.status_changed:' . $ticket->id . ':' . $ticket->version);
        }

        if ($statusChanged && in_array($targetStatus, ['resolved', 'closed'], true) && $this->pirs !== null) {
            $freshTicket = $this->tickets->find($ctx->tenant->id, $ticket->id);
            if ($freshTicket !== null) {
                $this->pirs->ensureDraftForTicket($freshTicket, $ctx);
            }
        }

        return $this->detailFor($ctx, $ticket->id);
    }

    /**
     * Add a public reply or internal note. A requester's public reply on a
     * Resolved or Closed incident automatically reopens it.
     *
     * @return array<string, mixed> detail DTO
     */
    public function addComment(AuthContextDTO $ctx, string $id, array $input): array
    {
        $ticket = $this->findAccessible($ctx, $id);
        if ($ticket->archived) throw HttpException::conflict('Archived incidents are read-only.', 'record_archived');
        if ($ticket->status === 'cancelled') {
            throw HttpException::conflict('Cancelled incidents cannot receive new comments.', 'ticket_cancelled');
        }

        $errors = [];
        $visibility = Input::str($input, 'visibility', 'public') ?? 'public';
        if (!in_array($visibility, [CommentDTO::VISIBILITY_PUBLIC, CommentDTO::VISIBILITY_INTERNAL], true)) {
            $errors['visibility'] = 'Select a valid visibility.';
        }
        $isInternal = $visibility === CommentDTO::VISIBILITY_INTERNAL;
        if ($isInternal && !$this->allows($ctx, 'app:tiny_tickets:tickets.commentInternal')) {
            throw HttpException::forbidden('You do not have permission to add internal notes.');
        }

        $rawBody = $input['body'] ?? '';
        $body = is_string($rawBody) ? trim($rawBody) : '';
        if ($body === '') {
            $errors['body'] = 'Enter a message.';
        } elseif (mb_strlen($body) > 5000) {
            $errors['body'] = 'A comment must be 5000 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $now = Dates::now();
        $oldStatus = $ticket->status;
        $staff = $this->allows($ctx, 'app:tiny_tickets:tickets.update') && $this->canWorkTicket($ctx, $ticket);
        if ($isInternal && !$staff) {
            throw HttpException::forbidden('You do not have permission to add internal notes to this incident.');
        }
        $viaEmail = !$isInternal && $staff && Input::bool($input['viaEmail'] ?? false, false);
        $autoReopened = false;

        if (!$staff && !$isInternal && $ticket->isReopenable()) {
            $ticket->status = 'in_progress';
            $this->sla->onTransition($ticket, $oldStatus, 'in_progress', $now);
            $ticket->resolvedAt = null;
            $ticket->closedAt = null;
            $ticket->resolutionCode = null;
            $ticket->resolutionNotes = null;
            $autoReopened = true;
            $this->addEvent(
                $ticket,
                'reopened',
                $ctx,
                TimelineEventDTO::VISIBILITY_PUBLIC,
                sprintf('Incident reopened automatically by the requester\'s reply (was %s).', $this->config->statusLabel($oldStatus)),
                ['from' => $oldStatus, 'to' => 'in_progress', 'automatic' => true],
                $now
            );
        }

        if (!$isInternal && $staff) {
            $this->sla->recordFirstResponse($ticket, $now);
        }

        $comment = new CommentDTO(
            id: Ids::new('cmt'),
            authorId: $ctx->user->id,
            authorName: $ctx->user->name,
            authorRole: $ctx->user->primaryRole(),
            body: $body,
            visibility: $visibility,
            createdAt: $now,
            viaEmail: $viaEmail,
        );
        $ticket->comments[] = $comment;

        $this->addEvent(
            $ticket,
            'comment_added',
            $ctx,
            $isInternal ? TimelineEventDTO::VISIBILITY_INTERNAL : TimelineEventDTO::VISIBILITY_PUBLIC,
            $isInternal ? 'Internal note added.' : 'Public reply added.',
            ['commentId' => $comment->id, 'visibility' => $visibility],
            $now
        );

        // Never email internal notes. Customer replies are only emailed when a
        // staff public reply is explicitly marked as via email.
        $isOwnReply = strtolower($ctx->user->email) === strtolower($ticket->requester->email);
        if (!$isInternal && !$isOwnReply && $staff) {
            if (!$viaEmail) {
                $this->addEvent(
                    $ticket,
                    'notification_skipped',
                    null,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    'No customer email sent: the reply was not marked as via email.',
                    ['kind' => 'comment', 'viaEmail' => false],
                    $now
                );
            } elseif ($ticket->requester->notifyRequester) {
                $message = $this->notifications->queue($ticket, $ctx->tenant, 'comment', ['commentBody' => $body]);
                if ($message !== null) {
                    $ticket->events[] = $this->notificationEvent($message, 'comment');
                } else {
                    $this->addEvent(
                        $ticket,
                        'notification_skipped',
                        null,
                        TimelineEventDTO::VISIBILITY_INTERNAL,
                        'No email sent: the requester has no valid notification address.',
                        ['kind' => 'comment'],
                        $now
                    );
                }
            } else {
                $this->addEvent(
                    $ticket,
                    'notification_skipped',
                    null,
                    TimelineEventDTO::VISIBILITY_INTERNAL,
                    'No email sent: the requester is not subscribed to update emails.',
                    ['kind' => 'comment'],
                    $now
                );
            }
        }

        // Staff notification for new public replies (generic pointer only).
        // Internal notes are never emailed, even as a pointer notification.
        if (!$isInternal) {
            $this->queueAgentNotification(
                $ticket,
                $ctx,
                'agent_update',
                'A new public reply was added to the incident.',
                $ctx->user->id
            );
        }

        $ticket->version++;
        $ticket->updatedAt = $now;
        $this->tickets->save($ticket);
        if (!$isInternal) {
            $requesterId = $this->requesterUserId($ticket);
            if ($requesterId !== null) {
                $this->notifyTicketRecipients($ticket, $ctx, 'ticket_reply', [$requesterId], 'ticket:' . $ticket->id . ':reply:' . $comment->id . ':requester', [
                    'status' => $ticket->status,
                ]);
            }
            $staffIds = $this->ticketStaffRecipientIds($ticket, $ctx->user->id);
            if ($staffIds !== []) {
                $this->notifyTicketRecipients($ticket, $ctx, 'ticket_reply', $staffIds, 'ticket:' . $ticket->id . ':reply:' . $comment->id . ':staff', [
                    'status' => $ticket->status,
                ]);
            }
        }
        $this->publishDomainEvent($ctx, 'tiny_tickets', 'ticket.updated', [
            'ticketId' => $ticket->id,
            'reference' => $ticket->number,
            'status' => $ticket->status,
            'version' => $ticket->version,
            'commentId' => $comment->id,
            'visibility' => $visibility,
        ], 'ticket.comment:' . $comment->id);
        $this->publishDomainEvent($ctx, 'tiny_tickets', 'ticket.comment_added', [
            'ticketId' => $ticket->id,
            'reference' => $ticket->number,
            'status' => $ticket->status,
            'version' => $ticket->version,
            'commentId' => $comment->id,
            'visibility' => $visibility,
        ], 'ticket.comment_added:' . $comment->id);

        return $this->detailFor($ctx, $ticket->id);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Fresh detail view of an incident the caller has just created or changed.
     * This deliberately bypasses the read-scope check: an agent who logs an
     * incident on behalf of someone else keeps the response even if routing
     * sends it to another team's queue.
     *
     * @return array<string, mixed>
     */
    private function detailFor(AuthContextDTO $ctx, string $ticketId): array
    {
        $fresh = $this->tickets->find($ctx->tenant->id, $ticketId);
        if ($fresh === null) {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        $detail = $this->decorateDetail($this->transformer->toApi($fresh, $ctx, $this->buildRefs($ctx->tenant->id)), $ctx, $fresh->id);
        return $this->withTicketAccess($detail, $ctx, $fresh);
    }

    /**
     * Add post-closure feedback and PIR summaries for staff detail views.
     *
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function decorateDetail(array $detail, AuthContextDTO $ctx, string $ticketId): array
    {
        if (!$this->allowsAny($ctx, ['app:tiny_tickets:tickets.update', 'app:tiny_tickets:tickets.viewAll'])) {
            return $detail;
        }
        if ($this->feedback !== null) {
            $feedback = $this->feedback->forTicket($ctx->tenant->id, $ticketId);
            if ($feedback !== null) {
                $detail['feedback'] = [
                    'id' => $feedback->id,
                    'status' => $feedback->status,
                    'score' => $feedback->score,
                    'resolved' => $feedback->resolved,
                    'comment' => $feedback->comment,
                    'consentContact' => $feedback->consentContact,
                    'submittedAt' => $feedback->submittedAt,
                    'expiresAt' => $feedback->expiresAt,
                ];
            }
        }
        if ($this->pirs !== null) {
            $pir = $this->pirs->findForTicket($ctx->tenant->id, $ticketId);
            if ($pir !== null) {
                $detail['pir'] = ['id' => $pir->id, 'status' => $pir->status, 'title' => $pir->title];
            }
        }
        return $detail;
    }

    private function findAccessible(AuthContextDTO $ctx, string $id): TicketDTO
    {
        $ticket = $this->tickets->find($ctx->tenant->id, $id);
        if ($ticket === null || !$this->canViewTicket($ctx, $ticket)) {
            throw HttpException::notFound('Incident not found.', 'ticket_not_found');
        }
        return $ticket;
    }

    private function canViewTicket(AuthContextDTO $ctx, TicketDTO $ticket): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        return $this->authorization->can($ctx, 'incident', 'read', IncidentPolicies::ticketObject($ticket));
    }

    private function canWorkTicket(AuthContextDTO $ctx, TicketDTO $ticket): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        return $this->authorization->can($ctx, 'incident', 'update', IncidentPolicies::ticketObject($ticket));
    }

    private function isRequesterEmail(AuthContextDTO $ctx, TicketDTO $ticket): bool
    {
        return strtolower($ticket->requester->email) === strtolower($ctx->user->email);
    }

    /** @param array<string, mixed> $params */
    private function buildFilter(AuthContextDTO $ctx, array $params): TicketFilterDTO
    {
        $scope = 'own';
        $groupIds = $ctx->user->groupIds;
        $assetScopeIds = [];
        if ($ctx->tenantCan('app:tiny_tickets:tickets.viewAll')) {
            $scope = 'all';
        } elseif ($ctx->canAny(['app:tiny_tickets:tickets.viewAll', 'app:tiny_tickets:tickets.viewGroup', 'app:tiny_tickets:tickets.update'])) {
            $scope = 'agent';
            $groupScopePermissions = ['app:tiny_tickets:tickets.viewAll', 'app:tiny_tickets:tickets.viewGroup', 'app:tiny_tickets:tickets.update'];
            $groupIds = array_values(array_unique(array_merge($groupIds, $ctx->scopedQueueIds($groupScopePermissions))));
            $assetScopeIds = $ctx->scopedCiIds($groupScopePermissions);
        }

        $status = is_string($params['status'] ?? null) ? trim((string) $params['status']) : '';
        if (!$this->config->isKnownStatus($status)) {
            $status = '';
        }
        $statuses = [];
        $rawStatuses = $params['statuses'] ?? [];
        if (is_string($rawStatuses)) $rawStatuses = array_filter(array_map('trim', explode(',', $rawStatuses)));
        if (is_array($rawStatuses)) {
            foreach ($rawStatuses as $candidate) {
                if (is_string($candidate) && $this->config->isKnownStatus($candidate) && !in_array($candidate, $statuses, true)) $statuses[] = $candidate;
            }
        }
        $filterGroupIds = [];
        $rawGroupIds = $params['groupIds'] ?? [];
        if (is_string($rawGroupIds)) $rawGroupIds = array_filter(array_map('trim', explode(',', $rawGroupIds)));
        if (is_array($rawGroupIds)) {
            foreach ($rawGroupIds as $candidate) {
                if (is_string($candidate) && $candidate !== '' && !in_array($candidate, $filterGroupIds, true)) $filterGroupIds[] = $candidate;
            }
        }
        $priority = is_string($params['priority'] ?? null) ? trim((string) $params['priority']) : '';
        if ($this->config->priority($priority) === null) {
            $priority = '';
        }
        $category = is_string($params['category'] ?? null) ? trim((string) $params['category']) : '';
        if ($this->config->category($category) === null) {
            $category = '';
        }
        $groupId = is_string($params['groupId'] ?? null) ? trim((string) $params['groupId']) : '';
        $assigneeId = is_string($params['assigneeId'] ?? null) ? trim((string) $params['assigneeId']) : '';
        if ($assigneeId === 'me') {
            $assigneeId = $ctx->user->id;
        }
        $assetId = is_string($params['assetId'] ?? null) ? trim((string) $params['assetId']) : '';
        $search = is_string($params['search'] ?? null) ? trim((string) $params['search']) : '';
        if (mb_strlen($search) > 200) {
            throw HttpException::validation(['search' => 'Search text must be 200 characters or fewer.']);
        }
        $openedBy = is_string($params['openedBy'] ?? null) ? trim((string) $params['openedBy']) : '';
        $archivedParam = is_string($params['archived'] ?? null) ? strtolower(trim((string) $params['archived'])) : '';
        if ($archivedParam !== '' && !in_array($archivedParam, ['exclude', 'include', 'only'], true)) {
            throw HttpException::validation(['archived' => 'Archived scope must be exclude, include or only.']);
        }
        $archiveScope = in_array($archivedParam, ['include', 'only'], true) ? $archivedParam : 'exclude';
        $dateFrom = $this->searchDateBound($params['from'] ?? null, false);
        $dateTo = $this->searchDateBound($params['to'] ?? null, true);
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw HttpException::validation(['from' => 'The from date must not be after the to date.']);
        }
        $exactLookup = $search !== '' && $this->isExactTicketLookup($search);
        if ($exactLookup && $archiveScope === 'exclude') {
            // Indexed reference/id lookup resolves active and archived partitions.
            $archiveScope = 'include';
        }
        $searchSince = null;
        if ($search !== '' && !$exactLookup) {
            if ($archiveScope !== 'exclude' && ($dateFrom === null || $dateTo === null)) {
                throw HttpException::validation(['from' => 'Archived text search requires bounded from and to dates.']);
            }
            if (($dateFrom === null) !== ($dateTo === null)) {
                throw HttpException::validation(['from' => 'Historical text search requires both from and to dates.']);
            }
            if ($dateFrom !== null && $dateTo !== null) {
                $maxRange = $this->config->searchMaxRangeDays() * 86400;
                if (strtotime($dateTo) - strtotime($dateFrom) > $maxRange) {
                    throw HttpException::validation(['from' => 'The search date range must not exceed ' . $this->config->searchMaxRangeDays() . ' days.']);
                }
            } else {
                $searchSince = Dates::addSeconds(Dates::now(), -$this->config->searchRecentDays() * 86400);
            }
        }
        $sort = is_string($params['sort'] ?? null) && $params['sort'] !== '' ? (string) $params['sort'] : 'updatedAt';
        $order = is_string($params['order'] ?? null) && strtolower((string) $params['order']) === 'asc' ? 'asc' : 'desc';

        return new TicketFilterDTO(
            tenantId: $ctx->tenant->id,
            scope: $scope,
            userId: $ctx->user->id,
            userEmail: $ctx->user->email,
            groupIds: $groupIds,
            status: $status !== '' ? $status : null,
            priority: $priority !== '' ? $priority : null,
            category: $category !== '' ? $category : null,
            groupId: $groupId !== '' ? $groupId : null,
            assetId: $assetId !== '' ? $assetId : null,
            assigneeId: $assigneeId !== '' ? $assigneeId : null,
            unassigned: Input::bool($params['unassigned'] ?? false, false),
            majorIncident: Input::bool($params['majorIncident'] ?? false, false),
            search: $search !== '' ? $search : null,
            sort: $sort,
            order: $order,
            assetScopeIds: $assetScopeIds,
            reportedById: $openedBy === 'me' ? $ctx->user->id : null,
            archiveScope: $archiveScope,
            statuses: $statuses,
            filterGroupIds: $filterGroupIds,
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            searchSince: $searchSince,
            exactLookup: $exactLookup,
        );
    }

    /** Exact ticket reference or id lookups use indexed active/archive paths across all boundaries. */
    private function isExactTicketLookup(string $search): bool
    {
        $app = $this->config->get('app', []);
        $prefix = is_array($app) ? (string) ($app['ticketPrefix'] ?? 'INC-') : 'INC-';
        $pattern = '/^(?:' . preg_quote($prefix, '/') . '\d+|tkt_[A-Za-z0-9]+)$/i';
        return preg_match($pattern, $search) === 1;
    }

    /** Parse an optional YYYY-MM-DD or ISO timestamp search bound into a UTC timestamp. */
    private function searchDateBound(mixed $value, bool $endOfDay): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $raw = trim($value);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) === 1) {
            if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw HttpException::validation([$endOfDay ? 'to' : 'from' => 'Enter a valid date in YYYY-MM-DD format.']);
            }
            return $raw . ($endOfDay ? 'T23:59:59.999Z' : 'T00:00:00.000Z');
        }
        if (Dates::isIso($raw)) {
            return Dates::normalize($raw);
        }
        throw HttpException::validation([$endOfDay ? 'to' : 'from' => 'Enter a valid date in YYYY-MM-DD format.']);
    }

    /**
     * @return array{
     *   groupsById:array<string,\TinyTickets\Dto\GroupDTO>,
     *   usersById:array<string,\TinyTickets\Dto\UserDTO>,
     *   assetsById:array<string,\TinyTickets\Dto\AssetDTO>
     * }
     */
    private function buildRefs(string $tenantId): array
    {
        $groupsById = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groupsById[$group->id] = $group;
        }
        $usersById = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $usersById[$user->id] = $user;
        }
        $assetsById = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        return ['groupsById' => $groupsById, 'usersById' => $usersById, 'assetsById' => $assetsById];
    }

    /**
     * Validate linked configuration items. All ids must exist in the tenant;
     * decommissioned CIs cannot be newly linked (existing links may be kept).
     *
     * @param string[] $proposedIds
     * @param string[] $existingIds
     * @return array<string, string>
     */
    /**
     * Validate and assign the one-way pointer from an incident to a project
     * (and optionally a work item) explaining why the delivery work exists.
     *
     * @param array<string, string> $errors
     */
    private function applyProjectPointer(AuthContextDTO $ctx, TicketDTO $ticket, ?string $projectId, ?string $workItemId, mixed $oldProjectId, mixed $oldWorkItemId, array &$errors): void
    {
        $projectId = $projectId !== null && trim($projectId) !== '' ? trim($projectId) : null;
        $workItemId = $workItemId !== null && trim($workItemId) !== '' ? trim($workItemId) : null;
        if ($projectId !== null && $this->projectReferences !== null && !$this->projectReferences->projectExists($ctx->tenant->id, $projectId)) {
            $errors['projectId'] = 'Select a project from this tenant.';
            return;
        }
        if ($workItemId !== null && $this->projectReferences !== null) {
            $itemProjectId = $this->projectReferences->workItemProjectId($ctx->tenant->id, $workItemId);
            if ($itemProjectId === null) {
                $errors['workItemId'] = 'Select a project work item from this tenant.';
                return;
            }
            if ($projectId !== null && $itemProjectId !== $projectId) {
                $errors['workItemId'] = 'The selected work item does not belong to the selected project.';
                return;
            }
            if ($projectId === null) {
                $projectId = $itemProjectId;
            }
        }
        $ticket->projectId = $projectId;
        $ticket->workItemId = $projectId === null ? null : $workItemId;
    }

    private function validateAssetIds(array $proposedIds, array $existingIds, string $tenantId): array
    {
        foreach ($proposedIds as $assetId) {
            $asset = $this->assets->find($tenantId, $assetId);
            if ($asset === null) {
                return ['assetIds' => 'One or more selected configuration items do not exist in this tenant.'];
            }
            if ($asset->isDecommissioned() && !in_array($assetId, $existingIds, true)) {
                return ['assetIds' => 'Decommissioned configuration items cannot be linked to an incident.'];
            }
        }
        return [];
    }

    /** @param string[] $a @param string[] $b */
    private function assetIdListsDiffer(array $a, array $b): bool
    {
        $left = array_values(array_unique($a));
        $right = array_values(array_unique($b));
        sort($left);
        sort($right);
        return $left !== $right;
    }

    /**
     * Record a staff-visible audit event when CI links change.
     *
     * @param string[] $added
     * @param string[] $removed
     */
    private function addAssetLinkEvent(TicketDTO $ticket, AuthContextDTO $ctx, array $added, array $removed, string $at): void
    {
        $parts = [];
        if ($added !== []) {
            $parts[] = 'linked ' . implode(', ', $this->describeAssets($added, $ticket->tenantId));
        }
        if ($removed !== []) {
            $parts[] = 'unlinked ' . implode(', ', $this->describeAssets($removed, $ticket->tenantId));
        }
        if ($parts === []) {
            return;
        }
        $this->addEvent(
            $ticket,
            'ci_links_changed',
            $ctx,
            TimelineEventDTO::VISIBILITY_INTERNAL,
            'Configuration items updated: ' . implode('; ', $parts) . '.',
            ['assetIds' => array_values($ticket->assetIds), 'added' => array_values($added), 'removed' => array_values($removed)],
            $at
        );
    }

    /**
     * @param string[] $assetIds
     * @return string[] e.g. ["CI-000001 Payroll Service"]
     */
    private function describeAssets(array $assetIds, string $tenantId): array
    {
        $names = [];
        foreach ($assetIds as $assetId) {
            $asset = $this->assets->find($tenantId, $assetId);
            $names[] = $asset !== null ? sprintf('%s %s', $asset->ciNumber, $asset->name) : $assetId;
        }
        return $names;
    }

    /** @return array<string, string> */
    private function validateNewTicket(TicketDTO $ticket): array
    {
        $errors = [];
        if (mb_strlen($ticket->title) < 5 || mb_strlen($ticket->title) > 160) {
            $errors['title'] = 'Summary must be between 5 and 160 characters.';
        }
        if (mb_strlen($ticket->description) < 10 || mb_strlen($ticket->description) > 5000) {
            $errors['description'] = 'Description must be between 10 and 5000 characters.';
        }
        if (mb_strlen($ticket->requester->name) < 2 || mb_strlen($ticket->requester->name) > 100) {
            $errors['requesterName'] = 'Requester name must be between 2 and 100 characters.';
        }
        if (!Input::isEmail($ticket->requester->email)) {
            $errors['requesterEmail'] = 'Enter a valid requester email address.';
        }
        if ($ticket->requester->phone !== null && mb_strlen($ticket->requester->phone) > 60) {
            $errors['requesterPhone'] = 'Requester phone must be 60 characters or fewer.';
        }
        if ($ticket->requester->location !== null && mb_strlen($ticket->requester->location) > 120) {
            $errors['requesterLocation'] = 'Requester location must be 120 characters or fewer.';
        }
        if ($ticket->requester->jobTitle !== null && mb_strlen($ticket->requester->jobTitle) > 100) {
            $errors['requesterJobTitle'] = 'Requester job title must be 100 characters or fewer.';
        }
        if ($this->config->category($ticket->category) === null && !($this->categories?->isValid($ticket->tenantId, 'incident', $ticket->category) ?? false)) {
            $errors['category'] = 'Select a valid category.';
        } elseif ($ticket->subcategory !== null && $this->config->subcategory($ticket->category, $ticket->subcategory) === null) {
            $errors['subcategory'] = 'Select a subcategory that belongs to the chosen category.';
        }
        if (!$this->config->isKnownImpact($ticket->impact)) {
            $errors['impact'] = 'Select a valid impact.';
        }
        if (!$this->config->isKnownUrgency($ticket->urgency)) {
            $errors['urgency'] = 'Select a valid urgency.';
        }
        if ($this->config->channel($ticket->channel) === null) {
            $errors['channel'] = 'Select a valid channel.';
        }
        return $errors;
    }

    private function requireString(mixed $value, string $field, string $label, array &$errors): ?string
    {
        if (!is_string($value)) {
            $errors[$field] = $label . ' must be text.';
            return null;
        }
        return trim($value);
    }

    private function userCanBeAssigned(\TinyTickets\Dto\UserDTO $user): bool
    {
        $permissions = $this->config->permissionsForRoles($user->roles);
        return in_array('*', $permissions, true) || in_array('app:tiny_tickets:tickets.update', $permissions, true);
    }

    private function addEvent(
        TicketDTO $ticket,
        string $type,
        ?AuthContextDTO $actor,
        string $visibility,
        string $message,
        array $meta = [],
        ?string $at = null,
    ): void {
        $ticket->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: $type,
            at: $at ?? Dates::now(),
            actorId: $actor?->user->id,
            actorName: $actor?->user->name ?? 'System',
            visibility: $visibility,
            message: $message,
            meta: $meta,
        );
    }

    private function notificationEvent(OutboxMessageDTO $message, string $kind): TimelineEventDTO
    {
        $recipient = Html::maskEmail($message->toEmail);
        if ($message->status === OutboxMessageDTO::STATUS_SENT) {
            $type = 'notification_sent';
            $messageText = sprintf('Update email sent to %s via %s.', $recipient, $message->transport ?? 'agent');
        } elseif (in_array($message->status, [OutboxMessageDTO::STATUS_QUEUED, OutboxMessageDTO::STATUS_LEASED], true)) {
            $type = 'notification_queued';
            $messageText = sprintf('Update email queued for %s.', $recipient);
        } else {
            $type = 'notification_failed';
            $messageText = sprintf('Update email to %s failed via %s: %s', $recipient, $message->transport ?? 'agent', $message->error ?? 'delivery failed');
        }

        return new TimelineEventDTO(
            id: Ids::new('evt'),
            type: $type,
            at: Dates::now(),
            actorId: null,
            actorName: 'System',
            visibility: TimelineEventDTO::VISIBILITY_INTERNAL,
            message: $messageText,
            meta: [
                'outboxId' => $message->id,
                'notificationStatus' => $message->status,
                'kind' => $kind,
                'transport' => $message->transport,
            ],
        );
    }

    private function requesterUserId(TicketDTO $ticket): ?string
    {
        $email = strtolower(trim((string) $ticket->requester->email));
        if ($email === '') {
            return null;
        }
        foreach ($this->users->forTenant($ticket->tenantId) as $user) {
            if ($user->active && !$user->apiOnly && strtolower($user->email) === $email) {
                return $user->id;
            }
        }
        return null;
    }

    /** @return string[] */
    private function ticketStaffRecipientIds(TicketDTO $ticket, ?string $excludeUserId = null, bool $includeAssignee = true): array
    {
        $ids = [];
        if ($includeAssignee && $ticket->assigneeId !== null && $ticket->assigneeId !== '' && $ticket->assigneeId !== $excludeUserId) {
            $ids[] = $ticket->assigneeId;
        }
        if ($ticket->groupId !== null && $ticket->groupId !== '') {
            $requesterEmail = strtolower(trim((string) $ticket->requester->email));
            foreach ($this->users->forTenant($ticket->tenantId) as $user) {
                if (!$user->active || $user->apiOnly || $user->id === $excludeUserId) {
                    continue;
                }
                if (strtolower($user->email) === $requesterEmail || !$this->userCanBeAssigned($user)) {
                    continue;
                }
                if ($user->isMemberOf($ticket->groupId)) {
                    $ids[] = $user->id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    private function notifyTicketAssignment(
        TicketDTO $ticket,
        AuthContextDTO $ctx,
        string $event,
        bool $created,
        bool $assigneeChanged = true,
        bool $groupChanged = true,
    ): void {
        if ($this->userNotifications === null) {
            return;
        }
        $version = $created ? (string) $ticket->version : (string) $ticket->version;
        if ($assigneeChanged && $ticket->assigneeId !== null && $ticket->assigneeId !== '') {
            $this->notifyTicketRecipients($ticket, $ctx, 'ticket_assigned', [$ticket->assigneeId], 'ticket:' . $ticket->id . ':' . $event . ':assigned:' . $version, [
                'status' => $ticket->status,
            ]);
        }
        if ($groupChanged && $ticket->groupId !== null && $ticket->groupId !== '') {
            $members = $this->ticketStaffRecipientIds($ticket, $ctx->user->id, false);
            if ($members !== []) {
                $this->notifyTicketRecipients($ticket, $ctx, 'ticket_queue', $members, 'ticket:' . $ticket->id . ':' . $event . ':queue:' . $version, [
                    'status' => $ticket->status,
                ]);
            }
        }
    }

    /** @param string[] $recipientIds @param array<string, mixed> $params */
    private function notifyTicketRecipients(
        TicketDTO $ticket,
        AuthContextDTO $ctx,
        string $type,
        array $recipientIds,
        string $dedupeKey,
        array $params = [],
    ): void {
        if ($recipientIds === []) {
            return;
        }
        $actionHref = UserNotificationService::actionHrefFor('ticket', $ticket->id);
        $safeParams = array_merge(['reference' => $ticket->number, 'status' => $ticket->status], $params);
        if ($this->domainEvents !== null) {
            $this->domainEvents->notify($ctx, 'tiny_tickets', $type, [
                'recipientIds' => $recipientIds,
                'entityType' => 'ticket',
                'entityId' => $ticket->id,
                'reference' => $ticket->number,
                'actionHref' => $actionHref,
                'params' => $safeParams,
                'dedupeKey' => $dedupeKey,
            ]);
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyMany($ticket->tenantId, $recipientIds, [
            'appId' => 'tiny_tickets',
            'type' => $type,
            'entityType' => 'ticket',
            'entityId' => $ticket->id,
            'reference' => $ticket->number,
            'actionHref' => $actionHref,
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'params' => $safeParams,
            'dedupeKey' => $dedupeKey,
        ]);
    }

    private function publishDomainEvent(AuthContextDTO $ctx, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null): void
    {
        if ($this->domainEvents !== null) {
            $this->domainEvents->publish($ctx, $appId, $type, $payload, $idempotencyKey, $correlationId);
            return;
        }
        $this->events?->emit($ctx, $appId, $type, $payload, $idempotencyKey, $correlationId);
    }

    /**
     * Queue one generic pointer email to the current assignee and active
     * members of the incident's support group, excluding the acting user and
     * the requester. Never includes note bodies or resolution details.
     */
    private function queueAgentNotification(TicketDTO $ticket, AuthContextDTO $ctx, string $kind, string $eventText, ?string $excludeUserId = null): void
    {
        if ($ticket->groupId === null && $ticket->assigneeId === null) {
            return;
        }
        $recipients = [];
        foreach ($this->users->forTenant($ticket->tenantId) as $user) {
            if (!$user->active || !Input::isEmail($user->email)) {
                continue;
            }
            if ($excludeUserId !== null && $user->id === $excludeUserId) {
                continue;
            }
            if (strtolower($user->email) === strtolower($ticket->requester->email)) {
                continue;
            }
            if (!$this->userCanBeAssigned($user)) {
                continue;
            }
            $isAssignee = $ticket->assigneeId !== null && $user->id === $ticket->assigneeId;
            $isMember = $ticket->groupId !== null && $user->isMemberOf($ticket->groupId);
            if (!$isAssignee && !$isMember) {
                continue;
            }
            $recipients[strtolower($user->email)] = $user;
        }
        foreach ($recipients as $user) {
            $message = $this->notifications->queue($ticket, $ctx->tenant, $kind, [
                'recipientEmail' => $user->email,
                'recipientName' => $user->name,
                'eventText' => $eventText,
            ]);
            if ($message !== null) {
                $ticket->events[] = $this->notificationEvent($message, $kind);
            }
        }
    }
}
