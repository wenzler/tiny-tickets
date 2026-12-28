<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * A module/app contributes declarative UI views and navigation groups to the
 * shared gatekeeping projection. Views reference authorization object types
 * and operations instead of duplicating a role/permission matrix; the server
 * resolves them through AuthorizationService and the shared role catalogue.
 *
 * Descriptor shape:
 * `appId`, optional `groups` (id, label/labelKey, icon, order) and `views`
 * (id, route, optional routePatterns, `require`/`anyOf` conditions with
 * `object`, `operation` and optional `scope`, optional `nav` placement with
 * group/key/label or labelKey/icon/order).
 *
 * @return array<string, mixed>
 */
interface UiGatekeepingContributorInterface
{
    public function uiGatekeeping(): array;
}
