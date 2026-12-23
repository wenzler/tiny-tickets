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

use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Services\AuthorizationPolicyRegistry;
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

function policyCatalog(string $root): array
{
    [$moduleApp] = moduleCatalog($root);
    $registry = new AuthorizationPolicyRegistry(ItsmConfig::fromPath($root . '/config/itsm'));
    foreach (moduleClasses($root) as $class => $file) {
        $instance = new $class();
        if (!$instance instanceof AuthorizationPolicyContributorInterface) {
            continue;
        }
        $moduleId = method_exists($instance, 'id') ? (string) $instance->id() : 'core';
        $appId = $moduleApp[$moduleId] ?? 'core';
        $registry->registerContributor($instance, $appId);
    }
    return $registry->catalogMetadata();
}

function routePolicyObject(string $path, array $catalog): ?string
{
    $types = $catalog['objectTypes'] ?? [];
    $has = static fn (string $type): bool => isset($types[$type]);
    $candidates = [];
    $add = static function (array &$list, string ...$names): void {
        foreach ($names as $name) {
            $list[] = $name;
        }
    };

    if (str_starts_with($path, '/api/tiny-tickets/v1/portal')) {
        return $has('core_app_call') ? 'core_app_call' : null;
    }
    if (str_starts_with($path, '/api/tickets')) {
        $add($candidates, str_contains($path, '/major-incident') ? 'major_incident' : 'incident');
    } elseif (str_starts_with($path, '/api/approvals')) {
        $add($candidates, 'approval');
    } elseif (str_starts_with($path, '/api/tasks')) {
        $add($candidates, 'task');
    } elseif (str_starts_with($path, '/api/service-requests')) {
        $add($candidates, 'service_request');
    } elseif (str_starts_with($path, '/api/changes')) {
        $add($candidates, 'change');
    } elseif (str_starts_with($path, '/api/change-templates')) {
        $add($candidates, 'change_template');
    } elseif (str_starts_with($path, '/api/change-calendar')) {
        $add($candidates, 'change_calendar_window');
    } elseif (str_starts_with($path, '/api/releases')) {
        $add($candidates, 'release');
    } elseif (str_starts_with($path, '/api/problems')) {
        $add($candidates, 'problem');
    } elseif (str_starts_with($path, '/api/knowledge')) {
        $add($candidates, 'knowledge_article');
    } elseif (str_starts_with($path, '/api/customers/organisations')) {
        $add($candidates, 'customer_organisation');
    } elseif (str_starts_with($path, '/api/customers/contacts')) {
        $add($candidates, 'customer_contact');
    } elseif (str_starts_with($path, '/api/customers/sites')) {
        $add($candidates, 'customer_site');
    } elseif (str_starts_with($path, '/api/customers/contracts')) {
        $add($candidates, 'contract');
    } elseif (str_starts_with($path, '/api/customers')) {
        $add($candidates, 'customer_organisation');
    } elseif (str_starts_with($path, '/api/assets') || str_starts_with($path, '/api/services')) {
        $add($candidates, 'asset');
    } elseif (str_starts_with($path, '/api/feedback')) {
        $add($candidates, 'feedback');
    } elseif (str_starts_with($path, '/api/pirs')) {
        $add($candidates, 'pir');
    } elseif (str_starts_with($path, '/api/improvement-actions')) {
        $add($candidates, 'improvement_action');
    } elseif (str_starts_with($path, '/api/views')) {
        $add($candidates, 'saved_view');
    } elseif (str_starts_with($path, '/api/sprints')) {
        $add($candidates, 'sprint');
    } elseif (str_starts_with($path, '/api/work-items')) {
        $add($candidates, 'work_item');
    } elseif (str_starts_with($path, '/api/projects')) {
        if (str_contains($path, '/prince2/products')) {
            $add($candidates, 'prince2_product');
        } elseif (str_contains($path, '/prince2/registers')) {
            $add($candidates, 'prince2_register');
        } elseif (str_contains($path, '/prince2/decisions')) {
            $add($candidates, 'prince2_decision');
        } elseif (str_contains($path, '/prince2')) {
            $add($candidates, 'prince2_governance');
        } elseif (str_contains($path, '/standup')) {
            $add($candidates, 'standup', 'standup_session');
        } elseif (str_contains($path, '/ceremon')) {
            $add($candidates, 'ceremony', 'ceremony_record');
        } elseif (str_contains($path, '/sprints')) {
            $add($candidates, 'sprint');
        } elseif (str_contains($path, '/work-items')) {
            $add($candidates, 'work_item');
        } elseif (str_contains($path, '/access')) {
            $add($candidates, 'project_access_preview');
        } elseif (str_contains($path, '/portfolio')) {
            $add($candidates, 'portfolio_roadmap', 'portfolio_report');
        } else {
            $add($candidates, 'project');
        }
    } elseif (str_starts_with($path, '/api/reports') || str_starts_with($path, '/api/operations')) {
        $add($candidates, 'report', 'saved_view');
    } elseif (str_starts_with($path, '/api/governance/compliance/assessments')) {
        $add($candidates, 'governance_compliance_assessment');
    } elseif (str_starts_with($path, '/api/governance/compliance/findings')) {
        $add($candidates, 'governance_compliance_finding');
    } elseif (str_starts_with($path, '/api/governance/compliance/obligations')) {
        $add($candidates, 'governance_compliance_obligation');
    } elseif (str_starts_with($path, '/api/governance/compliance/schedules')) {
        $add($candidates, 'governance_compliance_schedule');
    } elseif (str_starts_with($path, '/api/governance/compliance/templates')) {
        $add($candidates, 'governance_compliance_template');
    } elseif (str_starts_with($path, '/api/governance/compliance/services')) {
        $add($candidates, 'governance_service_dossier');
    } elseif (str_starts_with($path, '/api/governance/compliance/evidence')) {
        $add($candidates, 'governance_evidence');
    } elseif (str_starts_with($path, '/api/governance/compliance/audit')) {
        $add($candidates, 'governance_compliance_audit');
    } elseif (str_starts_with($path, '/api/governance/compliance')) {
        $add($candidates, 'governance_compliance');
    } elseif (str_starts_with($path, '/api/governance/lifecycle/policies')) {
        $add($candidates, 'governance_lifecycle_policy');
    } elseif (str_starts_with($path, '/api/governance/lifecycle/approvals')) {
        $add($candidates, 'governance_lifecycle_approval');
    } elseif (str_starts_with($path, '/api/governance/lifecycle/holds')) {
        $add($candidates, 'governance_lifecycle_hold');
    } elseif (str_starts_with($path, '/api/governance/lifecycle/stage1')) {
        $add($candidates, 'governance_lifecycle_stage1');
    } elseif (str_starts_with($path, '/api/governance/lifecycle/stage2')) {
        $add($candidates, 'governance_lifecycle_stage2');
    } elseif (str_starts_with($path, '/api/governance/lifecycle/run')) {
        $add($candidates, 'governance_lifecycle_run');
    } elseif (str_starts_with($path, '/api/governance/lifecycle')) {
        $add($candidates, 'governance_lifecycle');
    } elseif (str_starts_with($path, '/api/governance/privacy')) {
        $add($candidates, 'governance_privacy_request');
    } elseif (str_starts_with($path, '/api/governance/audit')) {
        $add($candidates, 'governance_audit_ledger');
    } elseif (str_starts_with($path, '/api/governance')) {
        $add($candidates, 'governance_lifecycle');
    } elseif (str_starts_with($path, '/api/drawer')) {
        if (str_contains($path, '/nodes')) {
            $add($candidates, 'drawer_node');
        } elseif (str_contains($path, '/files')) {
            $add($candidates, 'drawer_file');
        } elseif (str_contains($path, '/comments')) {
            $add($candidates, 'drawer_comment');
        } elseif (str_contains($path, '/manifests')) {
            $add($candidates, 'drawer_manifest');
        } elseif (str_contains($path, '/connectors')) {
            $add($candidates, 'drawer_connector');
        } elseif (str_contains($path, '/archive')) {
            $add($candidates, 'drawer_archive_package');
        } else {
            $add($candidates, 'drawer');
        }
    } elseif (str_starts_with($path, '/api/sale-sail')) {
        $map = [
            '/leads' => 'sale_sail_lead', '/opportunities' => 'sale_sail_opportunity', '/offers' => 'sale_sail_offer',
            '/companies' => 'sale_sail_company', '/contacts' => 'sale_sail_contact', '/activities' => 'sale_sail_activity',
            '/campaigns' => 'sale_sail_campaign', '/reports' => 'sale_sail_report', '/cold-calling' => 'sale_sail_cold_calling_queue',
            '/onboarding' => 'sale_sail_onboarding_task', '/agent' => 'sale_sail_mail_agent', '/inbound' => 'sale_sail_inbound',
        ];
        $matched = false;
        foreach ($map as $needle => $type) {
            if (str_starts_with($path, '/api/sale-sail' . $needle)) {
                $add($candidates, $type);
                $matched = true;
                break;
            }
        }
        if (!$matched && str_starts_with($path, '/api/sale-sail/mail')) {
            if (str_contains($path, '/messages')) {
                $add($candidates, 'sale_sail_mail_message');
            } elseif (str_contains($path, '/attachments')) {
                $add($candidates, 'sale_sail_mail_attachment');
            } elseif (str_contains($path, '/settings')) {
                $add($candidates, 'sale_sail_mail_settings');
            } else {
                $add($candidates, 'sale_sail_mail_thread');
            }
        } elseif (!$matched) {
            $add($candidates, 'sale_sail_lead');
        }
    } elseif (str_starts_with($path, '/api/plaza')) {
        if (str_contains($path, '/products')) {
            $add($candidates, 'work_plaza_product');
        } elseif (str_contains($path, '/requests')) {
            $add($candidates, 'work_plaza_request');
        } elseif (str_contains($path, '/incidents')) {
            $add($candidates, 'work_plaza_incident');
        } elseif (str_contains($path, '/approvals')) {
            $add($candidates, 'work_plaza_approval');
        } elseif (str_contains($path, '/feedback')) {
            $add($candidates, 'work_plaza_feedback');
        } elseif (str_contains($path, '/help')) {
            $add($candidates, 'work_plaza_help');
        } elseif (str_contains($path, '/categories')) {
            $add($candidates, 'work_plaza_category');
        } elseif (str_contains($path, '/admin')) {
            $add($candidates, 'work_plaza_admin');
        } elseif (str_contains($path, '/catalogue') || str_contains($path, '/offerings')) {
            $add($candidates, 'work_plaza_offering');
        } else {
            $add($candidates, 'work_plaza_overview');
        }
    } elseif (str_starts_with($path, '/api/data-admin')) {
        $add($candidates, 'data_admin_catalog');
    } elseif (str_starts_with($path, '/api/data-changes')) {
        $add($candidates, 'data_admin_change');
    } elseif (str_starts_with($path, '/api/data-management-log')) {
        $add($candidates, 'data_admin_audit');
    } elseif (str_starts_with($path, '/api/lists')) {
        $add($candidates, 'data_admin_option_list');
    } elseif (str_starts_with($path, '/api/access-grants')) {
        $add($candidates, 'core_access_grant');
    } elseif (str_starts_with($path, '/api/admin/i18n')) {
        $add($candidates, 'core_i18n');
    } elseif (str_starts_with($path, '/api/setup')) {
        $add($candidates, 'core_setup');
    } elseif (str_starts_with($path, '/api/platform/apps/') && str_contains($path, '/grants')) {
        $add($candidates, 'core_app_grant');
    } elseif (str_starts_with($path, '/api/platform/apps/') && str_contains($path, '/credentials')) {
        $add($candidates, 'core_app_credential');
    } elseif (str_starts_with($path, '/api/platform/app-tokens')) {
        $add($candidates, 'core_app_token');
    } elseif (str_starts_with($path, '/api/platform')) {
        $add($candidates, 'core_platform');
    } elseif (str_starts_with($path, '/api/workspace/plugins')) {
        $add($candidates, 'core_platform');
    } elseif (str_starts_with($path, '/api/mail-agent/setup')) {
        $add($candidates, 'core_mail_agent_setup');
    } elseif (str_starts_with($path, '/api/mail-agent') || str_starts_with($path, '/api/mail-agents') || str_starts_with($path, '/api/agent/mail')) {
        $add($candidates, 'core_mail_agent');
    } elseif (str_starts_with($path, '/api/mail-queues') || str_starts_with($path, '/api/mail-accounts')) {
        $add($candidates, 'core_mail_account');
    } elseif (str_starts_with($path, '/api/notifications/settings')) {
        $add($candidates, 'core_notification_settings');
    } elseif (str_starts_with($path, '/api/notifications')) {
        $add($candidates, 'core_outbox');
    } elseif (str_starts_with($path, '/api/users')) {
        $add($candidates, 'core_user');
    } elseif (str_starts_with($path, '/api/groups')) {
        $add($candidates, 'core_group');
    } elseif (str_starts_with($path, '/api/tenants') && str_contains($path, '/directory')) {
        $add($candidates, 'core_directory');
    } elseif (str_starts_with($path, '/api/tenants')) {
        $add($candidates, 'core_tenant');
    } elseif (str_starts_with($path, '/api/directory')) {
        $add($candidates, 'core_directory');
    } elseif (str_starts_with($path, '/api/privacy')) {
        $add($candidates, 'governance_privacy_route');
    } elseif (str_starts_with($path, '/api/auth/switch-tenant')) {
        $add($candidates, 'core_tenant');
    } elseif (str_starts_with($path, '/api/auth')) {
        $add($candidates, 'core_platform');
    } elseif (starts_with_any($path, ['/api/categories', '/api/sla-levels', '/api/sla-calendars', '/api/sla-policy', '/api/routing-rules', '/api/support-queues', '/api/service-catalog'])) {
        $add($candidates, 'data_admin_resource');
    }
    foreach ($candidates as $candidate) {
        if ($has($candidate)) {
            return $candidate;
        }
    }
    return null;
}

