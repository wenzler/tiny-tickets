#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Generate or verify docs/api/openapi.json from registered module routes and
 * core authorization policy descriptors. No external dependencies are used.
 *
 * Usage:
 *   php bin/openapi.php --write
 *   php bin/openapi.php --check
 */

$root = dirname(__DIR__);
require $root . '/src/Autoload.php';

use TinyTickets\Apps\CoreAppRuntimeProvider;
use TinyTickets\Contracts\AppModelContributorInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Forms\FormRegistry;
use TinyTickets\Services\AppModelRegistry;
use TinyTickets\Services\AppModelRouteCompiler;
use TinyTickets\Services\AttributeRegistry;
use TinyTickets\Services\AuthorizationPolicyRegistry;
use TinyTickets\Services\CapabilityRegistry;
use TinyTickets\Services\RolePackRegistry;
use TinyTickets\Services\RoutePolicyCatalog;
use TinyTickets\Support\ItsmConfig;

function moduleClasses(string $root): array
{
    $out = [];
    foreach (glob($root . '/src/Modules/*Module.php') ?: [] as $file) {
        $class = 'TinyTickets\\Modules\\' . basename($file, '.php');
        if (!class_exists($class)) {
            continue;
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract()) {
            continue;
        }
        $out[$class] = $file;
    }
    ksort($out);
    return $out;
}

function moduleCatalog(string $root): array
{
    $doc = json_decode((string) file_get_contents($root . '/config/plugins.json'), true, 512, JSON_THROW_ON_ERROR);
    $moduleApp = [];
    $apps = [];
    foreach (($doc['apps'] ?? []) as $app) {
        if (!is_array($app) || !isset($app['id'])) {
            continue;
        }
        $appId = (string) $app['id'];
        $apps[$appId] = $app;
        foreach (($app['moduleIds'] ?? []) as $moduleId) {
            $moduleApp[(string) $moduleId] = $appId;
        }
    }
    return [$moduleApp, $apps];
}

function routeExpression(string $expr, array $vars, string $file): string
{
    $expr = trim($expr);
    $parts = preg_split('/\s*\.\s*/', $expr);
    $out = '';
    foreach (is_array($parts) ? $parts : [] as $part) {
        $part = trim($part);
        if (preg_match("/^'([^']*)'$/", $part, $m) === 1) {
            $out .= $m[1];
            continue;
        }
        if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)$/', $part, $m) === 1 && isset($vars[$m[1]])) {
            $out .= $vars[$m[1]];
            continue;
        }
        throw new RuntimeException('Unsupported route expression "' . $expr . '" in ' . $file);
    }
    return $out;
}

function appModelRouteCompilerForRoot(string $root): ?AppModelRouteCompiler
{
    static $cache = [];
    if (array_key_exists($root, $cache)) {
        return $cache[$root];
    }
    $appsDoc = json_decode((string) file_get_contents($root . '/config/plugins.json'), true, 512, JSON_THROW_ON_ERROR);
    $contributors = [[new CoreAppRuntimeProvider(), 'core']];
    foreach (($appsDoc['apps'] ?? []) as $appDef) {
        if (!is_array($appDef)) {
            continue;
        }
        $providerClass = trim((string) ($appDef['runtimeProvider'] ?? ''));
        if ($providerClass === '' || !class_exists($providerClass) || !is_subclass_of($providerClass, \TinyTickets\Contracts\AppRuntimeProviderInterface::class)) {
            continue;
        }
        try {
            $provider = new $providerClass();
        } catch (Throwable) {
            continue;
        }
        if ($provider instanceof AppModelContributorInterface) {
            $contributors[] = [$provider, (string) ($appDef['id'] ?? $provider->appId())];
        }
    }
    if ($contributors === []) {
        $cache[$root] = null;
        return null;
    }
    $config = ItsmConfig::fromPath($root . '/config/itsm');
    $forms = FormRegistry::fromDirectory($root . '/config/forms');
    $policies = new AuthorizationPolicyRegistry($config);
    $capabilities = new CapabilityRegistry($config);
    $rolePacks = new RolePackRegistry($capabilities);
    $attributes = new AttributeRegistry($config);
    $models = new AppModelRegistry($forms, $policies, null, $capabilities, $rolePacks, $attributes);
    foreach ($contributors as [$provider, $appId]) {
        $models->registerContributor($provider, $appId);
    }
    $models->validate();
    $compiler = new AppModelRouteCompiler($models);
    $cache[$root] = $compiler;
    return $compiler;
}

function extractRoutes(string $root): array
{
    [$moduleApp, $apps] = moduleCatalog($root);
    $routes = [];
    foreach (moduleClasses($root) as $class => $file) {
        $instance = new $class();
        $moduleId = method_exists($instance, 'id') ? (string) $instance->id() : strtolower(str_replace('Module', '', basename($file, '.php')));
        $appId = $moduleApp[$moduleId] ?? (isset($apps[$moduleId]) ? $moduleId : 'core');
        $source = (string) file_get_contents($file);
        $vars = [];
        if (preg_match_all('/^\s*\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*\'([^\']*)\';\s*$/m', $source, $varMatches, PREG_SET_ORDER) > 0) {
            foreach ($varMatches as $match) {
                $vars[$match[1]] = $match[2];
            }
        }
        if (preg_match_all('/\$router->(get|post|patch|put|delete)\(\s*([^,\n]+),/', $source, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $method = strtoupper($match[1]);
                $path = routeExpression($match[2], $vars, $file);
                if (!str_starts_with($path, '/api')) {
                    throw new RuntimeException('Route path must start with /api in ' . $file . ': ' . $path);
                }
                $key = $method . ' ' . $path;
                if (isset($routes[$key])) {
                    throw new RuntimeException('Duplicate route ' . $key . ' in ' . $file);
                }
                $routes[$key] = [
                    'method' => $method,
                    'path' => $path,
                    'module' => $moduleId,
                    'appId' => $appId,
                    'source' => basename($file),
                ];
            }
        }
    }
    $appModelCompiler = appModelRouteCompilerForRoot($root);
    if ($appModelCompiler !== null) {
        foreach ($appModelCompiler->routes() as $modelRoute) {
            $key = $modelRoute['method'] . ' ' . $modelRoute['path'];
            if (isset($routes[$key])) {
                throw new RuntimeException('Duplicate route ' . $key . ' between AppModel app ' . $modelRoute['appId'] . ' and module routes.');
            }
            $routes[$key] = $modelRoute;
        }
    }
    uasort($routes, static function (array $a, array $b): int {
        $pathCmp = strcmp($a['path'], $b['path']);
        if ($pathCmp !== 0) {
            return $pathCmp;
        }
        $order = ['GET' => 1, 'POST' => 2, 'PUT' => 3, 'PATCH' => 4, 'DELETE' => 5];
        return ($order[$a['method']] ?? 99) <=> ($order[$b['method']] ?? 99);
    });
    return array_values($routes);
}

