<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Shared server-side table query helper for bootstrap-table endpoints.
 * Applies search, sorting and offset/limit pagination to already-scoped rows
 * and returns the bootstrap-table compatible {total, rows} shape.
 */
final class TableQuery
{
    public static function isTableRequest(array $params): bool
    {
        $flag = $params['table'] ?? false;
        if ($flag === true) {
            return true;
        }
        return in_array(strtolower(trim((string) $flag)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param string[] $searchFields
     * @param string[] $sortFields
     * @return array{total:int, rows:array<int, array<string, mixed>>, limit:int, offset:int, sort:string, order:string, search:string}
     */
    public static function apply(
        array $rows,
        array $params,
        array $searchFields,
        array $sortFields,
        string $defaultSort = 'updatedAt',
        string $defaultOrder = 'desc',
    ): array {
        $search = trim((string) ($params['search'] ?? ''));
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $rows = array_values(array_filter($rows, static function (array $row) use ($searchFields, $needle): bool {
                foreach ($searchFields as $field) {
                    if (str_contains(mb_strtolower(self::flatten($row[$field] ?? '')), $needle)) {
                        return true;
                    }
                }
                return false;
            }));
        }

        $sort = (string) ($params['sort'] ?? $defaultSort);
        if (!in_array($sort, $sortFields, true)) {
            $sort = $defaultSort;
        }
        $order = strtolower(trim((string) ($params['order'] ?? $defaultOrder))) === 'asc' ? 'asc' : 'desc';
        $direction = $order === 'asc' ? 1 : -1;
        usort($rows, static function (array $a, array $b) use ($sort, $direction): int {
            $left = $a[$sort] ?? null;
            $right = $b[$sort] ?? null;
            if (is_numeric($left) && is_numeric($right)) {
                $cmp = (float) $left <=> (float) $right;
            } else {
                $cmp = strnatcasecmp((string) ($left ?? ''), (string) ($right ?? ''));
            }
            if ($cmp === 0) {
                $cmp = strnatcasecmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
            }
            return $cmp * $direction;
        });

        $total = count($rows);
        $offset = max(0, (int) ($params['offset'] ?? 0));
        $limit = (int) ($params['limit'] ?? 10);
        if ($limit < 1) {
            $limit = 10;
        }
        $limit = min(100, $limit);
        return [
            'total' => $total,
            'rows' => array_slice($rows, $offset, $limit),
            'limit' => $limit,
            'offset' => $offset,
            'sort' => $sort,
            'order' => $order,
            'search' => $search,
        ];
    }

    private static function flatten(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::flatten($item);
            }
            return implode(' ', $parts);
        }
        return '';
    }
}
