<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CommentDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Services\SlaService;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Html;
use TinyTickets\Support\ItsmConfig;

/**
 * Transforms TicketDTO aggregates into API view models. Presentation labels,
 * resolved references, SLA state, timeline visibility rules and capability
 * flags are all computed here, so controllers stay thin and the UI never has
 * to know storage details.
 */
final class TicketTransformer
{
    public function __construct(
        private readonly ItsmConfig $config,
        private readonly SlaService $sla,
    ) {
    }

    /**
     * @param array{
     *   groupsById?:array<string,GroupDTO>,
     *   usersById?:array<string,UserDTO>,
     *   assetsById?:array<string,AssetDTO>
     * } $refs
     * @return array<string, mixed>
     */
    public function toListItem(TicketDTO $ticket, array $refs = [], ?string $now = null): array
    {
        $now ??= Dates::now();
        $group = $ticket->groupId !== null ? ($refs['groupsById'][$ticket->groupId] ?? null) : null;
        $assignee = $ticket->assigneeId !== null ? ($refs['usersById'][$ticket->assigneeId] ?? null) : null;
        $assets = $this->assetsSummary($ticket->assetIds, $refs['assetsById'] ?? []);
        $slaState = $this->sla->describe($ticket->sla, $ticket, $now);
        $requesterUserId = null;
        foreach (($refs['usersById'] ?? []) as $refUser) {
            if (strcasecmp($refUser->email, $ticket->requester->email) === 0) {
                $requesterUserId = $refUser->id;
                break;
            }
        }

        return [
            'id' => $ticket->id,
            'number' => $ticket->number,
            'type' => $ticket->type,
            'title' => $ticket->title,
            'status' => $ticket->status,
            'statusLabel' => $this->config->statusLabel($ticket->status),
            'statusColor' => $this->config->statusColor($ticket->status),
            'statusIcon' => $this->config->statusIcon($ticket->status),
            'priority' => $ticket->priority,
            'priorityLabel' => $this->config->priorityLabel($ticket->priority),
            'priorityShortLabel' => $this->config->priorityShortLabel($ticket->priority),
            'priorityColor' => $this->config->priorityColor($ticket->priority),
            'priorityIcon' => $this->config->priorityIcon($ticket->priority),
            'impact' => $ticket->impact,
            'impactLabel' => $this->config->impactLabel($ticket->impact),
            'urgency' => $ticket->urgency,
            'urgencyLabel' => $this->config->urgencyLabel($ticket->urgency),
            'majorIncident' => $ticket->majorIncident,
            'majorStatus' => $ticket->majorStatus,
            'majorIncidentDeclaredAt' => $ticket->majorIncidentDeclaredAt,
            'majorIncidentDeclaredById' => $ticket->majorIncidentDeclaredById,
            'majorIncidentDeclaredByName' => $ticket->majorIncidentDeclaredById !== null ? ($refs['usersById'][$ticket->majorIncidentDeclaredById]->name ?? null) : null,
            'incidentCommanderId' => $ticket->incidentCommanderId,
            'incidentCommanderName' => $ticket->incidentCommanderId !== null ? ($refs['usersById'][$ticket->incidentCommanderId]->name ?? null) : null,
            'commsLeadId' => $ticket->commsLeadId,
            'commsLeadName' => $ticket->commsLeadId !== null ? ($refs['usersById'][$ticket->commsLeadId]->name ?? null) : null,
            'scribeId' => $ticket->scribeId,
            'scribeName' => $ticket->scribeId !== null ? ($refs['usersById'][$ticket->scribeId]->name ?? null) : null,
            'stakeholderSummary' => $ticket->stakeholderSummary,
            'nextUpdateDueAt' => $ticket->nextUpdateDueAt,
            'duplicateOfTicketId' => $ticket->duplicateOfTicketId,
            'category' => $ticket->category,
            'categoryLabel' => $this->config->categoryLabel($ticket->category),
            'subcategory' => $ticket->subcategory,
            'subcategoryLabel' => $this->config->subcategoryLabel($ticket->category, $ticket->subcategory),
            'channel' => $ticket->channel,
            'channelLabel' => $this->config->channelLabel($ticket->channel),
            'channelIcon' => $this->config->channelIcon($ticket->channel),
            'requesterName' => $ticket->requester->name,
            'requesterEmail' => $ticket->requester->email,
            'requesterUserId' => $requesterUserId,
            'requesterPhone' => $ticket->requester->phone,
            'requesterLocation' => $ticket->requester->location,
            'requesterJobTitle' => $ticket->requester->jobTitle,
            'assetIds' => array_values($ticket->assetIds),
            'assets' => $assets,
            'assetCount' => count($assets),
            'customerOrganisationId' => $ticket->customerOrganisationId,
            'customerContactId' => $ticket->customerContactId,
            'siteId' => $ticket->siteId,
            'contractId' => $ticket->contractId,
            'projectId' => $ticket->projectId,
            'workItemId' => $ticket->workItemId,
            'groupId' => $ticket->groupId,
            'groupName' => $group?->name,
            'assigneeId' => $ticket->assigneeId,
            'assigneeName' => $assignee?->name,
            'createdAt' => $ticket->createdAt,
            'updatedAt' => $ticket->updatedAt,
            'resolvedAt' => $ticket->resolvedAt,
            'closedAt' => $ticket->closedAt,
            'version' => $ticket->version,
            'archived' => $ticket->archived,
            'legalHold' => $ticket->legalHold,
            'sla' => $slaState,
        ];
    }

