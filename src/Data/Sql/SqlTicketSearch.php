<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use TinyTickets\Dto\TicketFilterDTO;

/**
 * Indexed ticket search query builder shared by SQLite and PostgreSQL.
 *
 * Default scope follows the caller's permission filter and excludes archive
 * rows; archive searches are explicit and term searches over archive rows must
 * be bounded by from/to dates (validated in TicketService). SQLite uses FTS5
 * for active term search when available; PostgreSQL uses tsvector/GIN. Archive
 * term searches are bounded by year partitions/date range. JSON uses a simple
 * substring/token matcher over the active tenant file.
 */
final class SqlTicketSearch
{
    /**
     * @param string[] $statusOrder
     * @param string[] $priorityOrder
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public static function search(
        PDO $pdo,
        string $dialect,
        TicketFilterDTO $filter,
        int $offset,
        int $limit,
        array $statusOrder = [],
        array $priorityOrder = [],
        bool $ftsAvailable = true,
    ): array {
        $parts = [];
        $params = [];
        $archiveScope = ($filter->exactLookup && $filter->archiveScope === 'exclude') ? 'include' : $filter->archiveScope;
        if ($archiveScope !== 'only') {
            [$sql, $partParams] = self::part($dialect, 'active', $filter, $statusOrder, $priorityOrder, $ftsAvailable);
            $parts[] = $sql;
            $params = array_merge($params, $partParams);
        }
        if ($archiveScope !== 'exclude') {
            [$sql, $partParams] = self::part($dialect, 'archive', $filter, $statusOrder, $priorityOrder, $ftsAvailable);
            $parts[] = $sql;
            $params = array_merge($params, $partParams);
        }
        if ($parts === []) {
            return ['items' => [], 'total' => 0];
        }
        $union = implode(' UNION ALL ', $parts);
        $countStmt = $pdo->prepare('SELECT COUNT(*) FROM (' . $union . ') search_rows');
        self::execute($countStmt, $params);
        $total = (int) $countStmt->fetchColumn();
        if ($limit <= 0 || $total === 0) {
            return ['items' => [], 'total' => $total];
        }

        $order = self::orderSql($dialect, $filter->sort, $filter->order, $statusOrder, $priorityOrder);
        $sql = 'SELECT payload, archived_flag FROM (' . $union . ') search_rows ORDER BY ' . $order[0] . ' LIMIT ? OFFSET ?';
        $pageStmt = $pdo->prepare($sql);
        $pageParams = array_merge($params, $order[1], [max(1, $limit), max(0, $offset)]);
        self::execute($pageStmt, $pageParams);
        $items = [];
        foreach ($pageStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
            if (!is_array($payload)) {
                continue;
            }
            $isArchived = (int) ($row['archived_flag'] ?? 0) === 1;
            $payload['archived'] = $isArchived || (bool) ($payload['archived'] ?? false);
            $items[] = $payload;
        }
        return ['items' => $items, 'total' => $total];
    }

    /** @return array{0:string,1:array<int,mixed>} */
    private static function part(string $dialect, string $kind, TicketFilterDTO $filter, array $statusOrder, array $priorityOrder, bool $ftsAvailable): array
    {
        $alias = $kind === 'active' ? 't' : 'a';
        $json = static fn (string $key): string => $kind === 'active'
            ? self::column($alias, $key)
            : self::json($dialect, $alias, $key);
        $where = [];
        $params = [];
        if ($kind === 'active') {
            $where[] = 't.tenant_id = ?';
            $where[] = $dialect === 'pgsql' ? 't.archived = FALSE' : 't.archived = 0';
            $params[] = $filter->tenantId;
        } else {
            $where[] = 'a.tenant_id = ?';
            $where[] = "a.type = 'tickets'";
            $params[] = $filter->tenantId;
            if ($filter->dateFrom !== null) {
                $where[] = 'a.year >= ?';
                $params[] = substr($filter->dateFrom, 0, 4);
            }
            // Archive partitions are keyed by terminal/archive year (>= creation year),
            // so date bounds on createdAt prune only the lower partition bound.

        }

        // Visibility scope is applied in the repository query, not after pagination.
        if ($filter->scope === 'own') {
            $where[] = self::lower($dialect, $json('requesterEmail')) . ' = ?';
            $params[] = strtolower((string) $filter->userEmail);
        } elseif ($filter->scope === 'agent') {
            $clauses = [];
            if ($filter->userId !== null && $filter->userId !== '') {
                $clauses[] = $json('assigneeId') . ' = ?';
                $params[] = $filter->userId;
                $clauses[] = $json('reportedById') . ' = ?';
                $params[] = $filter->userId;
            }
            if ($filter->groupIds !== []) {
                $clauses[] = $json('groupId') . ' IN (' . implode(', ', array_fill(0, count($filter->groupIds), '?')) . ')';
                $params = array_merge($params, array_values($filter->groupIds));
            }
            if ($filter->assetScopeIds !== []) {
                [$assetSql, $assetParams] = self::assetExists($dialect, $alias, $filter->assetScopeIds);
                $clauses[] = $assetSql;
                $params = array_merge($params, $assetParams);
            }
            if ($filter->userEmail !== null && $filter->userEmail !== '') {
                $clauses[] = self::lower($dialect, $json('requesterEmail')) . ' = ?';
                $params[] = strtolower((string) $filter->userEmail);
            }
            if ($clauses === []) {
                $where[] = '1 = 0';
            } else {
                $where[] = '(' . implode(' OR ', $clauses) . ')';
            }
        }

        if ($filter->status !== null && $filter->status !== '') {
            $where[] = $json('status') . ' = ?';
            $params[] = $filter->status;
        }
        if ($filter->statuses !== []) {
            $where[] = $json('status') . ' IN (' . implode(', ', array_fill(0, count($filter->statuses), '?')) . ')';
            $params = array_merge($params, array_values($filter->statuses));
        }
        if ($filter->filterGroupIds !== []) {
            $where[] = $json('groupId') . ' IN (' . implode(', ', array_fill(0, count($filter->filterGroupIds), '?')) . ')';
            $params = array_merge($params, array_values($filter->filterGroupIds));
        }
        foreach (['priority' => $filter->priority, 'category' => $filter->category, 'groupId' => $filter->groupId, 'assigneeId' => $filter->assigneeId, 'reportedById' => $filter->reportedById] as $key => $value) {
            if ($value !== null && $value !== '') {
                $where[] = $json($key) . ' = ?';
                $params[] = $value;
            }
        }
        if ($filter->assetId !== null && $filter->assetId !== '') {
            [$assetSql, $assetParams] = self::assetExists($dialect, $alias, [$filter->assetId]);
            $where[] = $assetSql;
            $params = array_merge($params, $assetParams);
        }
        if ($filter->unassigned) {
            $where[] = '(' . $json('assigneeId') . " IS NULL OR " . $json('assigneeId') . " = '')";
        }
        if ($filter->majorIncident) {
            if ($dialect === 'pgsql') {
                $where[] = "COALESCE((" . self::json($dialect, $alias, 'majorIncident') . ")::boolean, false) = true";
            } else {
                $where[] = self::json($dialect, $alias, 'majorIncident') . ' IN (1, \'1\', \'true\')';
            }
        }
        if ($filter->dateFrom !== null) {
            $where[] = $json('createdAt') . ($kind === 'active' && $dialect === 'pgsql' ? ' >= ?::timestamptz' : ' >= ?');
            $params[] = $filter->dateFrom;
        }
        if ($filter->dateTo !== null) {
            $where[] = $json('createdAt') . ($kind === 'active' && $dialect === 'pgsql' ? ' <= ?::timestamptz' : ' <= ?');
            $params[] = $filter->dateTo;
        }
        if ($kind === 'active' && $filter->searchSince !== null) {
            $where[] = 't.created_at >= ?' . ($dialect === 'pgsql' ? '::timestamptz' : '');
            $params[] = $filter->searchSince;
        }

        $search = trim((string) ($filter->search ?? ''));
        if ($search !== '') {
            $exact = $filter->exactLookup || preg_match('/^(?:INC-\\d+|tkt_[A-Za-z0-9]+)$/i', $search) === 1;
            if ($exact) {
                $isId = str_starts_with(strtolower($search), 'tkt_');
                if ($kind === 'archive') {
                    if ($isId) {
                        $where[] = 'a.id = ?';
                        $params[] = strtolower($search);
                    } else {
                        $where[] = 'a.reference = ?';
                        $params[] = strtolower($search);
                    }
                } elseif ($isId) {
                    $where[] = $json('id') . ' = ?';
                    $params[] = strtolower($search);
                } else {
                    $numberForms = array_values(array_unique([$search, strtoupper($search)]));
                    $where[] = '(' . implode(' OR ', array_fill(0, count($numberForms), $json('number') . ' = ?')) . ')';
                    foreach ($numberForms as $form) {
                        $params[] = $form;
                    }
                }
            } else {
                $tokens = self::tokens($search);
                $ftsQuery = implode(' AND ', array_map(static fn (string $token): string => $token . '*', $tokens));
                if ($tokens === []) {
                    $where[] = '1 = 0';
                } elseif ($kind === 'active' && $dialect === 'sqlite' && $ftsAvailable) {
                    $where[] = 't.id IN (SELECT ticket_id FROM tickets_fts WHERE tenant_id = ? AND tickets_fts MATCH ?)';
                    $params[] = $filter->tenantId;
                    $params[] = $ftsQuery;
                } elseif ($kind === 'archive' && $dialect === 'sqlite' && $ftsAvailable) {
                    $where[] = "a.id IN (SELECT record_id FROM archive_fts WHERE tenant_id = ? AND type = 'tickets' AND archive_fts MATCH ?)";
                    $params[] = $filter->tenantId;
                    $params[] = $ftsQuery;
                } elseif ($dialect === 'pgsql') {
                    $where[] = $alias . ".search_vector @@ to_tsquery('simple'::regconfig, ?::text)";
                    $params[] = implode(' & ', array_map(static fn (string $token): string => $token . ':*', $tokens));
                } else {
                    $haystack = $kind === 'active'
                        ? self::concat($dialect, ['t.number', 't.title', 't.description', 't.requester_name', 't.requester_email', 't.category', 't.resolution_notes'])
                        : self::concat($dialect, array_map(static fn (string $field): string => self::json($dialect, $alias, $field), ['number', 'title', 'description', 'requesterName', 'requesterEmail', 'category', 'resolutionNotes']));
                    foreach ($tokens as $token) {
                        $where[] = self::lower($dialect, $haystack) . " LIKE ? ESCAPE '\\'";
                        $params[] = '%' . self::escapeLike($token) . '%';
                    }
                }
            }
        }

        $columns = [];
        foreach (['id', 'number', 'title', 'status', 'priority', 'category', 'createdAt', 'updatedAt', 'requesterName', 'requesterEmail', 'assigneeId', 'groupId'] as $key) {
            $expr = $json($key);
            if ($dialect === 'pgsql' && $kind === 'archive' && in_array($key, ['createdAt', 'updatedAt'], true)) {
                $expr = "CAST(NULLIF(" . $expr . ", '') AS timestamptz)";
            }
            $columns[] = $expr . ' AS ' . strtolower(preg_replace('/[A-Z]/', '_$0', $key));
        }
        $select = 'SELECT ' . $alias . '.payload AS payload, ' . ($kind === 'active' ? '0' : '1') . ' AS archived_flag, ' . implode(', ', $columns)
            . ' FROM ' . ($kind === 'active' ? 'tickets' : 'archive_records') . ' ' . $alias
            . ' WHERE ' . implode(' AND ', $where);
        return [$select, $params];
    }

