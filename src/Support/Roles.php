<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Canonical namespaced role identifiers. Kernel roles use core:*; app roles
 * use app:<appId>:<role>. No legacy aliases are retained.
 */
final class Roles
{
    public const MASTER = 'core:master_administrator';
    public const PLATFORM_ADMIN = 'core:platform_administrator';
    public const TENANT_ADMIN = 'core:tenant_administrator';
    public const INCIDENT_MANAGER = 'app:tiny_tickets:incident_manager';
    public const INCIDENT_COORDINATOR = 'app:tiny_tickets:incident_coordinator';
    public const SUPPORT_AGENT = 'app:tiny_tickets:support_agent';
    public const CHANGE_MANAGER = 'app:tiny_tickets:change_manager';
    public const CHANGE_COORDINATOR = 'app:tiny_tickets:change_coordinator';
    public const CONFIGURATION_MANAGER = 'app:tiny_tickets:configuration_manager';
    public const DATA_ADMIN = 'app:tiny_tickets:data_admin';
    public const DATA_MANAGER = 'app:tiny_tickets:data_manager';
    public const MESSAGE_GATEWAY = 'core:message_gateway';
    public const CI_DISCOVERY = 'app:tiny_tickets:ci_discovery';
    public const SERVICE_REQUESTER = 'app:tiny_tickets:service_requester';

    public static function canonical(string $role): string
    {
        return trim($role);
    }

    /**
     * @param array<int, mixed> $roles
     * @return string[]
     */
    public static function canonicalList(array $roles): array
    {
        $out = [];
        foreach ($roles as $role) {
            if (!is_string($role) || trim($role) === '') {
                continue;
            }
            $canonical = self::canonical($role);
            if (!in_array($canonical, $out, true)) {
                $out[] = $canonical;
            }
        }
        return $out;
    }
}