function appRuntimeProvidersForRoot(string $root): array
{
    $appsDoc = json_decode((string) file_get_contents($root . '/config/plugins.json'), true, 512, JSON_THROW_ON_ERROR);
    $providers = [new CoreAppRuntimeProvider()];
    foreach (($appsDoc['apps'] ?? []) as $appDef) {
        if (!is_array($appDef)) {
            continue;
        }
        $providerClass = trim((string) ($appDef['runtimeProvider'] ?? ''));
        if ($providerClass === '' || !class_exists($providerClass) || !is_subclass_of($providerClass, \TinyTickets\Contracts\AppRuntimeProviderInterface::class)) {
            continue;
        }
        try {
            $providers[] = new $providerClass();
        } catch (Throwable) {
            continue;
        }
    }
    return $providers;
}

function policyRegistry(string $root): AuthorizationPolicyRegistry
{
    [$moduleApp] = moduleCatalog($root);
    $registry = new AuthorizationPolicyRegistry(ItsmConfig::fromPath($root . '/config/itsm'));
    foreach (appRuntimeProvidersForRoot($root) as $provider) {
        if (!$provider instanceof \TinyTickets\Contracts\AppModelContributorInterface) {
            continue;
        }
        $descriptor = $provider->appModel();
        if ($descriptor instanceof \TinyTickets\Model\AppModelDefinition) {
            $capabilities = array_map(static fn ($cap): string => $cap->id, array_values($descriptor->capabilities));
            $packs = $descriptor->rolePacks;
        } elseif (is_array($descriptor)) {
            $capabilities = [];
            foreach (is_array($descriptor['capabilities'] ?? null) ? $descriptor['capabilities'] : [] as $cap) {
                if (is_array($cap) && is_string($cap['id'] ?? null)) $capabilities[] = $cap['id'];
                elseif (is_string($cap)) $capabilities[] = $cap;
            }
            $packs = is_array($descriptor['rolePacks'] ?? null) ? $descriptor['rolePacks'] : [];
        } else {
            $capabilities = [];
            $packs = [];
        }
        $registry->registerPermissions($capabilities);
        foreach ($packs as $pack) {
            $roles = $pack instanceof \TinyTickets\Model\RolePackDefinition ? $pack->roles : (is_array($pack) && is_array($pack['roles'] ?? null) ? $pack['roles'] : []);
            foreach ($roles as $role) {
                if ($role instanceof \TinyTickets\Model\RoleDefinition) {
                    $metadata = $role->metadata;
                    $permissions = array_values(array_unique(array_merge($role->capabilities, is_array($metadata['authContextPermissions'] ?? null) ? $metadata['authContextPermissions'] : [])));
                    $registry->registerRole([
                        'id' => $role->id, 'label' => $role->label, 'description' => $role->description,
                        'rank' => $metadata['rank'] ?? 0, 'color' => $metadata['color'] ?? 'secondary',
                        'platformScoped' => $metadata['platformScoped'] ?? in_array('platform', $role->allowedScopes, true),
                        'landingRoutes' => is_array($metadata['landingRoutes'] ?? null) ? $metadata['landingRoutes'] : [],
                        'permissions' => $permissions,
                    ]);
                } elseif (is_array($role)) {
                    $metadata = is_array($role['metadata'] ?? null) ? $role['metadata'] : [];
                    $permissions = array_values(array_unique(array_merge(is_array($role['capabilities'] ?? null) ? $role['capabilities'] : [], is_array($metadata['authContextPermissions'] ?? null) ? $metadata['authContextPermissions'] : [])));
                    $registry->registerRole([
                        'id' => (string) ($role['id'] ?? ''), 'label' => (string) ($role['label'] ?? ($role['id'] ?? '')),
                        'description' => (string) ($role['description'] ?? ''), 'rank' => $metadata['rank'] ?? 0,
                        'color' => $metadata['color'] ?? 'secondary',
                        'platformScoped' => $metadata['platformScoped'] ?? in_array('platform', is_array($role['allowedScopes'] ?? null) ? $role['allowedScopes'] : [], true),
                        'landingRoutes' => is_array($metadata['landingRoutes'] ?? null) ? $metadata['landingRoutes'] : [],
                        'permissions' => $permissions,
                    ]);
                }
            }
        }
    }
    foreach (moduleClasses($root) as $class => $file) {
        $instance = new $class();
        if (!$instance instanceof AuthorizationPolicyContributorInterface) {
            continue;
        }
        $moduleId = method_exists($instance, 'id') ? (string) $instance->id() : 'core';
        $appId = $moduleApp[$moduleId] ?? 'core';
        $registry->registerContributor($instance, $appId);
    }
    foreach (appRuntimeProvidersForRoot($root) as $provider) {
        if ($provider instanceof AuthorizationPolicyContributorInterface) {
            $registry->registerContributor($provider, $provider->appId());
        }
    }
    return $registry;
}

function policyCatalog(string $root): array
{
    return policyRegistry($root)->catalogMetadata();
}

function botRouteDescription(string $method, string $path, string $module): ?string
{
    if ($path === '/api/tickets' && $method === 'GET') {
        return 'Search/list incidents visible to the acting bot or user within queue/CI scope; supports search, status, priority, assigneeId, groupId, offset, limit, sort, order, archived, from and to. Exact reference/id lookups resolve active and archived partitions; default term search is active/recent and historical/archive term search requires bounded from/to dates.';
    }
    if ($path === '/api/tickets' && $method === 'POST') {
        return 'Create an incident as the acting actor with timeline attribution to the bot service account.';
    }
    if ($path === '/api/tickets/{id}' && $method === 'GET') {
        return 'Inspect one incident with its access map, timeline, SLA state and comments permitted for the actor.';
    }
    if ($path === '/api/tickets/{id}' && $method === 'PATCH') {
        return 'Update incident fields (status, resolutionCode, assigneeId, groupId, priority, category, tags) subject to actor policy and workflow transitions; assignment/routing changes require assign/update capability and target eligibility.';
    }
    if ($path === '/api/tickets/{id}/comments' && $method === 'POST') {
        return 'Add a public or visibility=internal comment to an incident; internal comments require tickets.commentInternal and are hidden from requesters.';
    }
    if ($path === '/api/tickets/dashboard' && $method === 'GET') {
        return 'Scoped incident dashboard counters and attention lists.';
    }
    return null;
}

