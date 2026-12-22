<?php

declare(strict_types=1);

namespace TinyTickets\Governance;

use InvalidArgumentException;
use TinyTickets\Contracts\GovernanceEvidenceProviderInterface;

/** Ordered registry of cross-app evidence index providers. */
final class GovernanceEvidenceProviderRegistry
{
    /** @var array<string, GovernanceEvidenceProviderInterface> */
    private array $providers = [];

    public function register(GovernanceEvidenceProviderInterface $provider): void
    {
        $id = trim($provider->id());
        if ($id === '') {
            throw new InvalidArgumentException('Governance evidence provider id must not be empty.');
        }
        if (isset($this->providers[$id])) {
            throw new InvalidArgumentException('Duplicate governance evidence provider id: ' . $id);
        }
        $this->providers[$id] = $provider;
    }

    /** @return GovernanceEvidenceProviderInterface[] */
    public function all(): array
    {
        return array_values($this->providers);
    }

    public function get(string $id): ?GovernanceEvidenceProviderInterface
    {
        return $this->providers[$id] ?? null;
    }

    /** @return array<int,array{id:string,label:string,app:string,category:string}> */
    public function metadata(): array
    {
        return array_values(array_map(static fn (GovernanceEvidenceProviderInterface $provider): array => [
            'id' => $provider->id(),
            'label' => $provider->label(),
            'app' => $provider->app(),
            'category' => $provider->category(),
        ], $this->all()));
    }
}
