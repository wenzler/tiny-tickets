<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/** An app runtime provider may contribute bounded relation resolvers for its AppModel relations. */
interface RelationResolverContributorInterface
{
    /** @return RelationResolverInterface[] */
    public function relationResolvers(): array;
}
