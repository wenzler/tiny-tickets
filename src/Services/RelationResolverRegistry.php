<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\RelationResolverInterface;

/** Registry of standard and app-contributed bounded relation resolvers. */
final class RelationResolverRegistry
{
    public const STANDARD_RESOLVERS = ['teams', 'membership', 'ownership', 'sharing', 'acl', 'role_slots', 'app'];

    /** @var array<string,RelationResolverInterface> */
    private array $resolvers = [];

    public function register(RelationResolverInterface $resolver): void
    {
        $id = trim($resolver->id());
        if ($id === '' || preg_match('/^[A-Za-z0-9_.:-]+$/', $id) !== 1) {
            throw new RuntimeException('Invalid relation resolver id: ' . $id);
        }
        if (!in_array($id, self::STANDARD_RESOLVERS, true) && !str_starts_with($id, 'app:')) {
            throw new RuntimeException('Custom relation resolver id must use app:<appId>: namespace: ' . $id);
        }
        if (isset($this->resolvers[$id])) {
            throw new RuntimeException('Duplicate relation resolver id: ' . $id);
        }
        $this->resolvers[$id] = $resolver;
    }

    public function has(string $id): bool
    {
        return isset($this->resolvers[trim($id)]);
    }

    public function get(string $id): ?RelationResolverInterface
    {
        return $this->resolvers[trim($id)] ?? null;
    }

    public function require(string $id): RelationResolverInterface
    {
        $resolver = $this->get($id);
        if ($resolver === null) {
            throw new RuntimeException('Unknown relation resolver: ' . $id);
        }
        return $resolver;
    }

    /** @return array<string,RelationResolverInterface> */
    public function all(): array
    {
        return $this->resolvers;
    }

    /** @return string[] */
    public function ids(): array
    {
        $ids = array_keys($this->resolvers);
        sort($ids, SORT_STRING);
        return $ids;
    }
}