function starts_with_any(string $value, array $prefixes): bool
{
    foreach ($prefixes as $prefix) {
        if (str_starts_with($value, $prefix)) {
            return true;
        }
    }
    return false;
}

function routeOperationCandidates(string $method, string $path): array
{
    if ($path === '/api/tickets/{id}' && $method === 'PATCH') {
        return ['update', 'assign'];
    }
    if ($path === '/api/tickets/{id}/comments' && $method === 'POST') {
        return ['comment', 'comment_internal'];
    }
    if (preg_match('#^/api/service-requests/\{[^/]+\}/action$#', $path) === 1 && $method === 'POST') {
        return ['approve', 'reject', 'start', 'fulfill', 'cancel', 'reopen', 'manage'];
    }
    if (preg_match('#^/api/data-changes/\{[^/]+\}/approve$#', $path) === 1) {
        return ['approve'];
    }
    if (preg_match('#^/api/data-changes/\{[^/]+\}/reject$#', $path) === 1) {
        return ['reject'];
    }
    if (preg_match('#^/api/governance/lifecycle/approvals/\{[^/]+\}/decision$#', $path) === 1) {
        return ['decide'];
    }
    if (preg_match('#^/api/governance/compliance/assessments/\{[^/]+\}/review$#', $path) === 1) {
        return ['review', 'approve'];
    }
    if (preg_match('#^/api/users/\{[^/]+\}/tokens(?:/\{[^/]+\})?$#', $path) === 1) {
        return $method === 'GET' ? ['read', 'manage_tokens'] : ['manage_tokens', 'self_tokens'];
    }
    if (preg_match('#^/api/access-grants/\{[^/]+\}$#', $path) === 1 && $method === 'PATCH') {
        return ['update', 'replace'];
    }
    if (str_contains($path, '/export')) {
        return $method === 'GET' ? ['export', 'read', 'download'] : ['manage'];
    }
    if (str_contains($path, '/download') || str_contains($path, '/pdf') || str_contains($path, '/bundle')) {
        return ['download', 'export', 'read', 'review_pack'];
    }
    if (str_contains($path, '/preview')) {
        return ['preview', 'read', 'erasure_preview'];
    }
    if ($method === 'GET') {
        return ['read', 'view'];
    }
    if ($method === 'DELETE') {
        return ['delete', 'deactivate', 'remove', 'manage'];
    }
    if ($method === 'PATCH' || $method === 'PUT') {
        return ['update', 'edit', 'manage'];
    }
    if ($method === 'POST') {
        $segments = array_values(array_filter(explode('/', $path)));
        $last = (string) end($segments);
        $last = preg_replace('/\{[^}]+\}/', '', $last) ?? $last;
        $last = strtolower(trim($last));
        $actionOps = [
            'approve' => ['approve'], 'reject' => ['reject'], 'submit' => ['submit', 'create'],
            'start' => ['start'], 'complete' => ['complete'], 'cancel' => ['cancel'], 'assign' => ['assign', 'update'],
            'restore' => ['restore', 'manage'], 'run' => ['run', 'manage'], 'preview' => ['preview', 'read'],
            'decide' => ['decide'], 'decision' => ['decide'], 'verify' => ['verify', 'read'],
            'upload' => ['upload_evidence', 'update', 'manage'], 'evidence' => ['upload_evidence', 'update', 'manage'],
            'resolve' => ['update', 'manage'], 'close' => ['close', 'complete', 'update', 'manage'],
            'publish' => ['publish', 'manage'], 'archive' => ['archive', 'manage'],
            'grant' => ['manage'], 'grants' => ['manage'], 'credentials' => ['create', 'manage'],
            'rotate' => ['rotate', 'manage'], 'revoke' => ['revoke', 'delete', 'manage'],
            'exchange' => ['exchange'], 'complete' => ['complete'], 'deploy' => ['update', 'manage'],
            'ack' => ['manage', 'operate'], 'lease' => ['operate'], 'fail' => ['operate'], 'bounce' => ['operate'],
            'heartbeat' => ['heartbeat', 'operate'], 'inbound' => ['operate', 'manage'],
        ];
        foreach ($actionOps as $needle => $ops) {
            if ($last === $needle || str_contains($last, $needle)) {
                return $ops;
            }
        }
        return ['create', 'manage'];
    }
    return ['read'];
}

