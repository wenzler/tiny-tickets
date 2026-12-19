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
        public ?string $phone = null,
        public ?string $location = null,
        public ?string $jobTitle = null,
        public bool $processingRestricted = false,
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
            isset($data['phone']) && $data['phone'] !== '' ? (string) $data['phone'] : null,
            isset($data['location']) && $data['location'] !== '' ? (string) $data['location'] : null,
            isset($data['jobTitle']) && $data['jobTitle'] !== '' ? (string) $data['jobTitle'] : null,
            (bool) ($data['processingRestricted'] ?? false),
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
            'phone' => $this->phone,
            'location' => $this->location,
            'jobTitle' => $this->jobTitle,
            'processingRestricted' => $this->processingRestricted,
        ];
    }
}