    /** @return array{0:string,1:array<int,mixed>} */
    private static function orderSql(string $dialect, string $sort, string $order, array $statusOrder, array $priorityOrder): array
    {
        $direction = strtolower($order) === 'asc' ? 'ASC' : 'DESC';
        $sort = in_array($sort, ['number', 'title', 'status', 'priority', 'category', 'createdAt', 'updatedAt', 'requesterName', 'assigneeId', 'groupId'], true) ? $sort : 'updatedAt';
        $map = [
            'number' => 'number', 'title' => 'title', 'status' => 'status', 'priority' => 'priority',
            'category' => 'category', 'createdAt' => 'created_at', 'updatedAt' => 'updated_at',
            'requesterName' => 'requester_name', 'assigneeId' => 'assignee_id', 'groupId' => 'group_id',
        ];
        $params = [];
        $expr = $map[$sort] ?? 'updated_at';
        if ($sort === 'status' && $statusOrder !== []) {
            $parts = [];
            foreach (array_values($statusOrder) as $index => $value) {
                $parts[] = 'WHEN ? THEN ' . $index;
                $params[] = $value;
            }
            $expr = 'CASE status ' . implode(' ', $parts) . ' ELSE 999 END';
        } elseif ($sort === 'priority' && $priorityOrder !== []) {
            $parts = [];
            foreach (array_values($priorityOrder) as $index => $value) {
                $parts[] = 'WHEN ? THEN ' . $index;
                $params[] = $value;
            }
            $expr = 'CASE priority ' . implode(' ', $parts) . ' ELSE 999 END';
        }
        return [$expr . ' ' . $direction . ', updated_at DESC, id ASC', $params];
    }

