<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Model\AppModelDefinition;
use TinyTickets\Model\MethodDefinition;
use TinyTickets\Model\ObjectDefinition;
use TinyTickets\Model\RouteDefinition;

/**
 * Single compiler for AppModel method/explicit routes, route policy metadata,
 * coverage entries and OpenAPI-facing descriptors. Runtime registration,
 * RoutePolicyCatalog and bin/openapi consume this same compiled output so
 * routes/metadata cannot drift from the model.
 */
final class AppModelRouteCompiler
{
    public function __construct(private readonly AppModelRegistry $models)
    {
    }

    /**
     * @return array<int,array{id:string,appId:string,model:AppModelDefinition,object:ObjectDefinition,method:MethodDefinition,route:array<string,mixed>}>
     */
    public function methodEntries(): array
    {
        $out = [];
        foreach ($this->models->apps() as $model) {
            foreach ($model->objects as $object) {
                foreach ($object->methods as $method) {
                    $id = $model->appId . ':' . $object->id . ':' . $method->operation;
                    $out[] = [
                        'id' => $id,
                        'appId' => $model->appId,
                        'model' => $model,
                        'object' => $object,
                        'method' => $method,
                        'route' => [
                            'method' => $method->httpMethod,
                            'path' => $method->path,
                            'module' => $model->appId,
                            'appId' => $model->appId,
                            'source' => 'appmodel:' . $object->id,
                            'classification' => 'method',
                            'objectId' => $object->id,
                            'operation' => $method->operation,
                            'capability' => $method->capability,
                            'handler' => is_string($method->handler) ? $method->handler : 'callable',
                            'audit' => $method->audit,
                            'domainEvent' => $method->domainEvent,
                        ],
                    ];
                }
            }
        }
        // Register more-specific static routes before dynamic segments so
        // `/api/projects/roadmap` and nested `/api/projects/{id}/standup`
        // routes are not captured by `/api/projects/{id}`.
        $specificity = static function (string $path): int {
            $score = 0;
            foreach (array_filter(explode('/', $path), static fn (string $part): bool => $part !== '') as $part) {
                $score += str_starts_with($part, '{') ? 1 : 10;
            }
            return $score;
        };
        usort($out, static function (array $a, array $b) use ($specificity): int {
            $spec = $specificity((string) $b['method']->path) <=> $specificity((string) $a['method']->path);
            if ($spec !== 0) {
                return $spec;
            }
            return strcmp((string) $a['method']->path, (string) $b['method']->path);
        });
        return $out;
    }

