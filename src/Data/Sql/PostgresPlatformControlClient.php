<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use TinyTickets\Contracts\PlatformControlClientInterface;
use TinyTickets\Data\Json\JsonTenantRepository;
use TinyTickets\Dto\TenantDTO;

/**
 * Shared PostgreSQL implementation of the platform control-plane client:
 * tenants/secrets/platform jobs/control documents live in the shared control
 * database (app_settings, users, tenants, global_documents) rather than a
 * node-local JSON file. Writes run in serializable-safe transactions with
 * bounded retry and in-process document advisory locking.
 */
final class PostgresPlatformControlClient implements PlatformControlClientInterface
{
    private readonly JsonTenantRepository $repository;

    public function __construct(private readonly PostgresDocumentStore $store)
    {
        $this->repository = new JsonTenantRepository($store);
    }

    public function store(): PostgresDocumentStore
    {
        return $this->store;
    }

    public function connection(): PostgresConnection
    {
        return $this->store->connection();
    }

    /** @return TenantDTO[] */
    public function all(): array
    {
        return $this->repository->all();
    }

    public function find(string $id): ?TenantDTO
    {
        return $this->repository->find($id);
    }

    public function findBySlug(string $slug): ?TenantDTO
    {
        return $this->repository->findBySlug($slug);
    }

    public function save(TenantDTO $tenant): void
    {
        $this->repository->save($tenant);
    }

    public function delete(string $id): void
    {
        $this->repository->delete($id);
    }

    /** @param array<string, mixed> $default @return array<string, mixed> */
    public function readControl(string $file, array $default = []): array
    {
        return $this->store->read($file, $default);
    }

    /** @param array<string, mixed> $default */
    public function mutateControl(string $file, callable $mutator, array $default = []): mixed
    {
        return $this->store->mutate($file, $mutator, $default);
    }

    public function saveTenant(TenantDTO $tenant): void
    {
        $this->repository->save($tenant);
    }

    public function deleteTenant(string $id): void
    {
        $this->repository->delete($id);
    }

    /** @return array{ok:bool,version:int,error?:string} */
    public function health(): array
    {
        try {
            $this->store->pdo()->query('SELECT 1');
            PostgresSchema::assertReady($this->store->pdo());
            return ['ok' => true, 'version' => PostgresSchema::VERSION];
        } catch (\Throwable $e) {
            return ['ok' => false, 'version' => 0, 'error' => PostgresConnection::sanitizeMessage($e->getMessage())];
        }
    }
}
