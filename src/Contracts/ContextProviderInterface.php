<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;

/**
 * Contributes validated attributes/relations/context sections to an
 * EvaluationContext. Providers are deterministic and tenant-scoped; returned
 * attributes must be declared and registered in AttributeRegistry and values
 * must match their typed schema. Providers cannot override actor/tenant/scope
 * authority.
 */
interface ContextProviderInterface
{
    public function id(): string;

    public function appId(): string;

    /** @return string[] declared attribute ids supplied by this provider */
    public function attributes(): array;

    /** @return string[] declared relation ids supplied by this provider */
    public function relations(): array;

    /**
     * @param array<string,mixed> $base current validated context envelope
     * @return array<string,mixed> partial context contribution
     */
    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array;
}
