<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use TinyTickets\Contracts\AttachmentRepositoryInterface;
use TinyTickets\Contracts\CustomerContactRepositoryInterface;
use TinyTickets\Contracts\FeedbackRepositoryInterface;
use TinyTickets\Contracts\OutboxRepositoryInterface;
use TinyTickets\Contracts\PrivacySubjectProviderInterface;
use TinyTickets\Contracts\ServiceRequestRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CustomerContactDTO;
use TinyTickets\Dto\ServiceRequestDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\AttachmentStorage;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/** Tiny Tickets active ITSM records (incidents, requests, contacts, outbox, feedback, attachments) privacy provider. */
final class TinyTicketsPrivacyProvider implements PrivacySubjectProviderInterface
{
    public function __construct(
        private readonly TicketRepositoryInterface $tickets,
        private readonly ServiceRequestRepositoryInterface $serviceRequests,
        private readonly OutboxRepositoryInterface $outbox,
        private readonly FeedbackRepositoryInterface $feedback,
        private readonly CustomerContactRepositoryInterface $contacts,
        private readonly AttachmentRepositoryInterface $attachments,
        private readonly AttachmentStorage $attachmentStorage,
    ) {
    }

    public function id(): string
    {
        return 'tiny_tickets';
    }

    public function label(): string
    {
        return 'Tiny Tickets incidents, requests & notifications';
    }

    public function capabilities(): array
    {
        return ['lookup', 'export', 'erase', 'rectify', 'restrict', 'consent'];
    }

    public function preview(PrivacySubject $subject): array
    {
        $matched = $this->matched($subject);
        $items = [];
        foreach ($matched['tickets'] as $ticket) {
            $items[] = ['type' => 'ticket', 'id' => $ticket->id, 'label' => $ticket->number . ' - ' . $ticket->title, 'hold' => $ticket->legalHold];
        }
        foreach ($matched['serviceRequests'] as $request) {
            $items[] = ['type' => 'service_request', 'id' => $request->id, 'label' => $request->reference . ' - ' . $request->title];
        }
        foreach ($matched['contacts'] as $contact) {
            $items[] = ['type' => 'contact', 'id' => $contact->id, 'label' => $contact->name, 'email' => $contact->email];
        }
        $holds = [];
        foreach ($matched['tickets'] as $ticket) {
            if ($ticket->legalHold) {
                $holds[] = [
                    'id' => $ticket->id,
                    'reference' => $ticket->number,
                    'provider' => $this->id(),
                    'legalHold' => true,
                ];
            }
        }
        return [
            'counts' => [
                'tickets' => count($matched['tickets']),
                'serviceRequests' => count($matched['serviceRequests']),
                'contacts' => count($matched['contacts']),
                'outbox' => $this->outboxCount($subject->tenantId, $subject->email, $matched['ticketIds']),
                'feedback' => $this->feedbackCount($subject->tenantId, $matched['ticketIds']),
                'attachments' => count($matched['attachments']),
            ],
            'items' => $items,
            'holds' => $holds,
            'links' => [
                'tickets' => array_map(static fn (TicketDTO $t): array => [
                    'id' => $t->id, 'number' => $t->number, 'title' => $t->title, 'status' => $t->status, 'legalHold' => $t->legalHold,
                ], $matched['tickets']),
                'serviceRequests' => array_map(static fn (ServiceRequestDTO $r): array => [
                    'id' => $r->id, 'reference' => $r->reference, 'title' => $r->title,
                ], $matched['serviceRequests']),
                'contacts' => array_map(static fn (CustomerContactDTO $c): array => [
                    'id' => $c->id, 'name' => $c->name, 'email' => $c->email,
                ], $matched['contacts']),
            ],
        ];
    }