function routePolicyMetadata(array $route, array $catalog): array
{
    $method = $route['method'];
    $path = $route['path'];
    $objectType = routePolicyObject($path, $catalog);
    $operations = [];
    $policies = [];
    if ($objectType !== null) {
        $policy = $catalog['objectTypes'][$objectType] ?? null;
        if (is_array($policy)) {
            $available = $policy['operationPolicies'] ?? [];
            foreach (routeOperationCandidates($method, $path) as $candidate) {
                if (isset($available[$candidate])) {
                    $operations[] = $candidate;
                }
            }
            if ($operations === [] && $method === 'POST' && isset($available['manage'])) {
                $operations[] = 'manage';
            }
            foreach ($operations as $operation) {
                $policies[$operation] = $available[$operation] ?? null;
            }
        }
    }
    $permissions = [];
    $scopeTypes = [];
    $capabilityOnly = false;
    $overrideRoles = [];
    foreach ($policies as $policy) {
        if (!is_array($policy)) {
            continue;
        }
        foreach (($policy['permissions'] ?? []) as $permission) {
            $permissions[] = (string) $permission;
        }
        foreach (($policy['scopeTypes'] ?? []) as $scope) {
            $scopeTypes[] = (string) $scope;
        }
        $capabilityOnly = $capabilityOnly || (bool) ($policy['capabilityOnly'] ?? false);
        foreach (($policy['overrideRoles'] ?? []) as $role) {
            $overrideRoles[] = (string) $role;
        }
    }
    return [
        'objectType' => $objectType,
        'operations' => array_values(array_unique($operations)),
        'permissions' => array_values(array_unique($permissions)),
        'operationPolicies' => $policies,
        'scopeTypes' => array_values(array_unique($scopeTypes)),
        'capabilityOnly' => $capabilityOnly,
        'overrideRoles' => array_values(array_unique($overrideRoles)),
    ];
}