function operationId(string $method, string $path, array &$used): string
{
    $parts = explode('/', trim($path, '/'));
    $clean = [];
    foreach ($parts as $part) {
        if (preg_match('/^\{([^}]+)\}$/', $part, $m) === 1) {
            $clean[] = 'By' . ucfirst(preg_replace('/[^A-Za-z0-9]/', '', $m[1]) ?? $m[1]);
        } else {
            $seg = preg_replace('/[^A-Za-z0-9]+/', ' ', $part) ?? $part;
            $clean[] = str_replace(' ', '', ucwords($seg));
        }
    }
    $base = strtolower($method) . implode('', $clean);
    $base = preg_replace('/[^A-Za-z0-9]/', '', $base) ?: strtolower($method) . 'Operation';
    $id = $base;
    $n = 2;
    while (isset($used[$id])) {
        $id = $base . $n++;
    }
    $used[$id] = true;
    return $id;
}

function sampleRequest(array $route): ?array
{
    $key = $route['method'] . ' ' . $route['path'];
    $examples = [
        'POST /api/auth/login' => ['email' => 'bot.service@example.test', 'password' => 'Str0ngPassword!123'],
        'POST /api/users/{id}/tokens' => ['name' => 'incident-resolver-bot', 'type' => 'full'],
        'POST /api/tickets' => ['title' => 'POS terminals offline', 'description' => 'All store terminals cannot reach the payment gateway.', 'category' => 'network', 'impact' => 'high', 'urgency' => 'high', 'requesterName' => 'Store Manager', 'requesterEmail' => 'store.manager@example.test'],
        'PATCH /api/tickets/{id}' => ['status' => 'in_progress', 'assigneeId' => 'usr_agent', 'groupId' => 'grp_service_desk'],
        'POST /api/tickets/{id}/comments' => ['body' => 'Gateway connection restored; monitoring for 15 minutes.', 'visibility' => 'public'],
        'POST /api/platform/app-tokens/exchange' => ['appId' => 'work_plaza', 'providerApp' => 'tiny_tickets', 'scopes' => ['service_requests:read']],
        'POST /api/data-changes/{id}/approve' => ['note' => 'Approved for production use.'],
        'POST /api/governance/lifecycle/drawers/{id}/restore' => ['dryRun' => false],
    ];
    if (isset($examples[$key])) {
        return $examples[$key];
    }
    if ($route['method'] === 'GET' || $route['method'] === 'DELETE') {
        return null;
    }
    return [];
}

function schemaRef(string $name): array
{
    return ['$ref' => '#/components/schemas/' . $name];
}

function responseRef(string $name): array
{
    return ['$ref' => '#/components/responses/' . $name];
}

