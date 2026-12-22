<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

use InvalidArgumentException;
use TinyTickets\Contracts\PrivacySubjectProviderInterface;

/** Ordered registry of business-app privacy providers. */
final class PrivacySubjectProviderRegistry
{
    /** @var array<string, PrivacySubjectProviderInterface> */
    private array $providers = [];

    public function register(PrivacySubjectProviderInterface $provider): void
    {
        $id = trim($provider->id());
        if ($id === '') {
            throw new InvalidArgumentException('Privacy provider id must not be empty.');
        }
        if (isset($this->providers[$id])) {
            throw new InvalidArgumentException('Duplicate privacy provider id: ' . $id);
        }
        $this->providers[$id] = $provider;
    }

    /** @return PrivacySubjectProviderInterface[] */
    public function all(): array
    {
        return array_values($this->providers);
    }

    public function get(string $id): ?PrivacySubjectProviderInterface
    {
        return $this->providers[$id] ?? null;
    }

    /** @return array<int,array{id:string,label:string,capabilities:string[]}> */
    public function metadata(): array
    {
        return array_values(array_map(static fn (PrivacySubjectProviderInterface $provider): array => [
            'id' => $provider->id(),
            'label' => $provider->label(),
            'capabilities' => array_values($provider->capabilities()),
        ], $this->all()));
    }
}