    public function export(PrivacySubject $subject, bool $includeInternal): array
    {
        $tenantId = $subject->tenantId;
        $email = $subject->email;
        $name = $subject->name;
        $attachments = $this->attachments->forTenant($tenantId);
        $tickets = [];
        $ticketIds = [];
        $attachmentsOut = [];
        foreach ($this->tickets->forTenant($tenantId) as $ticket) {
            if (strtolower($ticket->requester->email) !== $email) {
                continue;
            }
            $ticketIds[$ticket->id] = true;
            $comments = [];
            foreach ($ticket->comments as $comment) {
                if (!$includeInternal && $comment->isInternal()) {
                    continue;
                }
                $comments[] = [
                    'id' => $comment->id, 'authorName' => $comment->authorName, 'authorRole' => $comment->authorRole,
                    'visibility' => $comment->visibility, 'body' => $comment->body, 'createdAt' => $comment->createdAt, 'viaEmail' => $comment->viaEmail,
                ];
            }
            $events = [];
            foreach ($ticket->events as $event) {
                if (!$includeInternal && $event->visibility === TimelineEventDTO::VISIBILITY_INTERNAL) {
                    continue;
                }
                $events[] = [
                    'id' => $event->id, 'type' => $event->type, 'at' => $event->at, 'actorName' => $event->actorName,
                    'visibility' => $event->visibility, 'message' => $event->message, 'meta' => $event->meta,
                ];
            }
            $ticketAttachments = [];
            foreach ($attachments as $attachment) {
                if ($attachment->entityType === 'ticket' && $attachment->entityId === $ticket->id) {
                    $supplied = $subject->hasUserId($attachment->uploadedById) || strcasecmp($attachment->uploadedByName, $name) === 0;
                    $row = [
                        'id' => $attachment->id, 'filename' => $attachment->filename, 'mime' => $attachment->mime,
                        'sizeBytes' => $attachment->sizeBytes, 'sha256' => $attachment->sha256, 'description' => $attachment->description,
                        'uploadedByName' => $attachment->uploadedByName, 'uploadedAt' => $attachment->uploadedAt, 'suppliedByRequester' => $supplied,
                    ];
                    if ($supplied) {
                        $bytes = $this->attachmentStorage->read($attachment->id, $attachment->tenantId, \TinyTickets\Support\AttachmentStorage::appForEntityType($attachment->entityType));
                        if ($bytes !== null) {
                            $row['contentBase64'] = base64_encode($bytes);
                        }
                    }
                    $ticketAttachments[] = $row;
                    $attachmentsOut[] = $row;
                }
            }
            $tickets[] = [
                'id' => $ticket->id, 'number' => $ticket->number, 'type' => $ticket->type, 'title' => $ticket->title,
                'description' => $ticket->description, 'status' => $ticket->status, 'priority' => $ticket->priority,
                'category' => $ticket->category, 'channel' => $ticket->channel, 'createdAt' => $ticket->createdAt,
                'updatedAt' => $ticket->updatedAt, 'resolvedAt' => $ticket->resolvedAt, 'closedAt' => $ticket->closedAt,
                'resolutionNotes' => $includeInternal ? $ticket->resolutionNotes : null,
                'requester' => $ticket->requester->toArray(),
                'comments' => $comments, 'events' => $events, 'attachments' => $ticketAttachments,
            ];
        }
        $serviceRequests = [];
        foreach ($this->serviceRequests->forTenant($tenantId) as $requestRow) {
            if (strtolower($requestRow->requesterEmail) !== $email) {
                continue;
            }
            $events = [];
            foreach ($requestRow->events as $event) {
                if (!$includeInternal && $event->visibility === TimelineEventDTO::VISIBILITY_INTERNAL) {
                    continue;
                }
                $events[] = ['type' => $event->type, 'at' => $event->at, 'actorName' => $event->actorName, 'visibility' => $event->visibility, 'message' => $event->message, 'meta' => $event->meta];
            }
            $serviceAttachments = [];
            foreach ($attachments as $attachment) {
                if ($attachment->entityType === 'service_request' && $attachment->entityId === $requestRow->id) {
                    $row = ['id' => $attachment->id, 'filename' => $attachment->filename, 'mime' => $attachment->mime, 'sizeBytes' => $attachment->sizeBytes, 'sha256' => $attachment->sha256, 'uploadedAt' => $attachment->uploadedAt];
                    $bytes = $this->attachmentStorage->read($attachment->id, $attachment->tenantId, \TinyTickets\Support\AttachmentStorage::appForEntityType($attachment->entityType));
                    if ($bytes !== null) {
                        $row['contentBase64'] = base64_encode($bytes);
                    }
                    $serviceAttachments[] = $row;
                    $attachmentsOut[] = $row;
                }
            }
            $serviceRequests[] = [
                'id' => $requestRow->id, 'reference' => $requestRow->reference, 'title' => $requestRow->title,
                'description' => $requestRow->description, 'catalogueItemName' => $requestRow->catalogueItemName,
                'status' => $requestRow->status, 'requesterName' => $requestRow->requesterName, 'requesterEmail' => $requestRow->requesterEmail,
                'requesterPhone' => $requestRow->requesterPhone, 'requesterLocation' => $requestRow->requesterLocation,
                'requesterJobTitle' => $requestRow->requesterJobTitle, 'formData' => $requestRow->formData,
                'createdAt' => $requestRow->createdAt, 'updatedAt' => $requestRow->updatedAt, 'events' => $events, 'attachments' => $serviceAttachments,
            ];
        }
        $outboxRows = [];
        foreach ($this->outbox->search($tenantId, null, 'createdAt', 'asc', 0, 100000)['items'] as $message) {
            if (strtolower($message->toEmail) !== $email && !isset($ticketIds[$message->ticketId])) {
                continue;
            }
            $outboxRows[] = [
                'id' => $message->id, 'kind' => $message->kind, 'subject' => $message->subject,
                'toEmail' => $message->toEmail, 'toName' => $message->toName, 'status' => $message->status,
                'ticketNumber' => $message->ticketNumber, 'createdAt' => $message->createdAt, 'sentAt' => $message->sentAt,
                'textBody' => $message->textBody,
            ];
        }
        $feedbackRows = [];
        foreach ($this->feedback->forTenant($tenantId) as $feedback) {
            if (!isset($ticketIds[$feedback->ticketId])) {
                continue;
            }
            $feedbackRows[] = [
                'id' => $feedback->id, 'ticketNumber' => $feedback->ticketNumber, 'ticketTitle' => $feedback->ticketTitle,
                'status' => $feedback->status, 'score' => $feedback->score, 'resolved' => $feedback->resolved,
                'comment' => $feedback->comment, 'consentContact' => $feedback->consentContact,
                'submittedAt' => $feedback->submittedAt, 'createdAt' => $feedback->createdAt,
            ];
        }
        $contactsOut = [];
        foreach ($this->contacts->forTenant($tenantId) as $contact) {
            if (strtolower($contact->email) !== $email && !$subject->hasUserId((string) $contact->userId)) {
                continue;
            }
            $contactsOut[] = $contact->toArray();
        }
        $attachmentsOut = array_values($attachmentsOut);
        $counts = [
            'tickets' => count($tickets),
            'serviceRequests' => count($serviceRequests),
            'outbox' => count($outboxRows),
            'feedback' => count($feedbackRows),
            'contacts' => count($contactsOut),
            'attachments' => count($attachmentsOut),
        ];
        $summary = [
            'tickets' => count($tickets),
            'serviceRequests' => count($serviceRequests),
            'outboxMessages' => count($outboxRows),
            'feedback' => count($feedbackRows),
            'contacts' => count($contactsOut),
            'attachments' => count($attachmentsOut),
        ];
        return [
            'counts' => $counts,
            'summary' => $summary,
            'sections' => [
                'tickets' => $tickets,
                'serviceRequests' => $serviceRequests,
                'outboxMessages' => $outboxRows,
                'feedback' => $feedbackRows,
                'contacts' => $contactsOut,
                'attachments' => $attachmentsOut,
            ],
        ];
    }

