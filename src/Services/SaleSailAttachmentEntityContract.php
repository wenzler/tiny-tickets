<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AttachmentEntityContractInterface;
use TinyTickets\Contracts\SaleSailRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SaleSailMailMessageDTO;
use TinyTickets\Dto\SaleSailOfferDTO;

/** Sale Sail-owned attachment entity visibility/ownership checks. */
final class SaleSailAttachmentEntityContract implements AttachmentEntityContractInterface
{
    public function __construct(private readonly SaleSailRepositoryInterface $saleSail)
    {
    }

    public function supports(string $entityType): bool
    {
        return in_array($entityType, ['sale_sail_mail_message', 'sale_sail_offer'], true);
    }

    public function assertVisible(AuthContextDTO $ctx, string $entityType, string $entityId): void
    {
        if ($entityType === 'sale_sail_mail_message') {
            $this->assertMailMessageVisible($ctx, $entityId);
            return;
        }
        if ($entityType === 'sale_sail_offer') {
            $this->assertOfferVisible($ctx, $entityId);
        }
    }

    public function assertUploadTarget(AuthContextDTO $ctx, string $entityType, string $entityId): void
    {
        if ($entityType === 'sale_sail_mail_message') {
            $message = $this->saleSail->findMailMessage($ctx->tenant->id, $entityId);
            if ($message === null) {
                throw HttpException::notFound('The related mail message was not found.', 'attachment_entity_not_found');
            }
            if ($message->status !== 'draft') {
                throw new HttpException(409, 'mail_not_draft', 'Attachments can only be added to draft Sale Sail mail.');
            }
            if (!$this->messageManageable($ctx, $message)) {
                throw new HttpException(403, 'sale_sail_record_forbidden', 'This mail message belongs to another sales owner.');
            }
        }
        if ($entityType === 'sale_sail_offer') {
            $offer = $this->saleSail->findOffer($ctx->tenant->id, $entityId);
            if ($offer === null) {
                throw HttpException::notFound('The related offer was not found.', 'attachment_entity_not_found');
            }
            if (!$this->offerManageable($ctx, $offer)) {
                throw new HttpException(403, 'sale_sail_record_forbidden', 'This offer belongs to another sales owner.');
            }
            if (!in_array($offer->status, ['draft', 'changes_requested'], true)) {
                throw new HttpException(409, 'offer_locked', 'Offer attachments can only be changed while the offer is a draft or has changes requested.');
            }
        }
    }

    public function assertStoreTarget(AuthContextDTO $ctx, string $entityType, string $entityId): void
    {
        if ($entityType === 'sale_sail_mail_message' && $this->saleSail->findMailMessage($ctx->tenant->id, $entityId) === null) {
            throw HttpException::notFound('The related mail message was not found.', 'attachment_entity_not_found');
        }
        if ($entityType === 'sale_sail_offer' && $this->saleSail->findOffer($ctx->tenant->id, $entityId) === null) {
            throw HttpException::notFound('The related offer was not found.', 'attachment_entity_not_found');
        }
    }

    public function assertDeleteTarget(AuthContextDTO $ctx, string $entityType, string $entityId): void
    {
        if ($entityType !== 'sale_sail_offer') {
            return;
        }
        $offer = $this->saleSail->findOffer($ctx->tenant->id, $entityId);
        if ($offer === null) {
            throw HttpException::notFound('The related offer was not found.', 'attachment_entity_not_found');
        }
        if (!$this->offerManageable($ctx, $offer)) {
            throw new HttpException(403, 'sale_sail_record_forbidden', 'This offer belongs to another sales owner.');
        }
        if (!in_array($offer->status, ['draft', 'changes_requested'], true)) {
            throw new HttpException(409, 'offer_locked', 'Offer attachments can only be changed while the offer is a draft or has changes requested.');
        }
    }