    /**
     * @return array<int,array{id:string,appId:string,model:AppModelDefinition,definition:RouteDefinition,route:array<string,mixed>}>
     */
    public function explicitEntries(): array
    {
        $out = [];
        foreach ($this->models->apps() as $model) {
            foreach ($model->routes as $route) {
                $out[] = [
                    'id' => $model->appId . ':' . $route->id,
                    'appId' => $model->appId,
                    'model' => $model,
                    'definition' => $route,
                    'route' => [
                        'method' => $route->httpMethod,
                        'path' => $route->path,
                        'module' => $model->appId,
                        'appId' => $model->appId,
                        'source' => 'appmodel_route:' . $route->id,
                        'classification' => $route->classification,
                        'routeId' => $route->id,
                        'handler' => is_string($route->handler) ? $route->handler : 'callable',
                        'description' => $route->description,
                        'actorless' => (bool) ($route->metadata['actorless'] ?? false),
                    ],
                ];
            }
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> route descriptors compatible with openapi route extraction */
    public function routes(): array
    {
        $out = [];
        foreach ($this->methodEntries() as $entry) {
            $out[] = $entry['route'];
        }
        foreach ($this->explicitEntries() as $entry) {
            $out[] = $entry['route'];
        }
        usort($out, static function (array $a, array $b): int {
            $pathCmp = strcmp((string) $a['path'], (string) $b['path']);
            if ($pathCmp !== 0) {
                return $pathCmp;
            }
            $order = ['GET' => 1, 'POST' => 2, 'PUT' => 3, 'PATCH' => 4, 'DELETE' => 5];
            return ($order[$a['method']] ?? 99) <=> ($order[$b['method']] ?? 99);
        });
        return $out;
    }

    /** @return array<string,mixed>|null metadata in RoutePolicyCatalog::metadata shape */
    public function metadata(string $httpMethod, string $path): ?array
    {
        $method = strtoupper(trim($httpMethod));
        $path = trim($path);
        foreach ($this->methodEntries() as $entry) {
            $definition = $entry['method'];
            if ($definition->httpMethod !== $method || $definition->path !== $path) {
                continue;
            }
            $policyObject = is_array($definition->policy) ? (string) ($definition->policy['objectType'] ?? '') : '';
            $policyObject = $policyObject !== '' ? $policyObject : null;
            $operation = $definition->operation;
            $permission = $definition->capability;
            $scopeTypes = $definition->scopeKinds;
            return [
                'objectType' => $policyObject,
                'operations' => [$operation],
                'permissions' => [$permission],
                'operationPolicies' => [
                    $operation => [
                        'permissions' => [$permission],
                        'scopeTypes' => $scopeTypes,
                        'capabilityOnly' => true,
                        'overrideRoles' => [],
                    ],
                ],
                'scopeTypes' => $scopeTypes,
                'capabilityOnly' => true,
                'overrideRoles' => [],
                'authMode' => 'bearer-or-session',
                'security' => [['bearerAuth' => []], ['cookieAuth' => []]],
                'appScopes' => [],
                'authNote' => 'AppModel method route; authenticated actor with session CSRF or bearer token; enforced by AppModelMethodRuntime.',
                'coverage' => 'appmodel',
                'coverageNote' => 'Generated directly from AppModel method capability/scope/ownership/condition/obligation contract.',
                'classification' => 'method',
                'actorless' => false,
                'appId' => $entry['appId'],
                'objectId' => $entry['object']->id,
                'methodVersion' => $entry['model']->modelVersion,
                'queryContract' => $definition->query?->toArray(),
                'conditionCount' => count($definition->conditions),
                'obligations' => array_map(static fn (\TinyTickets\Model\PolicyObligation $o): string => $o->type, $definition->obligations),
            ];
        }
        foreach ($this->explicitEntries() as $entry) {
            $definition = $entry['definition'];
            if ($definition->httpMethod !== $method || $definition->path !== $path) {
                continue;
            }
            $classification = $definition->classification;
            $actorless = (bool) ($definition->metadata['actorless'] ?? false);
            [$authMode, $security, $coverage, $note] = match ($classification) {
                'public' => ['public', [], 'public', 'Explicitly classified public AppModel route; no actor required by contract.'],
                'auth' => ['bearer-or-session', [['bearerAuth' => []], ['cookieAuth' => []]], 'auth', 'Explicitly classified authenticated AppModel route; no object-method capability.'],
                default => [
                    $actorless ? 'actorless-provider-bearer' : 'delegated-app-bearer',
                    [['bearerAuth' => []]],
                    'provider',
                    $actorless
                        ? 'Explicitly classified actorless provider route; provider operation/token enforcement required.'
                        : 'Explicitly classified provider route; delegated app token enforcement required.',
                ],
            };
            return [
                'objectType' => null,
                'operations' => [],
                'permissions' => [],
                'operationPolicies' => [],
                'scopeTypes' => [],
                'capabilityOnly' => false,
                'overrideRoles' => [],
                'authMode' => $authMode,
                'security' => $security,
                'appScopes' => [],
                'authNote' => $definition->description !== '' ? $definition->description : $note,
                'coverage' => $coverage,
                'coverageNote' => $note,
                'classification' => $classification,
                'actorless' => $actorless,
                'appScopes' => is_array($definition->metadata['appScopes'] ?? null) ? array_values(array_map('strval', $definition->metadata['appScopes'])) : [],
                'appId' => $entry['appId'],
                'routeId' => $definition->id,
                'methodVersion' => $entry['model']->modelVersion,
            ];
        }
        return null;
    }

    /** @return array<string,mixed> */
    public function catalogMetadata(): array
    {
        $routes = $this->routes();
        $metadata = [];
        foreach ($routes as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            $metadata[$key] = $this->metadata((string) $route['method'], (string) $route['path']);
        }
        return [
            'schema' => 'tiny-tickets-appmodel-route-catalog-v1',
            'schemaVersion' => 1,
            'routes' => $routes,
            'metadata' => $metadata,
            'coverage' => [
                'total' => count($routes),
                'method' => count($this->methodEntries()),
                'explicit' => count($this->explicitEntries()),
                'byClassification' => $this->classificationCounts($routes),
            ],
        ];
    }

    /** @param array<int,array<string,mixed>> $routes @return array<string,int> */
    private function classificationCounts(array $routes): array
    {
        $counts = [];
        foreach ($routes as $route) {
            $classification = (string) ($route['classification'] ?? 'method');
            $counts[$classification] = ($counts[$classification] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }
}
