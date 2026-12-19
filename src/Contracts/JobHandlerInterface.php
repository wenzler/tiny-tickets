<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\JobDTO;

/** Handler for one durable job type. Handlers must tolerate at-least-once execution. */
interface JobHandlerInterface
{
    public function type(): string;

    /** @return array<string, mixed> safe machine-readable result summary */
    public function handle(JobDTO $job): array;
}