function buildSpec(string $root): array
{
    $routes = extractRoutes($root);
    $registry = policyRegistry($root);
    $catalog = $registry->catalogMetadata();
    $routePolicy = new RoutePolicyCatalog($registry, appModelRouteCompilerForRoot($root));
    $itsm = ItsmConfig::fromPath($root . '/config/itsm');
    $configIds = static function (array $items): array {
        $ids = [];
        foreach ($items as $item) {
            if (is_array($item) && isset($item['id']) && is_scalar($item['id']) && trim((string) $item['id']) !== '') {
                $ids[] = trim((string) $item['id']);
            }
        }
        return array_values(array_unique($ids));
    };
    $incidentEnums = [
        'status' => $itsm->statusIds(),
        'priority' => $itsm->priorityIds(),
        'impact' => $configIds($itsm->impacts()),
        'urgency' => $configIds($itsm->urgencies()),
        'category' => $itsm->categoryIds(),
        'channel' => $itsm->channelIds(),
        'resolutionCode' => $configIds($itsm->resolutionCodes()),
    ];
    $specificRequestSchemas = [
        'POST /api/tickets' => 'IncidentCreate',
        'PATCH /api/tickets/{id}' => 'IncidentUpdate',
        'POST /api/tickets/{id}/comments' => 'IncidentCommentCreate',
    ];
    $appsDoc = json_decode((string) file_get_contents($root . '/config/plugins.json'), true, 512, JSON_THROW_ON_ERROR);
    $providerOperationMetadata = [];
    foreach (($appsDoc['apps'] ?? []) as $appDef) {
        if (!is_array($appDef)) {
            continue;
        }
        $providerClass = trim((string) ($appDef['runtimeProvider'] ?? ''));
        if ($providerClass === '' || !class_exists($providerClass) || !is_subclass_of($providerClass, \TinyTickets\Contracts\AppRuntimeProviderInterface::class)) {
            continue;
        }
        try {
            $providerInstance = new $providerClass();
            foreach ($providerInstance->operations() as $providerOperation) {
                if ($providerOperation instanceof \TinyTickets\Apps\AppProviderOperation) {
                    $providerOperationMetadata[] = $providerOperation->metadata();
                }
            }
        } catch (Throwable) {
            continue;
        }
    }
    $appInfo = json_decode((string) @file_get_contents($root . '/config/itsm/app.json'), true);
    $version = is_array($appInfo) ? (string) ($appInfo['version'] ?? '1.0.0') : '1.0.0';
    $federationInfo = json_decode((string) @file_get_contents($root . '/config/itsm/federation.json'), true);
    $federationConfig = is_array($federationInfo['federation'] ?? null) ? $federationInfo['federation'] : [];

    $paths = [];
    $tags = [];
    $usedOperationIds = [];
    $moduleCounts = [];
    $policyRouteCount = 0;

    foreach ($routes as $route) {
        $method = strtolower($route['method']);
        $path = $route['path'];
        $meta = $routePolicy->metadata($route['method'], $path);
        $auth = [
            'mode' => $meta['authMode'],
            'security' => $meta['security'],
            'appScopes' => $meta['appScopes'],
            'description' => $meta['authNote'],
        ];
        $policy = [
            'objectType' => $meta['objectType'],
            'operations' => $meta['operations'],
            'permissions' => $meta['permissions'],
            'operationPolicies' => $meta['operationPolicies'],
            'scopeTypes' => $meta['scopeTypes'],
            'capabilityOnly' => $meta['capabilityOnly'],
            'overrideRoles' => $meta['overrideRoles'],
        ];
        if ($policy['objectType'] !== null) {
            $policyRouteCount++;
        }
        $moduleCounts[$route['module']] = ($moduleCounts[$route['module']] ?? 0) + 1;
        $tags[$route['module']] = [
            'name' => $route['module'],
            'description' => 'Routes registered by module ' . $route['module'] . ' (app ' . $route['appId'] . ').',
        ];

        $parameters = [];
        if (preg_match_all('/\{([^}]+)\}/', $path, $paramMatches) > 0) {
            foreach (array_values(array_unique($paramMatches[1])) as $param) {
                $parameters[] = [
                    'name' => $param,
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                    'description' => 'Path identifier for ' . $param . '.',
                ];
            }
        }
        if ($method === 'get' && !str_ends_with($path, '}') && !str_contains($path, '/export') && !str_contains($path, '/download') && !str_contains($path, '/pdf')) {
            foreach (['limit', 'offset', 'search', 'sort', 'order', 'status', 'archived', 'from', 'to'] as $paramName) {
                $parameters[] = ['$ref' => '#/components/parameters/' . ucfirst($paramName)];
            }
        }
        if (in_array($method, ['post', 'patch', 'put', 'delete'], true)) {
            $parameters[] = ['$ref' => '#/components/parameters/CsrfToken'];
        }

        $operation = [
            'operationId' => operationId($route['method'], $path, $usedOperationIds),
            'tags' => [$route['module']],
            'summary' => $route['method'] . ' ' . $path,
            'description' => botRouteDescription($route['method'], $path, $route['module'])
                ?? ($route['method'] . ' endpoint owned by module ' . $route['module'] . ' (app ' . $route['appId'] . '). Authentication: ' . $auth['mode'] . '.'),
            'parameters' => $parameters,
            'responses' => [
                '200' => [
                    'description' => 'Successful JSON response envelope (or exported artifact for download endpoints).',
                    'content' => [
                        'application/json' => [
                            'schema' => schemaRef('JsonEnvelope'),
                            'example' => ['data' => new stdClass()],
                        ],
                    ],
                ],
                '400' => responseRef('BadRequest'),
                '401' => responseRef('Unauthorized'),
                '403' => responseRef('Forbidden'),
                '404' => responseRef('NotFound'),
                '409' => responseRef('Conflict'),
                '422' => responseRef('ValidationError'),
                '429' => responseRef('TooManyRequests'),
                '500' => responseRef('ServerError'),
            ],
            'security' => $auth['security'],
            'x-tiny-tickets' => [
                'module' => $route['module'],
                'appId' => $route['appId'],
                'source' => $route['source'],
                'authMode' => $auth['mode'],
                'auditEvent' => in_array($method, ['post', 'patch', 'put', 'delete'], true),
                'policy' => [
                    'objectType' => $policy['objectType'],
                    'operations' => $policy['operations'],
                    'permissions' => $policy['permissions'],
                    'operationPolicies' => $policy['operationPolicies'],
                    'scopeTypes' => $policy['scopeTypes'],
                    'capabilityOnly' => $policy['capabilityOnly'],
                    'overrideRoles' => $policy['overrideRoles'],
                ],
                'appScopes' => $auth['appScopes'],
                'authNote' => $auth['description'],
                'coverage' => $meta['coverage'],
                'coverageNote' => $meta['coverageNote'],
            ],
        ];

        if (str_contains($path, '/export') || str_contains($path, '/download') || str_contains($path, '/pdf') || str_contains($path, '/bundle')) {
            $media = ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]];
            if (str_contains($path, '/pdf')) {
                $media['application/pdf'] = ['schema' => ['type' => 'string', 'format' => 'binary']];
            }
            if (str_contains($path, '/export')) {
                $media['text/csv'] = ['schema' => ['type' => 'string']];
            }
            $operation['responses']['200']['content'] = array_merge($media, $operation['responses']['200']['content']);
        }

        if ($method === 'post') {
            $operation['responses']['201'] = [
                'description' => 'Created resource response envelope.',
                'content' => ['application/json' => ['schema' => schemaRef('JsonEnvelope')]],
            ];
        }

        if (in_array($method, ['post', 'patch', 'put'], true)) {
            $sample = sampleRequest($route);
            $routeKey = $route['method'] . ' ' . $path;
            $schema = isset($specificRequestSchemas[$routeKey])
                ? schemaRef($specificRequestSchemas[$routeKey])
                : ($sample !== null && $sample !== [] ? [
                    'type' => 'object',
                    'properties' => array_combine(array_keys($sample), array_map(static function (mixed $value): array {
                        if (is_bool($value)) {
                            return ['type' => 'boolean'];
                        }
                        if (is_int($value) || is_float($value)) {
                            return ['type' => 'number'];
                        }
                        if (is_array($value)) {
                            return ['type' => 'array', 'items' => ['type' => 'string']];
                        }
                        return ['type' => 'string'];
                    }, array_values($sample))),
                    'additionalProperties' => true,
                ] : schemaRef('JsonObject'));
            $content = [
                'application/json' => [
                    'schema' => $schema,
                    'example' => $sample === null ? new stdClass() : $sample,
                ],
            ];
            if (preg_match('#/(upload|import|evidence|attachments|files)(/|$)#', $path) === 1) {
                $content['multipart/form-data'] = [
                    'schema' => [
                        'type' => 'object',
                        'properties' => [
                            'file' => ['type' => 'string', 'format' => 'binary'],
                        ],
                        'additionalProperties' => true,
                    ],
                ];
            }
            $operation['requestBody'] = [
                'required' => false,
                'description' => 'JSON request body; field validation errors return 422 with error.details.fields/fieldErrors.',
                'content' => $content,
            ];
        }

        $paths[$path][$method] = $operation;
    }

    ksort($paths);
    ksort($tags);

    $catalogExtension = [
        'schema' => $catalog['schema'] ?? 'tiny-tickets-security-catalog-v1',
        'schemaVersion' => $catalog['schemaVersion'] ?? 1,
        'scopeTypes' => $catalog['scopeTypes'] ?? [],
        'permissions' => $catalog['permissions'] ?? [],
        'roles' => $catalog['roles'] ?? [],
        'reasonCodes' => $catalog['reasonCodes'] ?? [],
        'objectTypes' => $catalog['objectTypes'] ?? [],
        'routeCoverage' => array_merge($routePolicy->coverageReport($routes), [
            'policyMappedRoutes' => $policyRouteCount,
            'modules' => array_values(array_map(static fn (array $tag): string => $tag['name'], array_values($tags))),
            'moduleRouteCounts' => array_ksort_recursive_copy($moduleCounts),
        ]),
    ];

    $spec = [
        'openapi' => '3.1.0',
        'info' => [
            'title' => 'Tiny Tickets API',
            'version' => $version,
            'description' => 'Versioned HTTP/JSON API contract for Tiny Tickets human users and API-only bot/service actors. Bots are ordinary API-only tenant users with roles, scoped assignments, support groups and bearer tokens; no sidecar assistant, model call or suggestion feed is part of this contract.',
            'contact' => ['name' => 'Tiny Tickets maintainers'],
            'license' => ['name' => 'Proprietary'],
        ],
        'servers' => [
            ['url' => '/', 'description' => 'Current Tiny Tickets installation (may be mounted under a base path such as /tickets).'],
        ],
        'tags' => array_values($tags),
        'security' => [['bearerAuth' => []], ['cookieAuth' => []]],
        'paths' => $paths,
        'components' => [
            'securitySchemes' => [
                'bearerAuth' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'bearerFormat' => 'tt_ API token (or ttapp_ delegated app token on /api/apps, /api/provider and /api/tiny-tickets/v1/portal)',
                    'description' => 'Authorization: Bearer tt_... API token. API-only service/bot accounts cannot use interactive form login or HTTP Basic; issue a full token bound to the bot account roles/scopes. Delegated app tokens use ttapp_... with caller/provider audience and scope subset; peer-bound tokens also carry install-peer trust claims.',
                ],
                'cookieAuth' => [
                    'type' => 'apiKey',
                    'in' => 'cookie',
                    'name' => 'tiny_tickets_sid',
                    'description' => 'Interactive browser session cookie. Mutations using cookie auth also require the X-CSRF-Token header.',
                ],
            ],
            'parameters' => [
                'Limit' => ['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'description' => 'Maximum rows to return (bounded by endpoint; typically 1-100 or documented read-model limit).'],
                'Offset' => ['name' => 'offset', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 0], 'description' => 'Zero-based row offset for pagination.'],
                'Search' => ['name' => 'search', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Optional text search filter.'],
                'Sort' => ['name' => 'sort', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Field name to sort by (endpoint-specific allow-list).'],
                'Order' => ['name' => 'order', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc']], 'description' => 'Sort direction.'],
                'Status' => ['name' => 'status', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Optional status filter (workflow status enum values are defined in module metadata and config; raw status codes only).'],
                'Archived' => ['name' => 'archived', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['exclude', 'include', 'only']], 'description' => 'Incident archive scope (default exclude). Archived term search requires bounded from and to dates.'],
                'From' => ['name' => 'from', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Optional inclusive start date/timestamp bound (YYYY-MM-DD or ISO-8601 UTC). Term searches over history require both from and to.'],
                'To' => ['name' => 'to', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Optional inclusive end date/timestamp bound (YYYY-MM-DD or ISO-8601 UTC).'],
                'CsrfToken' => ['name' => 'X-CSRF-Token', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string'], 'description' => 'Required for cookie-authenticated mutations from the browser; not required for Bearer API token requests.'],
            ],
            'schemas' => [
                'JsonObject' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'JSON object payload; fields are documented per module/controller and validated server-side.'],
                'JsonEnvelope' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'properties' => [
                        'data' => ['description' => 'Primary response payload (object, array or scalar depending on endpoint).'],
                        'meta' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Optional response metadata such as pending maker-checker state.'],
                        'total' => ['type' => 'integer'],
                        'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
                        'access' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Standard object/operation access map derived from core authorization decisions.'],
                        'permissions' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Legacy permission hints retained during migration; prefer access maps.'],
                    ],
                ],
                'ErrorEnvelope' => [
                    'type' => 'object',
                    'required' => ['error'],
                    'properties' => [
                        'error' => schemaRef('ErrorDetail'),
                    ],
                ],
                'ErrorDetail' => [
                    'type' => 'object',
                    'required' => ['code', 'message'],
                    'properties' => [
                        'code' => ['type' => 'string', 'description' => 'Stable machine-readable API error code.'],
                        'message' => ['type' => 'string', 'description' => 'Readable English fallback message.'],
                        'details' => ['type' => 'object', 'additionalProperties' => true, 'description' => 'Structured details; validation errors include fields and/or fieldErrors.'],
                    ],
                ],
                'ErrorFields' => [
                    'type' => 'object',
                    'properties' => [
                        'fields' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                        'fieldErrors' => ['type' => 'object', 'additionalProperties' => ['type' => 'object']],
                    ],
                    'additionalProperties' => true,
                ],
            ],
            'responses' => [
                'BadRequest' => ['description' => 'Bad request.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope')]]],
                'Unauthorized' => ['description' => 'Missing or invalid credentials/token.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope'), 'example' => ['error' => ['code' => 'unauthorized', 'message' => 'Authentication required.']]]]],
                'Forbidden' => ['description' => 'Actor lacks capability, scope, ownership, tenant grant or delegated app scope.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope'), 'example' => ['error' => ['code' => 'forbidden', 'message' => 'You do not have permission to perform this action.']]]]],
                'NotFound' => ['description' => 'Record not found or not visible in the actor tenant/scope.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope')]]],
                'Conflict' => ['description' => 'Workflow/state conflict or immutable resource.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope')]]],
                'ValidationError' => ['description' => 'Request validation failed; error.details.fields/fieldErrors describe field errors.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope'), 'example' => ['error' => ['code' => 'validation_failed', 'message' => 'Validation failed.', 'details' => ['fields' => ['email' => 'Enter a valid email address.']]]]]]],
                'TooManyRequests' => ['description' => 'Rate limit exceeded.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope')]]],
                'ServerError' => ['description' => 'Unexpected server error; secrets and stack traces are not exposed unless debug is enabled.', 'content' => ['application/json' => ['schema' => schemaRef('ErrorEnvelope')]]],
            ],
        ],
        'x-tiny-tickets-api' => [
            'contractVersion' => 1,
            'generatedBy' => 'php bin/openapi.php --write',
            'routeCoverageCheckedBy' => 'php bin/openapi.php --check',
            'authorizationModel' => 'Core AuthorizationPolicyRegistry + AuthorizationService decisions; standard object access maps; bearer token abilities and delegated app scopes/grants compose with actor roles.',
            'rawValueRules' => 'Raw codes/numbers/dates only; labels/icons/tones are resolved by clients from metadata or browser decorators. See docs/api-contract.md.',
            'bots' => 'API-only tenant users (accountType=service, apiOnly=true) use ordinary /api routes with full bearer tokens limited by roles/scopes; sidecar AI assistant/suggestion/model-call APIs are explicitly out of scope.',
            'issueLinks' => ['issue9' => 'https://github.com/wenzler/tiny-tickets/issues/9', 'milestone' => 'Core object authorization, JSON security model and frontend visibility'],
        ],
        'x-tiny-tickets-provider-operations' => $providerOperationMetadata,
        'x-tiny-tickets-provider-api' => [
            'version' => (string) ($federationConfig['apiVersion'] ?? 'v1'),
            'supportedVersions' => array_values($federationConfig['supportedApiVersions'] ?? ['v1']),
            'mediaType' => (string) ($federationConfig['mediaType'] ?? 'application/vnd.tiny-tickets.provider.v1+json'),
            'versionHeader' => (string) ($federationConfig['apiVersionHeader'] ?? 'X-Tiny-Tickets-Provider-API'),
            'canonicalPathTemplate' => '/api/provider/{version}/{provider}/{operation}',
            'handshakePathTemplate' => '/api/provider/{version}/{provider}/handshake',
            'federationAdminApi' => '/api/federation',
            'legacyRoutesSupported' => array_values($federationConfig['legacyPaths'] ?? ['/api/apps/{provider}/{operation}', '/api/tiny-tickets/v1/portal/{operation}']),
            'errorEnvelope' => ['error' => ['code' => 'string', 'message' => 'string', 'details' => 'object']],
            'pagination' => 'Provider list/search operations return items, total, limit, offset and apiVersion.',
            'idempotency' => 'Mutating operations accept X-Idempotency-Key. Non-provider-managed operations persist bounded per-tenant receipts; the same key with a different payload returns 409 idempotency_conflict.',
            'versionPrecondition' => 'Operations may consume If-Match / expectedVersion; incident linking returns 412 provider_version_conflict when the incident version changed.',
            'correlation' => 'X-Correlation-Id is propagated to handlers and returned; outbound federation calls record correlation ids in peer lastCall metadata and audit entries.',
            'compatibilityPolicy' => (string) ($federationConfig['deprecationPolicy'] ?? ''),
            'errorCodes' => [
                'provider_api_version_unsupported' => 406,
                'peer_disabled' => 403,
                'peer_credentials_missing' => 403,
                'peer_credentials_revoked' => 403,
                'peer_credentials_invalid' => 401,
                'peer_unreachable' => 502,
                'peer_scope_missing' => 403,
                'peer_identity_mismatch' => 403,
                'peer_clock_skew' => 409,
                'peer_trust_required' => 403,
                'idempotency_conflict' => 409,
                'provider_version_conflict' => 412,
                'external_reference_remote_not_found' => 404,
            ],
        ],
        'x-tiny-tickets-standalone' => [
            'contractVersion' => 1,
            'manifestSource' => 'config/plugins.json#/apps/*/frontend/standalone',
            'bootstrapPathTemplate' => '/api/standalone/apps/{appId}/bootstrap',
            'healthPathTemplate' => '/api/standalone/apps/{appId}/health',
            'authFlow' => 'oidc_pkce',
            'codeChallengeMethod' => 'S256',
            'sessionless' => true,
            'endpoints' => [
                'start' => '/api/auth/standalone/start',
                'token' => '/api/auth/standalone/token',
                'refresh' => '/api/auth/standalone/refresh',
                'revoke' => '/api/auth/standalone/revoke',
                'platformExchange' => '/api/platform/app-tokens/exchange',
                'clientCredentials' => '/api/platform/app-tokens/client-credentials',
            ],
            'deployments' => array_values(array_map(static function (array $appDef): array {
                $frontend = is_array($appDef['frontend'] ?? null) ? $appDef['frontend'] : [];
                $standalone = is_array($frontend['standalone'] ?? null) ? $frontend['standalone'] : [];
                return [
                    'appId' => (string) ($appDef['id'] ?? ''),
                    'mode' => (string) ($frontend['mode'] ?? 'bundled'),
                    'mount' => (string) ($frontend['mount'] ?? ''),
                    'standaloneEnabled' => (bool) ($standalone['enabled'] ?? false),
                    'origin' => (string) ($standalone['origin'] ?? ''),
                    'allowedOrigins' => array_values($standalone['allowedOrigins'] ?? []),
                    'redirectUris' => array_values($standalone['redirectUris'] ?? []),
                    'entry' => (string) ($standalone['entry'] ?? ''),
                    'assetBase' => (string) ($standalone['assetBase'] ?? ''),
                    'cacheBusting' => (string) ($standalone['cacheBusting'] ?? 'content-hash'),
                    'locales' => array_values($standalone['locales'] ?? []),
                ];
            }, array_values(array_filter($appsDoc['apps'] ?? [], 'is_array')))),
            'cors' => [
                'allowedOriginsSource' => 'manifest frontend.standalone.allowedOrigins (explicit allowlist; no wildcard)',
                'credentials' => false,
                'allowedEndpoints' => ['/api/standalone/', '/api/auth/standalone/', '/api/auth/identity/', '/api/auth/oidc/callback', '/api/provider/', '/api/apps/', '/api/tiny-tickets/v1/portal/', '/api/platform/app-tokens/exchange', '/api/platform/app-tokens/client-credentials', '/api/meta/forms/', '/api/health'],
            ],
            'security' => 'Standalone apps use Authorization: Bearer ttapp_... (no shared PHP session/CSRF cookie), PKCE S256, one-time hashed authorization codes, hashed rotating refresh tokens, origin allowlist/CORS checks and current tenant grant/scope/actor-permission enforcement on every provider call. No secrets or access/refresh tokens are placed in URLs.',
            'clientSource' => 'public/assets/js/standalone/client.js (metadata-driven lightweight ES module)',
            'errorCodes' => [
                'origin_not_allowed' => 403,
                'standalone_not_enabled' => 409,
                'redirect_uri_not_allowed' => 400,
                'standalone_code_invalid' => 401,
                'standalone_code_expired' => 401,
                'pkce_verification_failed' => 401,
                'refresh_token_invalid' => 401,
                'refresh_token_expired' => 401,
                'refresh_token_revoked' => 401,
                'invalid_grant' => 401,
            ],
        ],
        'x-tiny-tickets-identity-federation' => [
            'contractVersion' => 1,
            'configSource' => 'tenant auth_config.json#/identityFederation',
            'discoveryPath' => '/api/auth/identity/providers',
            'exchangePath' => '/api/auth/identity/exchange',
            'authFlow' => 'oidc_assertion_exchange',
            'sessionless' => true,
            'security' => 'Trusted per-tenant OIDC issuer/audience/client registry; HS256 secret (encrypted write-only) or RS256 via JWKS; issuer/audience/azp/expiry/nbf/iat freshness validation; single-use replay hash storage; no bearer/app-token chaining; mapped user JIT/role reconciliation with non-admin role mappings; current tenant grants/scope/actor permissions and optional connected-installation peer ceilings enforced; no PHP session or refresh token; audit metadata contains no assertion/token/secret.',
            'publicProviderFields' => ['id', 'label', 'issuer', 'clientId', 'audience', 'authMethod', 'allowedScopes', 'peerInstallId'],
            'errorCodes' => [
                'identity_federation_not_enabled' => 409,
                'identity_provider_not_trusted' => 401,
                'identity_assertion_invalid' => 401,
                'identity_assertion_stale' => 401,
                'identity_assertion_replayed' => 401,
                'identity_email_unverified' => 403,
                'identity_domain_not_allowed' => 403,
                'identity_provisioning_denied' => 403,
                'identity_account_not_interactive' => 403,
                'identity_token_exchange_forbidden' => 403,
                'identity_scope_missing' => 403,
            ],
        ],
        'x-tiny-tickets-ha' => [
            'contractVersion' => 1,
            'mode' => 'single-node (default) or active-active stateless web/worker nodes against one shared PostgreSQL primary + optional standby',
            'readinessEndpoints' => [
                'liveness' => '/api/health/live',
                'readiness' => '/api/health/ready (200 ready/ready; 503 not_ready)',
                'health' => '/api/health (includes ha summary)',
            ],
            'requirements' => [
                'control_plane=postgres shared control plane (PlatformControlClientInterface) rather than local JSON',
                'session_store=shared shared session handler backed by the control store (no native node-local session files)',
                'blob_store=shared with shared_blob_root on a shared volume or object-storage gateway mount shared by all nodes',
                'tenant storage profiles and recordOverride app bindings must be PostgreSQL; JSON/SQLite profiles are rejected by readiness/validation in HA mode',
                'one shared application secret in the shared control plane; app-secret rotation across all nodes',
                'PostgreSQL transaction retry on serialization/deadlock, advisory-locked document mutations, statement/lock/idle timeouts and bounded connect retry',
            ],
            'topology' => 'Active-active web/API tier behind load balancer/proxy; one writable PostgreSQL primary with managed failover/fencing (Patroni/repmgr/PgBouncer or managed PostgreSQL); read replicas only for stale-tolerant reads; workers use leased jobs/outbox and idempotency; separate federated DB installs are not HA',
            'outOfScope' => ['multi-master writes', 'active-active databases across regions', 'shared JSON/SQLite volumes in HA', 'federated separate-database installs', 'enterprise KMS/WORM SIEM'],
            'errorCodes' => ['ha_not_ready' => 503],
        ],
        'x-tiny-tickets-authorization' => $catalogExtension,
    ];
    $spec['components']['schemas'] += [
        'IncidentStatus' => [
            'type' => 'string',
            'enum' => $incidentEnums['status'],
            'description' => 'Raw incident workflow status code. Labels, colors and icons are resolved from metadata, never stored in API payloads.',
            'x-metadata-source' => 'config/itsm/incidents.json#/statuses',
        ],
        'IncidentPriority' => [
            'type' => 'string',
            'enum' => $incidentEnums['priority'],
            'description' => 'Raw incident priority code derived from impact/urgency or set by policy.',
            'x-metadata-source' => 'config/itsm/incidents.json#/priorities',
        ],
        'IncidentImpact' => [
            'type' => 'string',
            'enum' => $incidentEnums['impact'],
            'description' => 'Raw incident impact code.',
            'x-metadata-source' => 'config/itsm/incidents.json#/impacts',
        ],
        'IncidentUrgency' => [
            'type' => 'string',
            'enum' => $incidentEnums['urgency'],
            'description' => 'Raw incident urgency code.',
            'x-metadata-source' => 'config/itsm/incidents.json#/urgencies',
        ],
        'IncidentCategory' => [
            'type' => 'string',
            'enum' => $incidentEnums['category'],
            'description' => 'Raw incident category code.',
            'x-metadata-source' => 'config/itsm/incidents.json#/categories',
        ],
        'IncidentChannel' => [
            'type' => 'string',
            'enum' => $incidentEnums['channel'],
            'description' => 'Raw intake channel code.',
            'x-metadata-source' => 'config/itsm/incidents.json#/channels',
        ],
        'IncidentResolutionCode' => [
            'type' => 'string',
            'enum' => $incidentEnums['resolutionCode'],
            'description' => 'Raw resolution code required when resolving an incident.',
            'x-metadata-source' => 'config/itsm/incidents.json#/resolutionCodes',
        ],
        'IncidentCreate' => [
            'type' => 'object',
            'required' => ['title', 'description'],
            'properties' => [
                'title' => ['type' => 'string', 'minLength' => 5, 'maxLength' => 160],
                'description' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 5000],
                'category' => schemaRef('IncidentCategory'),
                'impact' => schemaRef('IncidentImpact'),
                'urgency' => schemaRef('IncidentUrgency'),
                'channel' => schemaRef('IncidentChannel'),
                'requesterName' => ['type' => 'string'],
                'requesterEmail' => ['type' => 'string', 'format' => 'email'],
                'assetIds' => ['type' => 'array', 'items' => ['type' => 'string']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'additionalProperties' => true,
        ],
        'IncidentUpdate' => [
            'type' => 'object',
            'properties' => [
                'status' => schemaRef('IncidentStatus'),
                'resolutionCode' => schemaRef('IncidentResolutionCode'),
                'resolutionNotes' => ['type' => 'string'],
                'assigneeId' => ['type' => 'string', 'description' => 'Eligible active tenant user id (assignment requires tickets.assign plus target eligibility).'],
                'groupId' => ['type' => 'string', 'description' => 'Support queue/group id in the actor tenant.'],
                'priority' => schemaRef('IncidentPriority'),
                'impact' => schemaRef('IncidentImpact'),
                'urgency' => schemaRef('IncidentUrgency'),
                'category' => schemaRef('IncidentCategory'),
                'version' => ['type' => 'integer', 'description' => 'Optional optimistic concurrency version; mismatches return 409 version_conflict.'],
            ],
            'additionalProperties' => true,
        ],
        'IncidentCommentCreate' => [
            'type' => 'object',
            'required' => ['body'],
            'properties' => [
                'body' => ['type' => 'string', 'minLength' => 1],
                'visibility' => ['type' => 'string', 'enum' => ['public', 'internal'], 'description' => 'Internal comments require tickets.commentInternal and are hidden from requesters.'],
            ],
            'additionalProperties' => true,
        ],
    ];
    $spec['x-tiny-tickets-api']['rawEnums'] = $incidentEnums;
    return $spec;
}

