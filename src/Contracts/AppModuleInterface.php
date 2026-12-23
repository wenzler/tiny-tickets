<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\App;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Deployment contract for an app module. Modules may implement this in
 * addition to ModuleInterface to declare their tenant storage namespace,
 * migrations, provider/consumer scopes, events and frontend mount metadata.
 */
interface AppModuleInterface
{
    public function appId(): string;

    public function storageNamespace(): string;

    /** @return array<int, array<string, mixed>> */
    public function migrations(): array;

    /** @return string[] */
    public function provides(): array;

    /** @return string[] */
    public function requires(): array;

    /** @return array<int, array<string, mixed>> */
    public function events(): array;

    /** @return array{mode:string,mount:string,url?:string} */
    public function frontend(): array;

    /** @return array{base:string,canonical?:string} */
    public function api(): array;
}
