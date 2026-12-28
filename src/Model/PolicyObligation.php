<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Standard decision obligation contract (no generic obligation scripting engine). */
final class PolicyObligation
{
    public const TYPES = ['redact_fields', 'deny_write_fields', 'require_approval', 'four_eyes', 'read_only', 'audit', 'actor_kind_restriction', 'deny'];

    /** @param string[] $fields @param string[] $roles @param string[] $actorKinds @param array<string,mixed> $config */
    public function __construct(
        public readonly string $type,
        public readonly array $fields = [],
        public readonly array $roles = [],
        public readonly array $actorKinds = [],
        public readonly array $config = [],
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid policy obligation type: ' . $type);
        }
    }

    public static function fromArray(mixed $data): self
    {
        if (is_string($data)) {
            return new self(trim($data));
        }
        if (!is_array($data)) {
            throw new InvalidArgumentException('Policy obligation must be a string or object.');
        }
        $list = static function (mixed $value): array {
            $out = [];
            foreach (is_array($value) ? $value : [] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $out[] = trim($item);
                }
            }
            return array_values(array_unique($out));
        };
        return new self(
            type: trim((string) ($data['type'] ?? '')),
            fields: $list($data['fields'] ?? []),
            roles: $list($data['roles'] ?? []),
            actorKinds: $list($data['actorKinds'] ?? []),
            config: is_array($data['config'] ?? null) ? $data['config'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'fields' => $this->fields,
            'roles' => $this->roles,
            'actorKinds' => $this->actorKinds,
            'config' => $this->config,
        ];
    }
}