    /**
     * Full detail view for the ticket page, including permission-aware
     * comments, events and merged timeline.
     *
     * @param array{
     *   groupsById?:array<string,GroupDTO>,
     *   usersById?:array<string,UserDTO>,
     *   assetsById?:array<string,AssetDTO>
     * } $refs
     * @return array<string, mixed>
     */
    public function toApi(TicketDTO $ticket, AuthContextDTO $actor, array $refs = [], ?string $now = null): array
    {
        $now ??= Dates::now();
        $data = $this->toListItem($ticket, $refs, $now);
        $assignee = $ticket->assigneeId !== null ? ($refs['usersById'][$ticket->assigneeId] ?? null) : null;
        $canInternal = $actor->can('app:tiny_tickets:tickets.commentInternal');
        $transitions = $this->config->allowedTransitions($ticket->status);
        $notCancelled = $ticket->status !== 'cancelled';

        $statusOptions = array_values(array_unique(array_merge([$ticket->status], $transitions)));

        $comments = [];
        foreach ($ticket->comments as $comment) {
            if ($comment->isInternal() && !$canInternal) {
                continue;
            }
            $comments[] = [
                'id' => $comment->id,
                'authorId' => $comment->authorId,
                'authorName' => $comment->authorName,
                'authorInitials' => Html::initials($comment->authorName),
                'authorRole' => $comment->authorRole,
                'authorRoleLabel' => $this->config->roleLabel($comment->authorRole),
                'body' => $comment->body,
                'visibility' => $comment->visibility,
                'viaEmail' => $comment->viaEmail,
                'createdAt' => $comment->createdAt,
            ];
        }
        usort($comments, static fn (array $a, array $b): int => strcmp($a['createdAt'], $b['createdAt']));

        $events = [];
        $timeline = [];
        $order = 0;
        foreach ($ticket->events as $event) {
            if ($event->visibility !== 'public' && !$canInternal) {
                continue;
            }
            $events[] = [
                'id' => $event->id,
                'type' => $event->type,
                'at' => $event->at,
                'actorId' => $event->actorId,
                'actorName' => $event->actorName,
                'visibility' => $event->visibility,
                'message' => $event->message,
                'meta' => $event->meta,
            ];
            if ($event->type !== 'comment_added') {
                $timeline[] = [
                    'id' => $event->id,
                    'kind' => 'event',
                    'type' => $event->type,
                    'at' => $event->at,
                    'actorId' => $event->actorId,
                    'actorName' => $event->actorName,
                    'actorInitials' => $event->actorName !== null ? Html::initials($event->actorName) : null,
                    'visibility' => $event->visibility,
                    'message' => $event->message,
                    'body' => null,
                    'meta' => $event->meta,
                    '_order' => $order++,
                ];
            }
        }
        foreach ($comments as $comment) {
            $timeline[] = [
                'id' => $comment['id'],
                'kind' => 'comment',
                'type' => 'comment_' . $comment['visibility'],
                'actorId' => $comment['authorId'],
                'at' => $comment['createdAt'],
                'actorId' => $comment['authorId'],
                'actorName' => $comment['authorName'],
                'actorInitials' => $comment['authorInitials'],
                'actorRole' => $comment['authorRole'],
                'actorRoleLabel' => $comment['authorRoleLabel'],
                'visibility' => $comment['visibility'],
                'message' => null,
                'body' => $comment['body'],
                'meta' => [],
                '_order' => 1_000_000 + $order++,
            ];
        }
        usort($timeline, static function (array $a, array $b): int {
            return [$a['at'], $a['_order']] <=> [$b['at'], $b['_order']];
        });
        foreach ($timeline as &$item) {
            unset($item['_order']);
        }
        unset($item);

        $data['description'] = $ticket->description;
        $data['requester'] = [
            'name' => $ticket->requester->name,
            'email' => $ticket->requester->email,
            'userId' => $data['requesterUserId'],
            'phone' => $ticket->requester->phone,
            'location' => $ticket->requester->location,
            'jobTitle' => $ticket->requester->jobTitle,
            'notifyRequester' => $ticket->requester->notifyRequester,
            'processingRestricted' => $ticket->requester->processingRestricted,
            'emailPreferenceUpdatedAt' => $ticket->requester->emailPreferenceUpdatedAt,
            'emailPreferenceSource' => $ticket->requester->emailPreferenceSource,
        ];
        $data['assigneeEmail'] = $assignee?->email;
        $data['resolutionCode'] = $ticket->resolutionCode;
        $data['resolutionCodeLabel'] = $this->config->resolutionCodeLabel($ticket->resolutionCode);
        // Resolution notes are an internal record and are never sent to requesters.
        $data['resolutionNotes'] = $canInternal ? $ticket->resolutionNotes : null;
        $data['allowedTransitions'] = $transitions;
        $data['statusOptions'] = $statusOptions;
        $data['permissions'] = [
            'canUpdate' => !$ticket->archived && $actor->can('app:tiny_tickets:tickets.update') && $transitions !== [],
            'canComment' => !$ticket->archived && $notCancelled,
            'canCommentInternal' => !$ticket->archived && $canInternal && $notCancelled,
            'canAssign' => !$ticket->archived && $actor->can('app:tiny_tickets:tickets.assign') && $notCancelled,
        ];
        $data['comments'] = $comments;
        $data['events'] = $events;
        $data['timeline'] = $timeline;

        return $data;
    }

