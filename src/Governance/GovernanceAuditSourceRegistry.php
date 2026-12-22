<?php

declare(strict_types=1);

namespace TinyTickets\Governance;

use InvalidArgumentException;
use TinyTickets\Contracts\GovernanceAuditSourceInterface;

/** Ordered registry of unified Governance audit sources. */
final class GovernanceAuditSourceRegistry
{
    /** @var array<string, GovernanceAuditSourceInterface> */
    private array $sources = [];

    public function register(GovernanceAuditSourceInterface $source): void
    {
        $id = trim($source->id());
        if ($id === '') {
            throw new InvalidArgumentException('Governance audit source id must not be empty.');
        }
        if (isset($this->sources[$id])) {
            throw new InvalidArgumentException('Duplicate governance audit source id: ' . $id);
        }
        $this->sources[$id] = $source;
    }

    /** @return GovernanceAuditSourceInterface[] */
    public function all(): array
    {
        return array_values($this->sources);
    }

    public function get(string $id): ?GovernanceAuditSourceInterface
    {
        return $this->sources[$id] ?? null;
    }

    /** @return array<int,array{id:string,label:string,category:string,app:string}> */
    public function metadata(): array
    {
        return array_values(array_map(static fn (GovernanceAuditSourceInterface $source): array => [
            'id' => $source->id(),
            'label' => $source->label(),
            'category' => $source->category(),
            'app' => $source->app(),
        ], $this->all()));
    }
}
