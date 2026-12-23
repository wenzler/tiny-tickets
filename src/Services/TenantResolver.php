<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\Request;
use TinyTickets\Dto\TenantDTO;

/**
 * Resolves the tenant realm before authentication/API dispatch. Priority:
 * explicit path prefix /t/<slug>/, configured host/domain binding, query
 * parameter tenant=<slug>, or API request body tenant slug when supplied.
 */
final class TenantResolver
{
    public function __construct(private readonly TenantRepositoryInterface $tenants)
    {
    }

    /** @return array{slug:string,path:string}|null */
    public function pathTenant(Request $request): ?array
    {
        if (preg_match('#^/t/([A-Za-z0-9][A-Za-z0-9-]{0,31})(/.*)?$#', $request->path, $m) === 1) {
            $rest = isset($m[2]) && $m[2] !== '' ? $m[2] : '/';
            return ['slug' => strtolower($m[1]), 'path' => $rest];
        }
        return null;
    }

    public function resolve(Request $request, ?string $explicitSlug = null): ?TenantDTO
    {
        $prefixedSlug = strtolower(trim((string) ($request->resolvedTenantSlug ?? '')));
        if ($prefixedSlug !== '') {
            $tenant = $this->tenants->findBySlug($prefixedSlug);
            if ($tenant !== null) {
                return $tenant;
            }
        }
        $pathTenant = $this->pathTenant($request);
        if ($pathTenant !== null) {
            $tenant = $this->tenants->findBySlug($pathTenant['slug']);
            if ($tenant !== null) {
                return $tenant;
            }
        }
        $slug = strtolower(trim((string) ($explicitSlug
            ?? $request->queryString('tenant')
            ?? $request->queryString('tenantSlug')
            ?? '')));
        if ($slug !== '') {
            $tenant = $this->tenants->findBySlug($slug);
            if ($tenant !== null) {
                return $tenant;
            }
        }
        $host = strtolower(trim((string) ($request->header('host') ?? '')));
        if ($host !== '') {
            $host = preg_replace('/:\d+$/', '', $host) ?? $host;
            $tenant = $this->findForHost($host);
            if ($tenant !== null) {
                return $tenant;
            }
        }
        return null;
    }

    public function findForHost(string $host): ?TenantDTO
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return null;
        }
        $all = $this->tenants->all();
        foreach ($all as $tenant) {
            if (in_array($host, array_map('strtolower', $tenant->domains), true)) {
                return $tenant;
            }
        }
        // Tenant slug subdomain (tenant.example.com / tenant.localhost) when not
        // explicitly overridden by another tenant's configured domain.
        $label = explode('.', $host)[0] ?? '';
        if ($label !== '') {
            foreach ($all as $tenant) {
                if (strtolower($tenant->slug) === $label) {
                    return $tenant;
                }
            }
        }
        return null;
    }

    /** @return TenantDTO[] */
    public function publicTenants(): array
    {
        return $this->tenants->all();
    }
}