    public function erase(AuthContextDTO $ctx, PrivacySubject $subject, array $options = []): array
    {
        $now = Dates::now();
        $tenantId = $subject->tenantId;
        $email = $subject->email;
        $name = $subject->name;
        $reference = (string) ($options['reference'] ?? '');
        $overrideLegalHold = (bool) ($options['overrideLegalHold'] ?? false);
        $matched = $this->matched($subject);
        $matchedTicketIds = $matched['ticketIds'];
        $matchedServiceRequestIds = $matched['serviceRequestIds'];
        $counts = ['tickets' => 0, 'serviceRequests' => 0, 'contacts' => 0, 'outbox' => 0, 'feedback' => 0, 'attachments' => 0];
        foreach ($matched['tickets'] as $ticket) {
            $ticket->requester->name = 'Deleted requester';
            $ticket->requester->email = PrivacyPayload::deletedEmail($ticket->id, 'deleted');
            $ticket->requester->notifyRequester = false;
            $ticket->requester->processingRestricted = true;
            $ticket->requester->phone = null;
            $ticket->requester->location = null;
            $ticket->requester->jobTitle = null;
            $ticket->title = PrivacyPayload::redactString($ticket->title, $name, $email, 'Deleted requester');
            $ticket->description = PrivacyPayload::redactString($ticket->description, $name, $email, 'Deleted requester');
            $ticket->resolutionNotes = $ticket->resolutionNotes !== null ? PrivacyPayload::redactString($ticket->resolutionNotes, $name, $email, 'Deleted requester') : null;
            $ticket->stakeholderSummary = PrivacyPayload::redactString($ticket->stakeholderSummary, $name, $email, 'Deleted requester');
            foreach ($ticket->comments as $comment) {
                $comment->body = PrivacyPayload::redactString($comment->body, $name, $email, 'Deleted requester');
                if (strcasecmp($comment->authorName, $name) === 0) {
                    $comment->authorName = 'Deleted requester';
                }
            }
            foreach ($ticket->events as $event) {
                $event->message = PrivacyPayload::redactString($event->message, $name, $email, 'Deleted requester');
                PrivacyPayload::redact($event->meta, $name, $email, 'Deleted requester');
                if ($event->actorName !== null && strcasecmp($event->actorName, $name) === 0) {
                    $event->actorName = 'Deleted requester';
                }
            }
            $ticket->events[] = new TimelineEventDTO(
                Ids::new('evt'), 'privacy_erasure', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL,
                sprintf('Requester personal data erased/anonymised under privacy request %s.', $reference),
                ['requestId' => isset($options['requestId']) ? (string) $options['requestId'] : null, 'reference' => $reference, 'overrideLegalHold' => $overrideLegalHold]
            );
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $counts['tickets']++;
        }
        foreach ($matched['serviceRequests'] as $serviceRequest) {
            $serviceRequest->requesterName = 'Deleted requester';
            $serviceRequest->requesterEmail = PrivacyPayload::deletedEmail($serviceRequest->id, 'deleted');
            $serviceRequest->requesterPhone = null;
            $serviceRequest->requesterLocation = null;
            $serviceRequest->requesterJobTitle = null;
            $serviceRequest->title = PrivacyPayload::redactString($serviceRequest->title, $name, $email, 'Deleted requester');
            $serviceRequest->description = PrivacyPayload::redactString($serviceRequest->description, $name, $email, 'Deleted requester');
            $serviceRequest->decisionNote = PrivacyPayload::redactString($serviceRequest->decisionNote, $name, $email, 'Deleted requester');
            $serviceRequest->fulfillmentNotes = PrivacyPayload::redactString($serviceRequest->fulfillmentNotes, $name, $email, 'Deleted requester');
            foreach ($serviceRequest->events as $event) {
                $event->message = PrivacyPayload::redactString($event->message, $name, $email, 'Deleted requester');
                PrivacyPayload::redact($event->meta, $name, $email, 'Deleted requester');
            }
            $serviceRequest->events[] = new TimelineEventDTO(
                Ids::new('evt'), 'privacy_erasure', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL,
                sprintf('Requester personal data erased/anonymised under privacy request %s.', $reference),
                ['requestId' => isset($options['requestId']) ? (string) $options['requestId'] : null, 'reference' => $reference]
            );
            $serviceRequest->updatedAt = $now;
            $this->serviceRequests->save($serviceRequest);
            $counts['serviceRequests']++;
        }
        foreach ($matched['contacts'] as $contact) {
            $contact->name = 'Deleted contact';
            $contact->email = PrivacyPayload::deletedEmail($contact->id, 'deleted-contact');
            $contact->phone = null;
            $contact->jobTitle = null;
            $contact->location = null;
            $contact->notes = '';
            $contact->active = false;
            $contact->processingRestricted = true;
            $contact->userId = null;
            $contact->externalId = null;
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
            $counts['contacts']++;
        }
        $outboxRows = $this->outbox->search($tenantId, null, 'createdAt', 'asc', 0, 100000)['items'];
        foreach ($outboxRows as $message) {
            if (strtolower($message->toEmail) !== $email && !isset($matchedTicketIds[$message->ticketId])) {
                continue;
            }
            $message->toEmail = 'redacted@redacted.invalid';
            $message->toName = 'Deleted requester';
            $message->subject = '[redacted]';
            $message->textBody = '[redacted]';
            $message->htmlBody = '<p>[redacted]</p>';
            $message->updatedAt = $now;
            $this->outbox->save($message);
            $counts['outbox']++;
        }
        foreach ($this->feedback->forTenant($tenantId) as $feedback) {
            if (!isset($matchedTicketIds[$feedback->ticketId])) {
                continue;
            }
            $feedback->comment = null;
            $feedback->consentContact = false;
            $feedback->updatedAt = $now;
            $this->feedback->save($feedback);
            $counts['feedback']++;
        }
        foreach ($matched['attachments'] as $attachment) {
            $this->attachments->delete($tenantId, $attachment['id']);
            $this->attachmentStorage->delete($attachment['id'], $tenantId, \TinyTickets\Support\AttachmentStorage::appForEntityType((string) ($attachment['entityType'] ?? 'ticket')));
            $counts['attachments']++;
        }
        return ['counts' => $counts];
    }