function routeAuth(array $route): array
{
    $method = $route['method'];
    $path = $route['path'];
    $public = [
        'GET /api/health', 'GET /api/setup/status', 'POST /api/setup/complete',
        'GET /api/auth/session', 'POST /api/auth/login', 'GET /api/meta/forms/{name}',
        'POST /api/platform/app-tokens/client-credentials',
    ];
    foreach ([
        '/api/privacy/unsubscribe', '/api/privacy/request-options', '/api/privacy/requests',
        '/api/privacy/requests/status', '/api/privacy/requests/verify', '/api/privacy/requests/export',
    ] as $prefix) {
        if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
            return ['mode' => 'public', 'security' => [], 'appScopes' => [], 'description' => 'Public trust-centre or signed-token privacy endpoint.'];
        }
    }
    if (preg_match('#^/api/feedback/\{[^/]+\}$#', $path) === 1) {
        return ['mode' => 'public', 'security' => [], 'appScopes' => [], 'description' => 'Public closure feedback link endpoint.'];
    }
    if (in_array($method . ' ' . $path, $public, true)) {
        return ['mode' => 'public', 'security' => [], 'appScopes' => [], 'description' => 'Public setup, health, login or client-credentials endpoint.'];
    }
    if (str_starts_with($path, '/api/tiny-tickets/v1/portal')) {
        $scopesByPath = [
            '/overview' => [], '/categories' => ['service_catalog:read'], '/cis' => ['cmdb:reference'],
            '/catalogue' => ['service_catalog:read'], '/requests' => ['service_requests:read'],
            '/incidents' => ['incidents:read'], '/feedback' => ['feedback:read'], '/approvals' => ['approvals:read'],
            '/help' => ['knowledge:read'],
        ];
        $scopes = [];
        $tail = substr($path, strlen('/api/tiny-tickets/v1/portal'));
        foreach ($scopesByPath as $prefix => $required) {
            if ($tail === $prefix || str_starts_with($tail, $prefix . '/')) {
                $scopes = $required;
                break;
            }
        }
        if ($method === 'POST' && str_starts_with($tail, '/requests')) {
            $scopes = str_contains($tail, '/action') || str_contains($tail, '/messages') ? ['service_requests:write'] : ['service_catalog:read', 'service_requests:write'];
        } elseif (($method === 'POST') && str_starts_with($tail, '/incidents')) {
            $scopes = ['incidents:write'];
        } elseif (($method === 'POST') && str_starts_with($tail, '/approvals')) {
            $scopes = ['approvals:write'];
        }
        return [
            'mode' => 'delegated-app-bearer',
            'security' => [['bearerAuth' => []]],
            'appScopes' => $scopes,
            'description' => 'Delegated app token (ttapp_...) or API-only tenant actor bearer token with tenant grant scopes and actor permissions.',
        ];
    }
    if (str_starts_with($path, '/api/agent/mail') || str_starts_with($path, '/api/mail-agents') || str_starts_with($path, '/api/mail-agent/setup')) {
        return [
            'mode' => 'bearer',
            'security' => [['bearerAuth' => []]],
            'appScopes' => [],
            'description' => 'Bearer API token for an API-only service account or admin token with the required mail-agent/admin role.',
        ];
    }
    if (str_starts_with($path, '/api/sale-sail/agent') || str_starts_with($path, '/api/sale-sail/inbound')) {
        return [
            'mode' => 'bearer',
            'security' => [['bearerAuth' => []]],
            'appScopes' => [],
            'description' => 'Bearer API token for an API-only Sale Sail mail/inbound service account.',
        ];
    }
    return [
        'mode' => 'bearer-or-session',
        'security' => [['bearerAuth' => []], ['cookieAuth' => []]],
        'appScopes' => [],
        'description' => 'Session cookie plus X-CSRF-Token for browser mutations, or Authorization: Bearer tt_... API token (API-only service/bot accounts use bearer tokens only).',
    ];
}

