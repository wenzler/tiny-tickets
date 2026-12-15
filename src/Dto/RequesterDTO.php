<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Requester details captured on an incident, including the email-update
 * preference. Notification preference is transactional (service updates only)
 * and can be withdrawn at any time through the unsubscribe link.
 */
final class RequesterDTO
{
    public function __construct(
        public string $name = '',
        public string $email = '',
        public bool $notifyRequester = true,
        public ?string $emailPreferenceUpdatedAt = null,
        public ?string $emailPreferenceSource = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['name'] ?? ''),
            (string) ($data['email'] ?? ''),
            (bool) ($data['notifyRequester'] ?? true),
            isset($data['emailPreferenceUpdatedAt']) ? (string) $data['emailPreferenceUpdatedAt'] : null,
            isset($data['emailPreferenceSource']) ? (string) $data['emailPreferenceSource'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'notifyRequester' => $this->notifyRequester,
            'emailPreferenceUpdatedAt' => $this->emailPreferenceUpdatedAt,
            'emailPreferenceSource' => $this->emailPreferenceSource,
        ];
    }
}
