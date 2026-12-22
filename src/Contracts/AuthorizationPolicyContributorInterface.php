<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * A module/app policy contributor declares object types, operations, scope
 * types, role grants, permission requirements, visibility filters and domain
 * hooks for the shared authorization registry. The descriptor is metadata plus
 * optional PHP callables; JSON catalogs strip the callables.
 */
interface AuthorizationPolicyContributorInterface
{
    /**
     * Return a policy descriptor:
     * `appId`, `objectTypes` (keyed by object type id) with `label`,
     * `operations`, `scopeTypes`, `roleGrants`, `permissionGrants`,
     * `appScopes`, `overrideRoles`/`allowMasterOverride`, `ownership`, `acl`,
     * `constraints` and `visibility`.
     *
     * @return array<string, mixed>
     */
    public function authorizationPolicy(): array;
}