    public function rectify(AuthContextDTO $ctx, PrivacySubject $subject, array $changes, array $options = []): array
    {
        $now = Dates::now();
        $tenantId = $subject->tenantId;
        $oldEmail = $subject->email;
        $oldName = $subject->name;
        $reference = (string) ($options['reference'] ?? '');
        $requestId = isset($options['requestId']) ? (string) $options['requestId'] : null;
        $before = [];
        $after = [];
        $ticketCount = 0;
        foreach ($this->matchedTickets($tenantId, $oldEmail) as $ticket) {
            $before = ['name' => $ticket->requester->name, 'email' => $ticket->requester->email, 'phone' => $ticket->requester->phone, 'jobTitle' => $ticket->requester->jobTitle, 'location' => $ticket->requester->location];
            if (isset($changes['name'])) { $ticket->requester->name = $changes['name']; }
            if (isset($changes['email'])) { $ticket->requester->email = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $ticket->requester->phone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $ticket->requester->jobTitle = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
            if (array_key_exists('location', $changes)) { $ticket->requester->location = $changes['location'] !== '' ? $changes['location'] : null; }
            $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'privacy_rectification', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Requester personal details corrected under privacy request %s.', $reference), ['requestId' => $requestId, 'reference' => $reference, 'fields' => array_keys($changes)]);
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $after = ['name' => $ticket->requester->name, 'email' => $ticket->requester->email, 'phone' => $ticket->requester->phone, 'jobTitle' => $ticket->requester->jobTitle, 'location' => $ticket->requester->location];
            $ticketCount++;
        }
        $serviceRequestCount = 0;
        foreach ($this->serviceRequests->forTenant($tenantId) as $serviceRequest) {
            if (strtolower($serviceRequest->requesterEmail) !== $oldEmail) {
                continue;
            }
            if (isset($changes['name'])) { $serviceRequest->requesterName = $changes['name']; }
            if (isset($changes['email'])) { $serviceRequest->requesterEmail = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $serviceRequest->requesterPhone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $serviceRequest->requesterJobTitle = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
            if (array_key_exists('location', $changes)) { $serviceRequest->requesterLocation = $changes['location'] !== '' ? $changes['location'] : null; }
            $serviceRequest->updatedAt = $now;
            $this->serviceRequests->save($serviceRequest);
            $serviceRequestCount++;
        }
        $contactCount = 0;
        foreach ($this->contacts->forTenant($tenantId) as $contact) {
            if (strtolower($contact->email) !== $oldEmail) {
                continue;
            }
            $before = $before ?: ['name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone, 'jobTitle' => $contact->jobTitle, 'location' => $contact->location];
            if (isset($changes['name'])) { $contact->name = $changes['name']; }
            if (isset($changes['email'])) { $contact->email = strtolower($changes['email']); }
            if (array_key_exists('phone', $changes)) { $contact->phone = $changes['phone'] !== '' ? $changes['phone'] : null; }
            if (array_key_exists('jobTitle', $changes)) { $contact->jobTitle = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
            if (array_key_exists('location', $changes)) { $contact->location = $changes['location'] !== '' ? $changes['location'] : null; }
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
            $after = $after ?: ['name' => $contact->name, 'email' => $contact->email, 'phone' => $contact->phone, 'jobTitle' => $contact->jobTitle, 'location' => $contact->location];
            $contactCount++;
        }
        return [
            'counts' => ['tickets' => $ticketCount, 'serviceRequests' => $serviceRequestCount, 'contacts' => $contactCount],
            'before' => $before,
            'after' => $after,
        ];
    }

    public function restrict(AuthContextDTO $ctx, PrivacySubject $subject, bool $restricted, string $reference = '', array $options = []): array
    {
        $now = Dates::now();
        $tenantId = $subject->tenantId;
        $email = $subject->email;
        $ticketsCount = 0;
        foreach ($this->matchedTickets($tenantId, $email) as $ticket) {
            $ticket->requester->processingRestricted = $restricted;
            if ($restricted) {
                $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'privacy_restriction', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Processing restricted and outbound notifications suppressed under privacy request %s.', $reference), ['requestId' => isset($options['requestId']) ? (string) $options['requestId'] : null, 'reference' => $reference]);
                $ticket->version++;
            } else {
                $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'privacy_restriction_lifted', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Processing restriction lifted under privacy request %s.', $reference), ['requestId' => isset($options['requestId']) ? (string) $options['requestId'] : null, 'reference' => $reference]);
                $ticket->version++;
            }
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $ticketsCount++;
        }
        $contactsCount = 0;
        foreach ($this->contacts->forTenant($tenantId) as $contact) {
            if (strtolower($contact->email) !== $email) {
                continue;
            }
            $contact->processingRestricted = $restricted;
            $contact->updatedAt = $now;
            $this->contacts->save($contact);
            $contactsCount++;
        }
        return ['counts' => ['tickets' => $ticketsCount, 'contacts' => $contactsCount]];
    }

    public function withdrawConsent(AuthContextDTO $ctx, PrivacySubject $subject, string $reference = '', array $options = []): array
    {
        $now = Dates::now();
        $count = 0;
        foreach ($this->matchedTickets($subject->tenantId, $subject->email) as $ticket) {
            $ticket->requester->notifyRequester = false;
            $ticket->requester->emailPreferenceUpdatedAt = $now;
            $ticket->requester->emailPreferenceSource = 'privacy_request';
            $ticket->events[] = new TimelineEventDTO(Ids::new('evt'), 'email_unsubscribed', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_PUBLIC, 'Email updates were turned off under a privacy request.', ['requestId' => isset($options['requestId']) ? (string) $options['requestId'] : null, 'reference' => $reference]);
            $ticket->version++;
            $ticket->updatedAt = $now;
            $this->tickets->save($ticket);
            $count++;
        }
        return ['counts' => ['tickets' => $count]];
    }

    /**
     * @return array{
     *   tickets:TicketDTO[],ticketIds:array<string,bool>,serviceRequests:ServiceRequestDTO[],
     *   serviceRequestIds:array<string,bool>,contacts:CustomerContactDTO[],attachments:array<int,array{id:string}>
     * }
     */
    private function matched(PrivacySubject $subject): array
    {
        $tenantId = $subject->tenantId;
        $tickets = $this->matchedTickets($tenantId, $subject->email);
        $ticketIds = [];
        foreach ($tickets as $ticket) {
            $ticketIds[$ticket->id] = true;
        }
        $serviceRequests = [];
        $serviceRequestIds = [];
        foreach ($this->serviceRequests->forTenant($tenantId) as $request) {
            if (strtolower($request->requesterEmail) === $subject->email) {
                $serviceRequests[] = $request;
                $serviceRequestIds[$request->id] = true;
            }
        }
        $contacts = [];
        foreach ($this->contacts->forTenant($tenantId) as $contact) {
            if (strtolower($contact->email) === $subject->email || $subject->hasUserId((string) $contact->userId)) {
                $contacts[] = $contact;
            }
        }
        $attachments = [];
        foreach ($this->attachments->forTenant($tenantId) as $attachment) {
            $supplied = $subject->hasUserId($attachment->uploadedById)
                || $subject->nameMatches($attachment->uploadedByName)
                || ($attachment->entityType === 'ticket' && isset($ticketIds[$attachment->entityId]))
                || ($attachment->entityType === 'service_request' && isset($serviceRequestIds[$attachment->entityId]));
            if ($supplied) {
                $attachments[] = ['id' => $attachment->id];
            }
        }
        return [
            'tickets' => $tickets, 'ticketIds' => $ticketIds,
            'serviceRequests' => $serviceRequests, 'serviceRequestIds' => $serviceRequestIds,
            'contacts' => $contacts, 'attachments' => $attachments,
        ];
    }

    /** @return TicketDTO[] */
    private function matchedTickets(string $tenantId, string $email): array
    {
        $out = [];
        foreach ($this->tickets->forTenant($tenantId) as $ticket) {
            if (strtolower($ticket->requester->email) === $email) {
                $out[] = $ticket;
            }
        }
        return $out;
    }

    /** @param array<string,bool> $ticketIds */
    private function outboxCount(string $tenantId, string $email, array $ticketIds): int
    {
        $count = 0;
        foreach ($this->outbox->search($tenantId, null, 'createdAt', 'asc', 0, 100000)['items'] as $message) {
            if (strtolower($message->toEmail) === $email || isset($ticketIds[$message->ticketId])) {
                $count++;
            }
        }
        return $count;
    }

    /** @param array<string,bool> $ticketIds */
    private function feedbackCount(string $tenantId, array $ticketIds): int
    {
        $count = 0;
        foreach ($this->feedback->forTenant($tenantId) as $feedback) {
            if (isset($ticketIds[$feedback->ticketId])) {
                $count++;
            }
        }
        return $count;
    }
}
