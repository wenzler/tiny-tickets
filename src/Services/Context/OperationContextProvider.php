<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;

/** Standard operation/query/input context provider. */
final class OperationContextProvider implements ContextProviderInterface
{
    public function id(): string { return 'core:context.operation'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return ['core.attr.action.name', 'core.attr.action.capability', 'core.attr.action.http_method', 'core.attr.action.fields'];
    }

    public function relations(): array { return []; }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($ctx, $base);
        $attributes = ['core.attr.action.name' => $request->operationName()];
        if (is_string($request->capability) && trim($request->capability) !== '') {
            $attributes['core.attr.action.capability'] = trim($request->capability);
        }
        if (is_string($request->httpMethod) && trim($request->httpMethod) !== '') {
            $attributes['core.attr.action.http_method'] = strtoupper(trim($request->httpMethod));
        }
        if ($request->fields !== []) {
            $attributes['core.attr.action.fields'] = array_values(array_unique(array_map('strval', $request->fields)));
        }
        return ['attributes' => $attributes];
    }
}
