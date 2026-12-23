<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\JobDTO;

/** Storage-backed durable background job repository contract. */
interface JobRepositoryInterface
{
    public function find(string $id): ?JobDTO;

    /** @return array{job:JobDTO,created:bool} */
    public function create(JobDTO $job): array;

    public function save(JobDTO $job): void;

    public function delete(string $id): bool;

    /**
     * @param array{tenantId?:string,type?:string,status?:string,limit?:int,offset?:int} $filters
     * @return array{items:JobDTO[],total:int}
     */
    public function list(array $filters = []): array;

    /**
     * Atomically claim due queued jobs (or expired leases) up to limit.
     *
     * @param string[] $types optional type filter
     * @param string|null $tenantId optional tenant runtime scope (null claims tenant + platform scopes)
     * @return JobDTO[]
     */
    public function claim(string $workerId, int $limit, int $leaseSeconds, array $types = [], ?string $tenantId = null): array;

    public function purgeTenant(string $tenantId): int;
}
