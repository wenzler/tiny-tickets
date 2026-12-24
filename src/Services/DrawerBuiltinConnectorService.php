<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ScopeCrepeProviderClientInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;

/**
 * Built-in Doc Drawer connector definitions backed by internal Scope Crepe
 * services. Uses caller permissions/ProjectAccessService through
 * WorkItemService; no credentials or external requests are involved.
 */
final class DrawerBuiltinConnectorService
{
    public const PROJECT_ITEMS = 'scope_crepe.project_items';
    public const BACKLOG = 'scope_crepe.backlog';

    public function __construct(
        private readonly ScopeCrepeProviderClientInterface $scopeCrepe,
    ) {
    }

    /** @return string[] */
    public function ids(): array
    {
        return [self::PROJECT_ITEMS, self::BACKLOG];
    }

    public function isBuiltIn(string $connectorId): bool
    {
        return in_array($connectorId, $this->ids(), true);
    }

    /** @return array<int, array<string, mixed>> */
    public function options(): array
    {
        return [
            [
                'id' => self::PROJECT_ITEMS,
                'name' => 'Scope Crepe project items',
                'type' => 'scope_crepe',
                'description' => 'Embed accessible Scope Crepe project work items filtered by project, sprint, type, status, assignee or search.',
                'builtin' => true,
                'operations' => [[
                    'id' => 'items',
                    'label' => 'Project items table',
                    'requiredParams' => ['projectId'],
                    'allowedParams' => ['projectId', 'sprintId', 'type', 'status', 'assigneeId', 'search'],
                ]],
            ],
            [
                'id' => self::BACKLOG,
                'name' => 'Scope Crepe project backlog',
                'type' => 'scope_crepe',
                'description' => 'Embed an accessible Scope Crepe project backlog table with filters and bounded ordering.',
                'builtin' => true,
                'operations' => [[
                    'id' => 'items',
                    'label' => 'Project backlog table',
                    'requiredParams' => ['projectId'],
                    'allowedParams' => ['projectId', 'sprintId', 'type', 'status', 'assigneeId', 'search', 'order', 'direction'],
                ]],
            ],
        ];
    }

    /** @return string[] */
    public function allowedParams(string $connectorId): array
    {
        return match ($connectorId) {
            self::PROJECT_ITEMS => ['projectId', 'sprintId', 'type', 'status', 'assigneeId', 'search'],
            self::BACKLOG => ['projectId', 'sprintId', 'type', 'status', 'assigneeId', 'search', 'order', 'direction'],
            default => [],
        };
    }

