<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Bounded declarative policy condition AST (no general-purpose policy language). */
final class PolicyCondition
{
    public const TYPES = ['all', 'any', 'not', 'attribute', 'relation'];
    public const OPERATORS = ['eq', 'neq', 'in', 'not_in', 'includes_all', 'includes_any', 'exists', 'gt', 'gte', 'lt', 'lte', 'matches', 'related'];

    /** @param PolicyCondition[] $conditions */
    public function __construct(
        public readonly string $type,
        public readonly array $conditions = [],
        public readonly ?string $attribute = null,
        public readonly ?string $relation = null,
        public readonly ?string $operator = null,
        public readonly mixed $value = null,
    ) {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid policy condition type: ' . $type);
        }
        if (in_array($type, ['all', 'any', 'not'], true) && $conditions === []) {
            throw new InvalidArgumentException('Policy condition group "' . $type . '" requires child conditions.');
        }
        foreach ($conditions as $condition) {
            if (!$condition instanceof self) {
                throw new InvalidArgumentException('Policy condition group contains an invalid child condition.');
            }
        }
        if ($type === 'attribute' && ($attribute === null || trim($attribute) === '')) {
            throw new InvalidArgumentException('Attribute policy condition requires attribute id.');
        }
        if ($type === 'relation' && ($relation === null || trim($relation) === '')) {
            throw new InvalidArgumentException('Relation policy condition requires relation id.');
        }
    }

    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            throw new InvalidArgumentException('Policy condition must be an object.');
        }
        if (isset($data['all']) && is_array($data['all'])) {
            return new self('all', array_map(static fn (mixed $c): self => self::fromArray($c), $data['all']));
        }
        if (isset($data['any']) && is_array($data['any'])) {
            return new self('any', array_map(static fn (mixed $c): self => self::fromArray($c), $data['any']));
        }
        if (array_key_exists('not', $data)) {
            $not = $data['not'];
            if (is_array($not) && array_is_list($not)) {
                $children = array_map(static fn (mixed $c): self => self::fromArray($c), $not);
            } else {
                $children = [self::fromArray($not)];
            }
            return new self('not', $children);
        }
        if (isset($data['relation'])) {
            return new self(
                type: 'relation',
                relation: trim((string) $data['relation']),
                operator: isset($data['op']) || isset($data['operator']) ? trim((string) ($data['op'] ?? $data['operator'])) : 'related',
                value: $data['value'] ?? null,
            );
        }
        if (isset($data['attribute'])) {
            return new self(
                type: 'attribute',
                attribute: trim((string) $data['attribute']),
                operator: trim((string) ($data['op'] ?? $data['operator'] ?? 'eq')),
                value: $data['value'] ?? null,
            );
        }
        $type = (string) ($data['type'] ?? '');
        if (in_array($type, ['all', 'any', 'not'], true)) {
            $raw = is_array($data['conditions'] ?? null) ? $data['conditions'] : [];
            return new self($type, array_map(static fn (mixed $c): self => self::fromArray($c), $raw));
        }
        throw new InvalidArgumentException('Unsupported policy condition shape.');
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        if (in_array($this->type, ['all', 'any'], true)) {
            return [$this->type => array_map(static fn (self $c): array => $c->toArray(), $this->conditions)];
        }
        if ($this->type === 'not') {
            return ['not' => array_map(static fn (self $c): array => $c->toArray(), $this->conditions)];
        }
        if ($this->type === 'attribute') {
            return ['attribute' => $this->attribute, 'op' => $this->operator, 'value' => $this->value];
        }
        return ['relation' => $this->relation, 'op' => $this->operator, 'value' => $this->value];
    }
}
