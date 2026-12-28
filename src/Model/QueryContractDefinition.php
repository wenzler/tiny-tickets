<?php

declare(strict_types=1);

namespace TinyTickets\Model;

use InvalidArgumentException;

/** Declarative collection query contract; compiled/validated by the method runtime later. */
final class QueryContractDefinition
{
    public const OPERATORS = ['eq', 'neq', 'in', 'not_in', 'like', 'prefix', 'gte', 'lte', 'contains', 'exists'];

    /** @param array<string,array{field:string,operators:string[]}> $filters @param string[] $search @param string[] $sorts @param string[] $scopeKinds @param string[] $expands @param array<string,mixed> $metadata */
    public function __construct(
        public readonly array $filters = [],
        public readonly array $search = [],
        public readonly array $sorts = [],
        public readonly ?string $defaultSort = null,
        public readonly string $defaultOrder = 'asc',
        public readonly int $defaultLimit = 25,
        public readonly int $maxLimit = 100,
        public readonly array $scopeKinds = ['tenant'],
        public readonly array $expands = [],
        public readonly array $metadata = [],
    ) {
        if ($defaultLimit < 1 || $maxLimit < $defaultLimit) {
            throw new InvalidArgumentException('Invalid AppModel query limits.');
        }
        if (!in_array($defaultOrder, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException('Invalid AppModel query default order: ' . $defaultOrder);
        }
        foreach ($filters as $name => $filter) {
            if (!is_string($name) || $name === '' || !is_array($filter) || !isset($filter['field'])) {
                throw new InvalidArgumentException('Invalid AppModel query filter descriptor: ' . (string) $name);
            }
        }
    }

    public static function fromArray(array $data): self
    {
        $filters = [];
        foreach (is_array($data['filters'] ?? null) ? $data['filters'] : [] as $name => $raw) {
            $name = (string) $name;
            if (is_string($raw)) {
                $filter = ['field' => trim($raw), 'operators' => ['eq', 'in']];
            } elseif (is_array($raw)) {
                $field = trim((string) ($raw['field'] ?? $name));
                $ops = [];
                foreach (is_array($raw['operators'] ?? null) ? $raw['operators'] : ['eq'] as $op) {
                    if (is_string($op) && trim($op) !== '') {
                        $ops[] = trim($op);
                    }
                }
                $filter = ['field' => $field, 'operators' => array_values(array_unique($ops))];
            } else {
                continue;
            }
            $filters[$name] = $filter;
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
        $expands = [];
        if (is_array($data['expands'] ?? null)) {
            foreach ($data['expands'] as $key => $value) {
                $expands[] = is_string($key) ? $key : (is_string($value) ? $value : '');
            }
        }
        $expands = array_values(array_filter($expands, static fn (string $v): bool => $v !== ''));
        $defaultSort = isset($data['defaultSort']) && is_string($data['defaultSort']) && trim($data['defaultSort']) !== '' ? trim($data['defaultSort']) : null;
        return new self(
            filters: $filters,
            search: $list($data['search'] ?? []),
            sorts: $list($data['sorts'] ?? []),
            defaultSort: $defaultSort,
            defaultOrder: (string) ($data['defaultOrder'] ?? 'asc'),
            defaultLimit: (int) ($data['defaultLimit'] ?? 25),
            maxLimit: (int) ($data['maxLimit'] ?? 100),
            scopeKinds: $list($data['scopeKinds'] ?? ['tenant']),
            expands: array_values(array_unique($expands)),
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'filters' => $this->filters,
            'search' => $this->search,
            'sorts' => $this->sorts,
            'defaultSort' => $this->defaultSort,
            'defaultOrder' => $this->defaultOrder,
            'defaultLimit' => $this->defaultLimit,
            'maxLimit' => $this->maxLimit,
            'scopeKinds' => $this->scopeKinds,
            'expands' => $this->expands,
            'metadata' => $this->metadata,
        ];
    }
}
