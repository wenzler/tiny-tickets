<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Model\AppModelDefinition;

/**
 * An app runtime provider contributes its schema-versioned AppModel
 * (objects/methods/tree/capabilities/role packs/context/relations/screens).
 */
interface AppModelContributorInterface
{
    /** @return AppModelDefinition|array<string,mixed> */
    public function appModel(): AppModelDefinition|array;
}
