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
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $queue = new MailQueueDTO(Ids::new('mq'), $ctx->tenant->id, $name, $email, $enabled, $now, $now);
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
        $queue->name = $this->validName($input, $queue, $errors);
        $queue->email = $this->validEmail($ctx, $input, $queue, $errors);
        if (array_key_exists('enabled', $input)) {
            $queue->enabled = Input::bool($input['enabled'], $queue->enabled);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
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
        $queue = new MailQueueDTO(Ids::new('mq'), $tenantId, $tenantName . ' notifications', $email, true, $now, $now);
        $this->queues->save($queue);
        return $queue;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->isMasterAdmin() && !$ctx->can('admin.mail')) {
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