    private function assertMailMessageVisible(AuthContextDTO $ctx, string $entityId): void
    {
        $message = $this->saleSail->findMailMessage($ctx->tenant->id, $entityId);
        if ($message === null) {
            throw HttpException::notFound('Mail message not found.');
        }
        if (!$ctx->can('app:sale_sail:view') && !$ctx->can('app:sale_sail:mail.use') && !$ctx->can('app:sale_sail:manage') && !$ctx->can('app:sale_sail:mail.manage')) {
            throw HttpException::forbidden('You do not have permission to view this mail message.');
        }
        if (!$this->messageVisible($ctx, $message)) {
            throw HttpException::notFound('Mail message not found.');
        }
    }

    private function assertOfferVisible(AuthContextDTO $ctx, string $entityId): void
    {
        $offer = $this->saleSail->findOffer($ctx->tenant->id, $entityId);
        if ($offer === null) {
            throw HttpException::notFound('Offer not found.', 'sale_sail_offer_not_found');
        }
        if (!$ctx->can('app:sale_sail:view') && !$ctx->can('app:sale_sail:manage')) {
            throw HttpException::forbidden('You do not have permission to view this offer.');
        }
        if ($ctx->can('app:sale_sail:viewAll')) {
            return;
        }
        $visible = false;
        $linked = false;
        if ($offer->leadId !== null) {
            $linked = true;
            $lead = $this->saleSail->findLead($ctx->tenant->id, $offer->leadId);
            if ($lead !== null && ($lead->ownerId === null || $lead->ownerId === $ctx->user->id)) {
                $visible = true;
            }
        }
        if ($offer->opportunityId !== null) {
            $linked = true;
            $opportunity = $this->saleSail->findOpportunity($ctx->tenant->id, $offer->opportunityId);
            if ($opportunity !== null && ($opportunity->ownerId === null || $opportunity->ownerId === $ctx->user->id)) {
                $visible = true;
            }
        }
        if (!$linked || !$visible) {
            throw HttpException::notFound('Offer not found.', 'sale_sail_offer_not_found');
        }
    }

    private function offerManageable(AuthContextDTO $ctx, SaleSailOfferDTO $offer): bool
    {
        if (!$ctx->can('app:sale_sail:manage')) {
            return false;
        }
        if ($ctx->can('app:sale_sail:viewAll')) {
            return true;
        }
        if ($offer->leadId !== null) {
            $lead = $this->saleSail->findLead($ctx->tenant->id, $offer->leadId);
            if ($lead !== null && $lead->ownerId === $ctx->user->id) {
                return true;
            }
        }
        if ($offer->opportunityId !== null) {
            $opportunity = $this->saleSail->findOpportunity($ctx->tenant->id, $offer->opportunityId);
            if ($opportunity !== null && $opportunity->ownerId === $ctx->user->id) {
                return true;
            }
        }
        return false;
    }

    private function messageVisible(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): bool
    {
        if ($ctx->can('app:sale_sail:viewAll')) {
            return true;
        }
        $ownerVisible = static fn (?string $ownerId): bool => $ownerId === null || $ownerId === $ctx->user->id;
        $thread = $this->saleSail->findMailThread($ctx->tenant->id, $message->threadId);
        if ($thread !== null) {
            if ($thread->leadId !== null) {
                $lead = $this->saleSail->findLead($ctx->tenant->id, $thread->leadId);
                if ($lead !== null) {
                    return $ownerVisible($lead->ownerId);
                }
            }
            if ($thread->opportunityId !== null) {
                $opportunity = $this->saleSail->findOpportunity($ctx->tenant->id, $thread->opportunityId);
                if ($opportunity !== null) {
                    return $ownerVisible($opportunity->ownerId);
                }
            }
            return $ownerVisible($thread->ownerId);
        }
        return $ownerVisible($message->ownerId);
    }

    private function messageManageable(AuthContextDTO $ctx, SaleSailMailMessageDTO $message): bool
    {
        if (!$ctx->can('app:sale_sail:mail.use') && !$ctx->can('app:sale_sail:manage') && !$ctx->can('app:sale_sail:mail.manage')) {
            return false;
        }
        return $ctx->can('app:sale_sail:viewAll') || ($message->ownerId !== null && $message->ownerId === $ctx->user->id);
    }
}
