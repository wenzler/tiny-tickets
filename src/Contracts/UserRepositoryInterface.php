<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\UserDTO;

/**
 * Persistence boundary for the user database and the application secret.
 * The JSON implementation stores both in data/secrets.json. A replacement
 * backend (SQL, LDAP, external IdP) only has to implement this interface.
 */
interface UserRepositoryInterface
{
    public function isInitialized(): bool;

    /**
     * Atomically store the first master administrator, the application secret
     * and the setup timestamp. Must throw if the installation is initialised.
     */
    public function initialize(UserDTO $masterAdmin, string $appSecret, string $timestamp): void;

    /** Hex-encoded secret used to sign unsubscribe tokens and similar links. */
    public function appSecret(): string;

    /** Stable key used only for keyed hashes of app client secrets (survives app-secret rotation). */
    public function credentialHashSecret(): string;

    /** Rotate the installation app secret while preserving app-credential hash verification. @return array<string,mixed> */
    public function rotateAppSecret(string $newSecret): array;

    public function findById(string $id): ?UserDTO;

    public function findByEmail(string $email): ?UserDTO;

    public function findByTenantEmail(string $tenantId, string $email): ?UserDTO;

    /** @return UserDTO[] */
    public function findAllByEmail(string $email): array;

    /** @return UserDTO[] */
    public function all(): array;

    /** @return UserDTO[] */
    public function forTenant(string $tenantId): array;

    public function save(UserDTO $user): void;

    public function countActiveWithRole(string $role): int;
}