function array_ksort_recursive_copy(array $value): array
{
    ksort($value);
    return $value;
}

function validateSpec(array $spec, string $root): array
{
    $errors = [];
    $routes = extractRoutes($root);
    $catalog = policyCatalog($root);
    if (($spec['openapi'] ?? null) !== '3.1.0') {
        $errors[] = 'openapi must be 3.1.0';
    }
    if (!is_array($spec['info'] ?? null) || empty($spec['info']['title']) || empty($spec['info']['version'])) {
        $errors[] = 'info.title and info.version are required';
    }
    if (!isset($spec['components']['securitySchemes']['bearerAuth'], $spec['components']['securitySchemes']['cookieAuth'])) {
        $errors[] = 'bearerAuth and cookieAuth security schemes are required';
    }
    foreach ([
        'ErrorEnvelope', 'ErrorDetail', 'JsonEnvelope', 'JsonObject',
        'IncidentStatus', 'IncidentPriority', 'IncidentImpact', 'IncidentUrgency',
        'IncidentCategory', 'IncidentChannel', 'IncidentResolutionCode',
        'IncidentCreate', 'IncidentUpdate', 'IncidentCommentCreate',
    ] as $schema) {
        if (!isset($spec['components']['schemas'][$schema])) {
            $errors[] = 'missing schema ' . $schema;
        }
    }
    foreach (['status', 'priority', 'impact', 'urgency', 'category', 'channel', 'resolutionCode'] as $enumName) {
        $enum = $spec['components']['schemas'][match ($enumName) {
            'status' => 'IncidentStatus',
            'priority' => 'IncidentPriority',
            'impact' => 'IncidentImpact',
            'urgency' => 'IncidentUrgency',
            'category' => 'IncidentCategory',
            'channel' => 'IncidentChannel',
            'resolutionCode' => 'IncidentResolutionCode',
        }]['enum'] ?? null;
        if (!is_array($enum) || $enum === []) {
            $errors[] = 'missing raw enum values for ' . $enumName;
        }
    }
    foreach (['Limit', 'Offset', 'Search', 'Sort', 'Order', 'Archived', 'From', 'To'] as $param) {
        if (!isset($spec['components']['parameters'][$param])) {
            $errors[] = 'missing parameter ' . $param;
        }
    }
    $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];
    $documented = [];
    $operationIds = [];
    foreach ($paths as $path => $methods) {
        if (!str_starts_with((string) $path, '/api')) {
            $errors[] = 'path is not under /api: ' . $path;
        }
        foreach ((array) $methods as $method => $operation) {
            $method = strtoupper((string) $method);
            $key = $method . ' ' . $path;
            $documented[$key] = true;
            if (!is_array($operation)) {
                $errors[] = 'invalid operation ' . $key;
                continue;
            }
            $item = $operation['operationId'] ?? null;
            if (!is_string($item) || $item === '') {
                $errors[] = 'missing operationId for ' . $key;
            } elseif (isset($operationIds[$item])) {
                $errors[] = 'duplicate operationId ' . $item;
            } else {
                $operationIds[$item] = true;
            }
            if (empty($operation['responses']['200'])) {
                $errors[] = 'missing 200 response for ' . $key;
            }
            if (!isset($operation['x-tiny-tickets']['module'], $operation['x-tiny-tickets']['authMode'], $operation['x-tiny-tickets']['policy'])) {
                $errors[] = 'missing x-tiny-tickets metadata for ' . $key;
            }
            if (!array_key_exists('security', $operation)) {
                $errors[] = 'missing security array for ' . $key;
            }
        }
    }
    $routeKeys = [];
    foreach ($routes as $route) {
        $key = $route['method'] . ' ' . $route['path'];
        $routeKeys[$key] = true;
        if (!isset($documented[$key])) {
            $errors[] = 'undocumented registered route: ' . $key;
        }
    }
    foreach (array_keys($documented) as $key) {
        if (!isset($routeKeys[$key])) {
            $errors[] = 'documented route not registered by any module: ' . $key;
        }
    }
    $specCatalog = $spec['x-tiny-tickets-authorization'] ?? null;
    if (!is_array($specCatalog)) {
        $errors[] = 'missing x-tiny-tickets-authorization catalog';
    } else {
        if (($specCatalog['schema'] ?? null) !== ($catalog['schema'] ?? null) || (int) ($specCatalog['schemaVersion'] ?? 0) !== (int) ($catalog['schemaVersion'] ?? 0)) {
            $errors[] = 'authorization catalog schema/version drift';
        }
        if (($specCatalog['objectTypes'] ?? null) !== ($catalog['objectTypes'] ?? null)) {
            $errors[] = 'authorization objectTypes/operations drift from core policy descriptors';
        }
        if (($specCatalog['permissions'] ?? null) !== ($catalog['permissions'] ?? null)) {
            $errors[] = 'authorization permissions drift from configured policy catalogue';
        }
        if (($specCatalog['reasonCodes'] ?? null) !== ($catalog['reasonCodes'] ?? null)) {
            $errors[] = 'authorization reason codes drift';
        }
    }
    $coverage = (new RoutePolicyCatalog(policyRegistry($root), appModelRouteCompilerForRoot($root)))->coverageReport($routes);
    if (($coverage['uncoveredRoutes'] ?? []) !== []) {
        $errors[] = 'uncovered registered routes: ' . implode(', ', $coverage['uncoveredRoutes']);
    }
    if (($coverage['routesMissingOperations'] ?? []) !== []) {
        $errors[] = 'policy-mapped routes missing operations: ' . implode(', ', $coverage['routesMissingOperations']);
    }
    return $errors;
}

