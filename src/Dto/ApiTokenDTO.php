<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * API token metadata. Only the SHA-256 hash is persisted; the plaintext token
 * is shown once when it is created.
 */
final class ApiTokenDTO
{
    public const TYPE_FULL = 'full';
    public const TYPE_MAIL_GATEWAY = 'mail_gateway';
    public const TYPE_SALE_SAIL_INBOUND = 'sale_sail_inbound';
    public const TYPE_SALE_SAIL_MAIL = 'sale_sail_mail_gateway';
    public const TYPE_CI_REGISTER = 'ci_register';
    public const TYPE_CI_REGISTER_UPDATE = 'ci_register_update';
    public const TYPES = [
        self::TYPE_FULL,
        self::TYPE_MAIL_GATEWAY,
        self::TYPE_SALE_SAIL_INBOUND,
        self::TYPE_SALE_SAIL_MAIL,
        self::TYPE_CI_REGISTER,
        self::TYPE_CI_REGISTER_UPDATE,
    ];

    /**
     * @param string[]|null $abilities null means inherit all permissions of the user's roles
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public ?array $abilities,
        public string $tokenHash,
        public string $createdAt,
        public ?string $lastUsedAt = null,
    ) {
    }

    /** @return string[]|null */
    public static function abilitiesForType(string $type): ?array
    {
        return match ($type) {
            self::TYPE_FULL => null,
            self::TYPE_MAIL_GATEWAY => ['core:mail.agent'],
            self::TYPE_SALE_SAIL_INBOUND => ['app:sale_sail:inbound.receive'],
            self::TYPE_SALE_SAIL_MAIL => ['app:sale_sail:mail.agent'],
            self::TYPE_CI_REGISTER => ['app:tiny_tickets:ci.register'],
            self::TYPE_CI_REGISTER_UPDATE => ['app:tiny_tickets:ci.register', 'app:tiny_tickets:ci.updateAny'],
            default => [],
        };
    }

    public static function typeLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_FULL => 'Full API (inherits user roles)',
            self::TYPE_MAIL_GATEWAY => 'Mail gateway',
            self::TYPE_SALE_SAIL_INBOUND => 'Sale Sail inbound mail',
            self::TYPE_SALE_SAIL_MAIL => 'Sale Sail mail gateway',
            self::TYPE_CI_REGISTER => 'CI discovery — register new only',
            self::TYPE_CI_REGISTER_UPDATE => 'CI discovery — register & update any',
            default => $type,
        };
    }

    public static function fromArray(array $data): self
    {
        $abilities = null;
        if (array_key_exists('abilities', $data) && is_array($data['abilities'])) {
            $abilities = array_values(array_filter($data['abilities'], 'is_string'));
        }
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['name'] ?? ''),
            (string) ($data['type'] ?? self::TYPE_FULL),
            $abilities,
            (string) ($data['tokenHash'] ?? ''),
            (string) ($data['createdAt'] ?? ''),
            isset($data['lastUsedAt']) && $data['lastUsedAt'] !== '' ? (string) $data['lastUsedAt'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'abilities' => $this->abilities,
            'tokenHash' => $this->tokenHash,
            'createdAt' => $this->createdAt,
            'lastUsedAt' => $this->lastUsedAt,
        ];
    }

    public function allows(string $permission): bool
    {
        if ($this->abilities === null) {
            return true;
        }
        return in_array('*', $this->abilities, true) || in_array($permission, $this->abilities, true);
    }
}
