<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Model\FrameworkMigrationDefinition;

/**
 * An app runtime provider contributes legacy role/permission mappings and
 * declarative ownership document migration metadata for offline upgrades.
 */
interface FrameworkMigrationContributorInterface
{
    /** @return FrameworkMigrationDefinition|array<string,mixed> */
    public function frameworkMigration(): FrameworkMigrationDefinition|array;
}