function encodeSpec(array $spec): string
{
    return json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
}

$args = array_slice($argv, 1);
$checkOnly = in_array('--check', $args, true);
$write = in_array('--write', $args, true);
$target = $root . '/docs/api/openapi.json';
if (!is_dir(dirname($target))) {
    mkdir(dirname($target), 0775, true);
}
$spec = buildSpec($root);
$json = encodeSpec($spec);
if ($write) {
    file_put_contents($target, $json);
    echo 'Wrote ' . $target . ' (' . count($spec['paths']) . " paths, " . ($spec['x-tiny-tickets-authorization']['routeCoverage']['totalRoutes'] ?? 0) . " routes)\n";
    exit(0);
}
$errors = [];
if (!is_file($target)) {
    $errors[] = 'docs/api/openapi.json is missing; run php bin/openapi.php --write';
    $existing = null;
} else {
    $raw = (string) file_get_contents($target);
    $existing = json_decode($raw, true);
    if (!is_array($existing)) {
        $errors[] = 'docs/api/openapi.json is not valid JSON';
    } else {
        $errors = array_merge($errors, validateSpec($existing, $root));
        $expected = json_decode($json, true);
        if ($existing !== $expected) {
            $errors[] = 'docs/api/openapi.json is out of date; run php bin/openapi.php --write';
        }
    }
}
if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, 'openapi-check: ' . $error . "\n");
    }
    exit(1);
}
echo 'openapi-check: ok (' . count($spec['paths']) . ' paths, ' . ($spec['x-tiny-tickets-authorization']['routeCoverage']['totalRoutes'] ?? 0) . " routes, " . count($spec['x-tiny-tickets-authorization']['objectTypes'] ?? []) . " policy object types)\n";
exit(0);
