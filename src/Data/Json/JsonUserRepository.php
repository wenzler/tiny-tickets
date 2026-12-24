<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Crypto;

/**
 * User directory and system secret stored in data/secrets.json.
 *
 * The file holds bcrypt/argon password hashes, roles and support-group
 * membership. It lives outside the web root and is chmod 0600 on POSIX hosts.
 */
final class JsonUserRepository implements UserRepositoryInterface
{
    private const FILE = 'secrets.json';

    private const DEFAULT_DOC = [
        'version' => 1,
        'app' => [
            'initialized' => false,
            'appSecret' => null,
            'credentialHashSecretEncrypted' => null,
            'setupCompletedAt' => null,
        ],
        'users' => [],
    ];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function isInitialized(): bool
    {
        $doc = $this->read();
        return ($doc['app']['initialized'] ?? false) === true && count($doc['users'] ?? []) > 0;
    }

    public function initialize(UserDTO $masterAdmin, string $appSecret, string $timestamp): void
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($masterAdmin, $appSecret, $timestamp): void {
            $doc['version'] = 1;
            $doc['app'] = $doc['app'] ?? self::DEFAULT_DOC['app'];
            $doc['users'] = $doc['users'] ?? [];
            if (($doc['app']['initialized'] ?? false) === true || $doc['users'] !== []) {
                throw new RuntimeException('already_initialized');
            }
            $doc['app']['initialized'] = true;
            $doc['app']['appSecret'] = $appSecret;
            $doc['app']['credentialHashSecretEncrypted'] = Crypto::encrypt(bin2hex(random_bytes(32)), $appSecret);
            $doc['app']['setupCompletedAt'] = $timestamp;
            $doc['users'][] = $masterAdmin->toArray();
        }, self::DEFAULT_DOC);
        $this->store->restrict(self::FILE, 0600);
    }

    public function appSecret(): string
    {
        $doc = $this->read();
        $secret = $doc['app']['appSecret'] ?? null;
        if (!is_string($secret) || $secret === '') {
            throw new RuntimeException('Application secret is not initialised.');
        }
        return $secret;
    }

    public function credentialHashSecret(): string
    {
        $doc = $this->read();
        $appSecret = $this->appSecret();
        $encrypted = $doc['app']['credentialHashSecretEncrypted'] ?? null;
        if (is_string($encrypted) && $encrypted !== '') {
            $decoded = Crypto::decrypt($encrypted, $appSecret);
            if ($decoded !== '') {
                return $decoded;
            }
            throw new RuntimeException('Application credential hash key cannot be decrypted.');
        }
        // Legacy plaintext key or pre-rotation installation: use it until the next rotation wraps it encrypted.
        $secret = $doc['app']['credentialHashSecret'] ?? null;
        if (is_string($secret) && $secret !== '') {
            return $secret;
        }
        return $appSecret;
    }

    /** @return array<string,mixed> */
    public function rotateAppSecret(string $newSecret): array
    {
        $newSecret = trim($newSecret);
        if (strlen($newSecret) < 32) {
            throw new RuntimeException('The new application secret must be at least 32 characters long.');
        }
        $old = $this->appSecret();
        if (hash_equals($old, $newSecret)) {
            throw new RuntimeException('The new application secret must differ from the current secret.');
        }
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $hashKey = $this->credentialHashSecret();
        $this->store->mutate(self::FILE, static function (array &$doc) use ($newSecret, $now, $hashKey): void {
            $doc['version'] = 1;
            $app = is_array($doc['app'] ?? null) ? $doc['app'] : self::DEFAULT_DOC['app'];
            $app['credentialHashSecretEncrypted'] = Crypto::encrypt($hashKey, $newSecret);
            unset($app['credentialHashSecret']);
            $app['appSecret'] = $newSecret;
            $app['secretRotatedAt'] = $now;
            $doc['app'] = $app;
        }, self::DEFAULT_DOC);
        $this->store->restrict(self::FILE, 0600);
        return ['rotatedAt' => $now, 'credentialHashSecretPreserved' => true];
    }

    public function findById(string $id): ?UserDTO
    {
        foreach ($this->rawUsers() as $user) {
            if (is_array($user) && ($user['id'] ?? null) === $id) {
                return UserDTO::fromArray($user);
            }
        }
        return null;
    }

    public function findByEmail(string $email): ?UserDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->rawUsers() as $user) {
            if (is_array($user) && strtolower((string) ($user['email'] ?? '')) === $email) {
                return UserDTO::fromArray($user);
            }
        }
        return null;
    }

    public function findByTenantEmail(string $tenantId, string $email): ?UserDTO
    {
        $email = strtolower(trim($email));
        foreach ($this->rawUsers() as $user) {
            if (is_array($user)
                && ($user['tenantId'] ?? null) === $tenantId
                && strtolower((string) ($user['email'] ?? '')) === $email) {
                return UserDTO::fromArray($user);
            }
        }
        return null;
    }

    /** @return UserDTO[] */
    public function findAllByEmail(string $email): array
    {
        $email = strtolower(trim($email));
        $out = [];
        foreach ($this->rawUsers() as $user) {
            if (is_array($user) && strtolower((string) ($user['email'] ?? '')) === $email) {
                $out[] = UserDTO::fromArray($user);
            }
        }
        return $out;
    }

    public function all(): array
    {
        $out = [];
        foreach ($this->rawUsers() as $user) {
            if (is_array($user)) {
                $out[] = UserDTO::fromArray($user);
            }
        }
        return $out;
    }

    public function forTenant(string $tenantId): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (UserDTO $user): bool => $user->tenantId === $tenantId
        ));
    }

    public function save(UserDTO $user): void
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($user): void {
            $doc['users'] = $doc['users'] ?? [];
            $found = false;
            foreach ($doc['users'] as $index => $existing) {
                if (is_array($existing) && ($existing['id'] ?? null) === $user->id) {
                    $doc['users'][$index] = $user->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['users'][] = $user->toArray();
            }
        }, self::DEFAULT_DOC);
        $this->store->restrict(self::FILE, 0600);
    }

    public function countActiveWithRole(string $role): int
    {
        $count = 0;
        foreach ($this->all() as $user) {
            if ($user->active && $user->hasRole($role)) {
                $count++;
            }
        }
        return $count;
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        return $this->store->read(self::FILE, self::DEFAULT_DOC);
    }

    /** @return array<int, mixed> */
    private function rawUsers(): array
    {
        $users = $this->read()['users'] ?? [];
        return is_array($users) ? $users : [];
    }
}
