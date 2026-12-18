<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\MailQueueRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\MailQueueDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Tenant mail queues. Each queue has exactly one email address (1:1 mailbox
 * association); all SMTP/IMAP/alias details are intentionally left to agents.
 */
final class MailQueueService
{
    public function __construct(private readonly MailQueueRepositoryInterface $queues)
    {
    }

    /** @return MailQueueDTO[] */
    public function list(AuthContextDTO $ctx): array
    {
        $this->requireManage($ctx);
        return $this->queues->forTenant($ctx->tenant->id);
    }

    public function create(AuthContextDTO $ctx, array $input): MailQueueDTO
    {
        $this->requireManage($ctx);
        $now = Dates::now();
        $errors = [];
        $name = $this->validName($input, null, $errors);
        $email = $this->validEmail($ctx, $input, null, $errors);
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], true) : true;
        $outbound = array_key_exists('outboundEnabled', $input) ? Input::bool($input['outboundEnabled'], true) : true;
        $inbound = array_key_exists('inboundEnabled', $input) ? Input::bool($input['inboundEnabled'], false) : false;
        $existing = $this->queues->forTenant($ctx->tenant->id);
        $isDefault = array_key_exists('isDefault', $input) ? Input::bool($input['isDefault'], false) : ($existing === []);
        if ($isDefault) {
            $this->clearDefault($ctx->tenant->id, null);
        }
        if (array_key_exists('capabilities', $input) && (!array_key_exists('outboundEnabled', $input) && !array_key_exists('inboundEnabled', $input))) {
            $caps = is_array($input['capabilities']) ? $input['capabilities'] : [];
            $outbound = in_array('outbound', $caps, true);
            $inbound = in_array('inbound', $caps, true);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $queue = new MailQueueDTO(Ids::new('mq'), $ctx->tenant->id, $name, $email, $enabled, $now, $now, $isDefault, $outbound, $inbound);
        $this->queues->save($queue);
        return $queue;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): MailQueueDTO
    {
        $this->requireManage($ctx);
        $queue = $this->queues->find($ctx->tenant->id, $id);
        if ($queue === null) {
            throw HttpException::notFound('Mail queue not found.', 'mail_queue_not_found');
        }
        $errors = [];
        $name = $this->validName($input, $queue, $errors);
        $email = $this->validEmail($ctx, $input, $queue, $errors);
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], $queue->enabled) : $queue->enabled;
        $outbound = array_key_exists('outboundEnabled', $input) ? Input::bool($input['outboundEnabled'], $queue->outboundEnabled) : $queue->outboundEnabled;
        $inbound = array_key_exists('inboundEnabled', $input) ? Input::bool($input['inboundEnabled'], $queue->inboundEnabled) : $queue->inboundEnabled;
        $isDefault = array_key_exists('isDefault', $input) ? Input::bool($input['isDefault'], $queue->isDefault) : $queue->isDefault;
        if (array_key_exists('capabilities', $input) && (!array_key_exists('outboundEnabled', $input) && !array_key_exists('inboundEnabled', $input))) {
            $caps = is_array($input['capabilities']) ? $input['capabilities'] : [];
            $outbound = in_array('outbound', $caps, true);
            $inbound = in_array('inbound', $caps, true);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($isDefault && !$queue->isDefault) {
            $this->clearDefault($ctx->tenant->id, $queue->id);
        }
        $queue->name = $name;
        $queue->email = $email;
        $queue->enabled = $enabled;
        $queue->outboundEnabled = $outbound;
        $queue->inboundEnabled = $inbound;
        $queue->isDefault = $isDefault;
        $queue->updatedAt = Dates::now();
        $this->queues->save($queue);
        return $queue;
    }

    /** Default queue used when a tenant has not explicitly configured one. */
    public function ensureDefault(string $tenantId, string $tenantName, string $tenantSlug, ?string $supportEmail = null): MailQueueDTO
    {
        $existing = $this->queues->forTenant($tenantId);
        if ($existing !== []) {
            foreach ($existing as $queue) {
                if ($queue->isDefault && $queue->enabled && $queue->outboundEnabled) {
                    return $queue;
                }
            }
            foreach ($existing as $queue) {
                if ($queue->enabled && $queue->outboundEnabled) {
                    return $queue;
                }
            }
            foreach ($existing as $queue) {
                if ($queue->enabled) {
                    return $queue;
                }
            }
            return $existing[0];
        }
        $email = $supportEmail !== null && Input::isEmail(strtolower($supportEmail))
            ? strtolower($supportEmail)
            : 'no-reply@' . ($tenantSlug !== '' ? $tenantSlug : 'tenant') . '.example';
        $now = Dates::now();
        $queue = new MailQueueDTO(Ids::new('mq'), $tenantId, $tenantName . ' notifications', $email, true, $now, $now, true, true, false);
        $this->queues->save($queue);
        return $queue;
    }

    /** Clear the default flag from every other mail account in the tenant. */
    private function clearDefault(string $tenantId, ?string $keepId): void
    {
        foreach ($this->queues->forTenant($tenantId) as $other) {
            if ($other->id !== $keepId && $other->isDefault) {
                $other->isDefault = false;
                $other->updatedAt = Dates::now();
                $this->queues->save($other);
            }
        }
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->isMasterAdmin() && !$ctx->can('core:admin.mail')) {
            throw HttpException::forbidden('You do not have permission to manage mail queues.');
        }
    }

    private function validName(array $input, ?MailQueueDTO $existing, array &$errors): string
    {
        $name = Input::has($input, 'name') || $existing === null
            ? trim(Input::str($input, 'name', '') ?? '')
            : $existing->name;
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Queue name must be between 2 and 100 characters.';
        }
        return $name;
    }

    private function validEmail(AuthContextDTO $ctx, array $input, ?MailQueueDTO $existing, array &$errors): string
    {
        $email = Input::has($input, 'email') || $existing === null
            ? strtolower(trim(Input::str($input, 'email', '') ?? ''))
            : $existing->email;
        if (Input::isEmail($email) === false) {
            $errors['email'] = 'Enter a valid mailbox email address.';
            return $email;
        }
        $owner = $this->queues->findByEmail($ctx->tenant->id, $email);
        if ($owner !== null && $owner->id !== $existing?->id) {
            $errors['email'] = 'This mailbox is already associated with another queue in this tenant.';
        }
        return $email;
    }
}
