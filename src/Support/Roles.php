<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Canonical role identifiers, BMC Helix-inspired naming and legacy aliases.
 * Legacy role keys are accepted on input and migrated to the canonical ids.
 */
final class Roles
{
    public const MASTER = 'master_administrator';
    public const TENANT_ADMIN = 'tenant_administrator';
    public const INCIDENT_MANAGER = 'incident_manager';
    public const INCIDENT_COORDINATOR = 'incident_coordinator';
    public const CHANGE_MANAGER = 'change_manager';
    public const CHANGE_COORDINATOR = 'change_coordinator';
    public const ASSET_MANAGER = 'asset_manager';
    public const MESSAGE_GATEWAY = 'message_gateway';
    public const CI_DISCOVERY = 'ci_discovery';
    public const SERVICE_REQUESTER = 'service_requester';

    /** @var array<string, string> */
    public const ALIASES = [
        'master_admin' => self::MASTER,
        'tenant_admin' => self::TENANT_ADMIN,
        'manager' => self::INCIDENT_MANAGER,
        'agent' => self::INCIDENT_COORDINATOR,
        'change_agent' => self::CHANGE_COORDINATOR,
        'requester' => self::SERVICE_REQUESTER,
    ];

    public static function canonical(string $role): string
    {
        $role = trim($role);
        return self::ALIASES[$role] ?? $role;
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