    /**
     * Compact summaries of linked configuration items, resolved from the CMDB
     * snapshot passed in via refs. Unknown ids are ignored.
     *
     * @param string[] $assetIds
     * @param array<string,AssetDTO> $assetsById
     * @return array<int, array<string, mixed>>
     */
    private function assetsSummary(array $assetIds, array $assetsById): array
    {
        $out = [];
        foreach ($assetIds as $assetId) {
            $asset = $assetsById[$assetId] ?? null;
            if ($asset === null) {
                continue;
            }
            $out[] = [
                'id' => $asset->id,
                'ciNumber' => $asset->ciNumber,
                'name' => $asset->name,
                'type' => $asset->type,
                'typeLabel' => $this->config->assetTypeLabel($asset->type),
                'typeIcon' => $this->config->assetTypeIcon($asset->type),
                'typeColor' => $this->config->assetTypeColor($asset->type),
                'lifecycleStatus' => $asset->lifecycleStatus,
                'lifecycleLabel' => $this->config->assetLifecycleLabel($asset->lifecycleStatus),
                'lifecycleColor' => $this->config->assetLifecycleColor($asset->lifecycleStatus),
                'lifecycleIcon' => $this->config->assetLifecycleIcon($asset->lifecycleStatus),
                'criticality' => $asset->criticality,
                'criticalityLabel' => $this->config->criticalityLabel($asset->criticality),
                'criticalityColor' => $this->config->criticalityColor($asset->criticality),
                'isDecommissioned' => $asset->isDecommissioned(),
            ];
        }
        return $out;
    }
}