    /** @param array<string, mixed> $params @return array<string, string> */
    public function validateParams(string $connectorId, array $params): array
    {
        if (!$this->isBuiltIn($connectorId)) {
            throw HttpException::notFound('Connector not found.', 'drawer_connector_not_found');
        }
        $allowed = array_fill_keys($this->allowedParams($connectorId), true);
        $clean = [];
        $errors = [];
        foreach ($params as $key => $value) {
            if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,40}$/', $key) !== 1) {
                $errors['params'] = 'Connector parameter names must use letters, digits and underscores.';
                break;
            }
            if (!isset($allowed[$key])) {
                $errors['params'] = sprintf('Parameter "%s" is not allowed for %s.', $key, $connectorId);
                break;
            }
            if (!is_scalar($value)) {
                $errors['params'] = sprintf('Parameter "%s" must be a scalar value.', $key);
                break;
            }
            $string = is_bool($value) ? ($value ? 'true' : 'false') : trim((string) $value);
            if (strlen($string) > 500) {
                $errors['params'] = sprintf('Parameter "%s" is too long.', $key);
                break;
            }
            if ($string !== '') {
                $clean[$key] = $string;
            }
        }
        if (!isset($clean['projectId']) || $clean['projectId'] === '') {
            $errors['params'] = 'Missing required connector parameter: projectId.';
        }
        foreach (['order', 'direction'] as $key) {
            if (isset($clean[$key]) && !in_array($clean[$key], $key === 'order' ? ['rank', 'reference', 'priority', 'status', 'updated', 'title'] : ['asc', 'desc'], true)) {
                $errors['params'] = $key === 'order'
                    ? 'Parameter "order" must be rank, reference, priority, status, updated or title.'
                    : 'Parameter "direction" must be asc or desc.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return $clean;
    }

    /**
     * Execute a built-in connector with the caller's Scope Crepe permissions.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function execute(AuthContextDTO $ctx, string $connectorId, array $params, int $maxRows = 200, int $maxColumns = 40): array
    {
        $clean = $this->validateParams($connectorId, $params);
        $projectId = $clean['projectId'];
        $project = $this->scopeCrepe->projectShow($ctx, $projectId);
        $listParams = [
            'projectId' => $projectId,
            'sprintId' => $clean['sprintId'] ?? '',
            'type' => $clean['type'] ?? '',
            'status' => $clean['status'] ?? '',
            'assigneeId' => $clean['assigneeId'] ?? '',
            'search' => $clean['search'] ?? '',
        ];
        // WorkItemService::list enforces ProjectAccessService visibility and filters.
        $result = $this->scopeCrepe->workItemList($ctx, $listParams);
        $rows = $result['rows'];
        if ($connectorId === self::BACKLOG) {
            $order = $clean['order'] ?? 'rank';
            $direction = $clean['direction'] ?? ($order === 'updated' ? 'desc' : 'asc');
            $multiplier = $direction === 'desc' ? -1 : 1;
            usort($rows, static function (array $a, array $b) use ($order, $multiplier): int {
                $cmp = match ($order) {
                    'reference' => strnatcasecmp((string) ($a['reference'] ?? ''), (string) ($b['reference'] ?? '')),
                    'priority' => ((int) ($a['priorityRank'] ?? 99) <=> (int) ($b['priorityRank'] ?? 99)) ?: strnatcasecmp((string) ($a['reference'] ?? ''), (string) ($b['reference'] ?? '')),
                    'status' => strcasecmp((string) ($a['status'] ?? ''), (string) ($b['status'] ?? '')) ?: ((int) ($a['rank'] ?? 0) <=> (int) ($b['rank'] ?? 0)),
                    'updated' => strcmp((string) ($a['updatedAt'] ?? ''), (string) ($b['updatedAt'] ?? '')),
                    'title' => strnatcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? '')),
                    default => ((int) ($a['rank'] ?? 0) <=> (int) ($b['rank'] ?? 0)) ?: strnatcasecmp((string) ($a['reference'] ?? ''), (string) ($b['reference'] ?? '')),
                };
                return $multiplier * $cmp;
            });
        }
        $columns = $connectorId === self::BACKLOG
            ? [
                ['key' => 'reference', 'label' => 'Reference'],
                ['key' => 'type', 'label' => 'Type'],
                ['key' => 'title', 'label' => 'Title'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'priority', 'label' => 'Priority'],
                ['key' => 'assigneeName', 'label' => 'Assignee'],
                ['key' => 'sprintName', 'label' => 'Sprint'],
                ['key' => 'epicReference', 'label' => 'Epic'],
                ['key' => 'storyPoints', 'label' => 'Points'],
            ]
            : [
                ['key' => 'reference', 'label' => 'Reference'],
                ['key' => 'type', 'label' => 'Type'],
                ['key' => 'title', 'label' => 'Title'],
                ['key' => 'status', 'label' => 'Status'],
                ['key' => 'priority', 'label' => 'Priority'],
                ['key' => 'assigneeName', 'label' => 'Assignee'],
                ['key' => 'sprintName', 'label' => 'Sprint'],
                ['key' => 'storyPoints', 'label' => 'Points'],
                ['key' => 'updatedAt', 'label' => 'Updated'],
            ];
        $columns = array_slice($columns, 0, max(1, $maxColumns));
        $total = count($rows);
        $rows = array_slice($rows, 0, max(1, $maxRows));
        $projected = [];
        foreach ($rows as $row) {
            $out = [];
            foreach ($columns as $column) {
                $value = $row[$column['key']] ?? '';
                if (is_array($value) || is_object($value)) {
                    $value = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
                if (is_bool($value)) {
                    $value = $value ? 'true' : 'false';
                }
                $value = $value === null ? '' : (string) $value;
                if (mb_strlen($value) > 2000) {
                    $value = mb_substr($value, 0, 2000) . '...';
                }
                $out[$column['key']] = $value;
            }
            $projected[] = $out;
        }
        $label = $connectorId === self::BACKLOG ? 'Project backlog' : 'Project items';
        return [
            'kind' => 'table',
            'columns' => $columns,
            'rows' => $projected,
            'total' => $total,
            'truncated' => $total > count($projected),
            'title' => $label . ' - ' . (string) ($project['key'] ?? '') . ' ' . (string) ($project['name'] ?? ''),
            'generatedAt' => Dates::now(),
        ];
    }
}