    /** @return string[] */
    private static function tokens(string $search): array
    {
        $parts = preg_split('/[^\\p{L}\\p{N}_]+/u', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique(array_slice($parts, 0, 12)));
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private static function column(string $alias, string $key): string
    {
        $map = [
            'id' => 'id', 'number' => 'number', 'title' => 'title', 'status' => 'status', 'priority' => 'priority',
            'category' => 'category', 'createdAt' => 'created_at', 'updatedAt' => 'updated_at',
            'requesterName' => 'requester_name', 'requesterEmail' => 'requester_email',
            'assigneeId' => 'assignee_id', 'groupId' => 'group_id', 'reportedById' => 'reported_by_id',
            'description' => 'description', 'resolutionNotes' => 'resolution_notes', 'majorIncident' => 'major_incident',
        ];
        return $alias . '.' . ($map[$key] ?? $key);
    }

    private static function json(string $dialect, string $alias, string $key): string
    {
        $path = '$.' . $key;
        return $dialect === 'pgsql'
            ? "($alias.payload::jsonb ->> '" . $key . "')"
            : "json_extract($alias.payload, '$path')";
    }

    private static function lower(string $dialect, string $expr): string
    {
        return 'LOWER(CAST(' . $expr . ' AS TEXT))';
    }

    /** @param string[] $expressions */
    private static function concat(string $dialect, array $expressions): string
    {
        if ($dialect === 'pgsql') {
            return "concat_ws(' ', " . implode(', ', $expressions) . ')';
        }
        return implode(" || ' ' || ", array_map(static fn (string $expr): string => 'COALESCE(CAST(' . $expr . " AS TEXT), '')", $expressions));
    }

    /** @param string[] $assetIds @return array{0:string,1:array<int,string>} */
    private static function assetExists(string $dialect, string $alias, array $assetIds): array
    {
        $ids = array_values(array_filter(array_map('strval', $assetIds), static fn (string $id): bool => $id !== ''));
        if ($ids === []) {
            return ['1 = 0', []];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        if ($dialect === 'pgsql') {
            return ["EXISTS (SELECT 1 FROM jsonb_array_elements_text($alias.payload::jsonb -> 'assetIds') je(value) WHERE je.value IN ($placeholders))", $ids];
        }
        return ["EXISTS (SELECT 1 FROM json_each($alias.payload, '$.assetIds') je WHERE je.value IN ($placeholders))", $ids];
    }

    /** @param array<int, mixed> $params */
    private static function execute(\PDOStatement $stmt, array $params): void
    {
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();
    }
}
