<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/** An app runtime provider may contribute executable EvaluationContext providers. */
interface ContextProviderContributorInterface
{
    /** @return ContextProviderInterface[] */
    public function contextProviders(): array;
}
