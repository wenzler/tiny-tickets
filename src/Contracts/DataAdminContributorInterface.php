<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\App;

/**
 * Optional module/plugin contract for contributing tenant data-administration
 * catalogues. Built-in modules and apps use this to declare editable option
 * lists and named data-admin resources (with the actions, permissions and
 * maker-checker behaviour that apply) without editing core Data management.
 */
interface DataAdminContributorInterface
{
    /**
     * Return option-list and data-admin resource descriptors for this module.
     *
     * @return array{
     *   optionLists?: array<int|string, array<string, mixed>>,
     *   resources?: array<int|string, array<string, mixed>>
     * }
     */
    public function contributeDataAdmin(App $app): array;
}
