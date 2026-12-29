<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;

/** Standard tenant identity/timezone context provider. */
final class TenantContextProvider implements ContextProviderInterface
{
    public function id(): string { return 'core:context.tenant'; }
    public function appId(): string { return 'core'; }
    public function attributes(): array { return ['core.attr.tenant.id', 'core.attr.tenant.timezone']; }
    public function relations(): array { return []; }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($request, $base);
        return [
            'attributes' => [
                'core.attr.tenant.id' => $ctx->tenant->id,
                'core.attr.tenant.timezone' => $ctx->tenant->timezone !== '' ? $ctx->tenant->timezone : 'UTC',
            ],
        ];
    }
}
