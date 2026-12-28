<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Computes the actor's UI gatekeeping projection from registered view
 * descriptors, the shared authorization object policies and the shared role
 * definitions. The browser consumes this projection for navigation, route
 * guards and settings affordances; API endpoints remain the security boundary.
 */
final class UiGatekeepingService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly UiGatekeepingRegistry $registry,
        private readonly WorkspacePluginService $plugins,
    ) {
    }

    /** @return array<string, mixed> */
    public function project(AuthContextDTO $ctx): array
    {
        $roleDefinitions = $this->authorization->registry()->roleDefinitions();
        $apps = [];
        $routes = [];
        foreach ($this->registry->apps() as $appId => $descriptor) {
            $enabled = $this->plugins->isEnabled($ctx->tenant->id, $appId);
            $views = [];
            foreach ($descriptor['views'] as $view) {
                $decision = $enabled
                    ? $this->evaluateView($ctx, $view)
                    : ['allowed' => false, 'reason' => 'app_disabled'];
                $views[$view['id']] = [
                    'id' => $view['id'],
                    'app' => $appId,
                    'route' => $view['route'],
                    'routePatterns' => $view['routePatterns'],
                    'allowed' => $decision['allowed'],
                    'reason' => $decision['reason'],
                    'requirements' => [
                        'allOf' => $view['require'],
                        'anyOf' => $view['anyOf'],
                    ],
                    'nav' => $view['nav'],
                ];
                foreach ($view['routePatterns'] as $pattern) {
                    $routes[] = [
                        'pattern' => $pattern,
                        'route' => $view['route'],
                        'app' => $appId,
                        'view' => $view['id'],
                        'allowed' => $decision['allowed'],
                        'reason' => $decision['reason'],
                    ];
                }
            }
            $apps[$appId] = [
                'id' => $appId,
                'enabled' => $enabled,
                'defaultRoute' => $enabled ? $this->defaultRoute($ctx, $appId, $views, $roleDefinitions) : null,
                'navigation' => $this->navigationGroups($descriptor, $views),
                'views' => $views,
            ];
        }
        return [
            'schema' => UiGatekeepingRegistry::SCHEMA,
            'schemaVersion' => UiGatekeepingRegistry::SCHEMA_VERSION,
            'actor' => [
                'roles' => $ctx->user !== null ? array_values($ctx->user->roles) : [],
                'roleDefinitions' => $this->actorRoleDefinitions($ctx, $roleDefinitions),
                'teamIds' => $ctx->teamIds(),
            ],
            'apps' => $apps,
            'routes' => $routes,
        ];
    }

    /**
     * @param array<string, mixed> $view
     * @return array{allowed:bool,reason:string}
     */
    private function evaluateView(AuthContextDTO $ctx, array $view): array
    {
        $allResults = [];
        foreach ($view['require'] as $condition) {
            $allResults[] = $this->decideCondition($ctx, $view, $condition);
        }
        foreach ($allResults as $result) {
            if (!$result['allowed']) {
                return $result;
            }
        }
        if ($view['anyOf'] !== []) {
            $firstDenied = null;
            $allowed = false;
            foreach ($view['anyOf'] as $condition) {
                $result = $this->decideCondition($ctx, $view, $condition);
                if ($result['allowed']) {
                    $allowed = true;
                    break;
                }
                $firstDenied ??= $result;
            }
            if (!$allowed) {
                return $firstDenied ?? ['allowed' => false, 'reason' => 'any_of_denied'];
            }
        }
        if ($allResults !== [] || $view['anyOf'] !== []) {
            return ['allowed' => true, 'reason' => 'allowed'];
        }
        return ['allowed' => false, 'reason' => 'missing_requirement'];
    }

    /**
     * @param array<string, mixed> $view
     * @param array{object:string,operation:string,scope:string} $condition
     * @return array{allowed:bool,reason:string}
     */
    private function decideCondition(AuthContextDTO $ctx, array $view, array $condition): array
    {
        $decision = $this->authorization->decide(
            $ctx,
            $condition['object'],
            $condition['operation'],
            [
                'id' => 'ui:' . $view['id'],
                'tenantId' => $ctx->tenant->id,
                'scope' => $condition['scope'],
            ]
        );
        return ['allowed' => $decision->allowed, 'reason' => $decision->reason];
    }

    /**
     * @param array<string, mixed> $descriptor
     * @param array<string, array<string, mixed>> $views
     * @return array<int, array<string, mixed>>
     */
    private function navigationGroups(array $descriptor, array $views): array
    {
        $groups = $descriptor['groups'];
        uasort($groups, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        $linksByGroup = [];
        foreach ($views as $view) {
            $nav = $view['nav'];
            if (!$view['allowed'] || !is_array($nav) || ($nav['group'] ?? null) === null) {
                continue;
            }
            $linksByGroup[$nav['group']][] = [
                'view' => $view['id'],
                'key' => $nav['key'],
                'href' => '#' . $view['route'],
                'match' => $view['route'],
                'label' => $nav['label'],
                'labelKey' => $nav['labelKey'],
                'icon' => $nav['icon'],
                'order' => $nav['order'],
            ];
        }
        $out = [];
        foreach ($groups as $groupId => $group) {
            $links = $linksByGroup[$groupId] ?? [];
            if ($links === []) {
                continue;
            }
            usort($links, static fn (array $a, array $b): int => [$a['order'], $a['key']] <=> [$b['order'], $b['key']]);
            $out[] = [
                'id' => $groupId,
                'label' => $group['label'],
                'labelKey' => $group['labelKey'],
                'icon' => $group['icon'],
                'links' => array_map(static function (array $link): array {
                    unset($link['order']);
                    return $link;
                }, $links),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $views
     * @param array<string, array<string, mixed>> $roleDefinitions
     */
    private function defaultRoute(AuthContextDTO $ctx, string $appId, array $views, array $roleDefinitions): ?string
    {
        $roles = $ctx->user !== null ? array_values($ctx->user->roles) : [];
        usort($roles, static fn (string $a, string $b): int => (int) ($roleDefinitions[$b]['rank'] ?? 0) <=> (int) ($roleDefinitions[$a]['rank'] ?? 0));
        foreach ($roles as $roleId) {
            $landing = $roleDefinitions[$roleId]['landingRoutes'][$appId] ?? null;
            if (!is_string($landing) || $landing === '') {
                continue;
            }
            foreach ($views as $view) {
                if ($view['allowed'] && $view['route'] === $landing) {
                    return $landing;
                }
            }
        }
        foreach ($views as $view) {
            if ($view['allowed'] && is_array($view['nav'])) {
                return $view['route'];
            }
        }
        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $roleDefinitions
     * @return array<string, array<string, mixed>>
     */
    private function actorRoleDefinitions(AuthContextDTO $ctx, array $roleDefinitions): array
    {
        $out = [];
        foreach ($ctx->user?->roles ?? [] as $roleId) {
            if (isset($roleDefinitions[$roleId])) {
                $definition = $roleDefinitions[$roleId];
                unset($definition['permissions']);
                $out[$roleId] = $definition;
            }
        }
        return $out;
    }
}