function botRouteDescription(string $method, string $path, string $module): ?string
{
    if ($path === '/api/tickets' && $method === 'GET') {
        return 'Search/list incidents visible to the acting bot or user within queue/CI scope; supports search, status, priority, assigneeId, groupId, offset, limit, sort and order.';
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
    $catalog = policyCatalog($root);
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
    $appInfo = json_decode((string) @file_get_contents($root . '/config/itsm/app.json'), true);
    $version = is_array($appInfo) ? (string) ($appInfo['version'] ?? '1.0.0') : '1.0.0';

    $paths = [];
    $tags = [];
    $usedOperationIds = [];
    $moduleCounts = [];
    $policyRouteCount = 0;

    foreach ($routes as $route) {
        $method = strtolower($route['method']);
        $path = $route['path'];
        $auth = routeAuth($route);
        $policy = routePolicyMetadata($route, $catalog);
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
            foreach (['limit', 'offset', 'search', 'sort', 'order', 'status'] as $paramName) {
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
        'routeCoverage' => [
            'totalRoutes' => count($routes),
            'policyMappedRoutes' => $policyRouteCount,
            'modules' => array_values(array_map(static fn (array $tag): string => $tag['name'], array_values($tags))),
            'moduleRouteCounts' => array_ksort_recursive_copy($moduleCounts),
        ],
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
                    'bearerFormat' => 'tt_ API token (or ttapp_ delegated app token on /api/tiny-tickets/v1/portal)',
                    'description' => 'Authorization: Bearer tt_... API token. API-only service/bot accounts cannot use interactive form login or HTTP Basic; issue a full token bound to the bot account roles/scopes. Delegated app tokens use ttapp_... with caller/provider audience and scope subset.',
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
    foreach (['Limit', 'Offset', 'Search', 'Sort', 'Order'] as $param) {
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
