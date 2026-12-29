<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Model\EvaluationContext;

/**
 * Typed domain hook contract for constraints not covered by declarative
 * conditions. Hooks declare consumed attributes/relations; the framework
 * validates declarations and only invokes hooks after capability/context
 * checks (hooks may add obligations or deny, never widen authority).
 */
interface PolicyHookInterface
{
    public function id(): string;

    /** @return string[] registered attribute ids consumed by this hook */
    public function attributes(): array;

    /** @return string[] relation ids consumed by this hook */
    public function relations(): array;

    /**
     * @param array<string,mixed> $options evaluation options
     * @return bool|array{allowed:bool,reason?:string,obligations?:array<int,array<string,mixed>|mixed>,metadata?:array<string,mixed>}
     */
    public function evaluate(EvaluationContext $context, array $options = []): bool|array;
}
