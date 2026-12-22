<?php

declare(strict_types=1);

namespace TinyTickets\Archive;

use InvalidArgumentException;
use TinyTickets\Contracts\ArchiveObjectProviderInterface;

/** Ordered registry of archive/lifecycle providers. */
final class ArchiveObjectProviderRegistry
{
    /** @var array<string, ArchiveObjectProviderInterface> */
    private array $providers = [];
    /** @var array<string, array{provider:string,descriptor:array<string,mixed>}> */
    private array $objectTypes = [];

    public function register(ArchiveObjectProviderInterface $provider): void
    {
        $id = trim($provider->id());
        if ($id === '') {
            throw new InvalidArgumentException('Archive provider id must not be empty.');
        }
        if (isset($this->providers[$id])) {
            throw new InvalidArgumentException('Duplicate archive provider id: ' . $id);
        }
        $types = $provider->objectTypes();
        if ($types === []) {
            throw new InvalidArgumentException('Archive provider must declare at least one object type: ' . $id);
        }
        foreach ($types as $objectType => $descriptor) {
            $objectType = trim((string) $objectType);
            if ($objectType === '' || isset($this->objectTypes[$objectType])) {
                throw new InvalidArgumentException('Duplicate or empty archive object type: ' . $objectType);
            }
            $this->objectTypes[$objectType] = [
                'provider' => $id,
                'descriptor' => [
                    'label' => (string) ($descriptor['label'] ?? $objectType),
                    'description' => (string) ($descriptor['description'] ?? ''),
                    'defaultAgeDays' => max(1, (int) ($descriptor['defaultAgeDays'] ?? 90)),
                    'supportsAnonymise' => (bool) ($descriptor['supportsAnonymise'] ?? true),
                    'supportedExpireModes' => array_values(array_map('strval', is_array($descriptor['supportedExpireModes'] ?? null) ? $descriptor['supportedExpireModes'] : ['purge', 'tombstone', 'anonymize'])),
                    'archiveUnit' => (string) ($descriptor['archiveUnit'] ?? 'record'),
                ],
            ];
        }
        $this->providers[$id] = $provider;
    }

    /** @return ArchiveObjectProviderInterface[] */
    public function all(): array
    {
        return array_values($this->providers);
    }

    public function get(string $providerId): ?ArchiveObjectProviderInterface
    {
        return $this->providers[$providerId] ?? null;
    }

    /** @return array<string,array<string,mixed>> objectType => descriptor + provider id */
    public function descriptors(): array
    {
        $out = [];
        foreach ($this->objectTypes as $type => $row) {
            $out[$type] = $row['descriptor'] + ['provider' => $row['provider']];
        }
        return $out;
    }

    public function providerFor(string $objectType): ?ArchiveObjectProviderInterface
    {
        $id = $this->objectTypes[$objectType]['provider'] ?? null;
        return $id !== null ? ($this->providers[$id] ?? null) : null;
    }

    /** @return array<int,array{id:string,objectTypes:array<int,string>}> */
    public function metadata(): array
    {
        $out = [];
        foreach ($this->providers as $id => $provider) {
            $out[] = [
                'id' => $id,
                'label' => match ($id) {
                    'tiny_tickets' => 'Tiny Tickets records',
                    'tiny_tickets_customers' => 'Tiny Tickets customers & contracts',
                    'doc_drawer' => 'Doc Drawer',
                    'scope_crepe' => 'Scope Crepe projects',
                    'sale_sail' => 'Sale Sail CRM',
                    'work_plaza' => 'Work Plaza products',
                    default => $id,
                },
                'objectTypes' => array_keys($provider->objectTypes()),
            ];
        }
        return $out;
    }
}
