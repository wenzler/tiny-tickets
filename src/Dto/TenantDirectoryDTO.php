<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Per-tenant LDAP / Active Directory connection configuration. The bind
 * password is stored encrypted at rest and never returned by the API.
 */
final class TenantDirectoryDTO
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public bool $enabled,
        public string $host,
        public int $port,
        public string $encryption,
        public bool $tlsVerify,
        public string $baseDn,
        public string $bindDn,
        public string $bindPasswordEncrypted,
        public string $userFilter,
        public string $nameAttribute,
        public string $emailAttribute,
        public string $idAttribute,
        public string $titleAttribute,
        public string $phoneAttribute,
        public string $locationAttribute,
        public string $createdAt,
        public string $updatedAt,
        public bool $autoProvision = true,
        public string $defaultRole = 'app:tiny_tickets:service_requester',
        public string $organisationName = '',
        public string $organisationAttribute = 'company',
        public string $groupAttribute = 'memberOf',
        /** @var array<int, array{group:string,role:string}> */
        public array $roleMappings = [],
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (bool) ($data['enabled'] ?? true),
            (string) ($data['host'] ?? ''),
            (int) ($data['port'] ?? 389),
            (string) ($data['encryption'] ?? 'starttls'),
            (bool) ($data['tlsVerify'] ?? true),
            (string) ($data['baseDn'] ?? ''),
            (string) ($data['bindDn'] ?? ''),
            (string) ($data['bindPasswordEncrypted'] ?? ''),
            (string) ($data['userFilter'] ?? '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))'),
            (string) ($data['nameAttribute'] ?? 'displayName'),
            (string) ($data['emailAttribute'] ?? 'mail'),
            (string) ($data['idAttribute'] ?? 'entryUUID'),
            (string) ($data['titleAttribute'] ?? 'title'),
            (string) ($data['phoneAttribute'] ?? 'telephoneNumber'),
            (string) ($data['locationAttribute'] ?? 'physicalDeliveryOfficeName'),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            (bool) ($data['autoProvision'] ?? true),
            in_array(($data['defaultRole'] ?? 'app:tiny_tickets:service_requester'), ['core:master_administrator', 'core:tenant_administrator'], true) ? 'app:tiny_tickets:service_requester' : (string) ($data['defaultRole'] ?? 'app:tiny_tickets:service_requester'),
            (string) ($data['organisationName'] ?? ''),
            (string) ($data['organisationAttribute'] ?? 'company'),
            (string) ($data['groupAttribute'] ?? 'memberOf'),
            self::normalizeMappings($data['roleMappings'] ?? []),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'enabled' => $this->enabled,
            'host' => $this->host,
            'port' => $this->port,
            'encryption' => $this->encryption,
            'tlsVerify' => $this->tlsVerify,
            'baseDn' => $this->baseDn,
            'bindDn' => $this->bindDn,
            'bindPasswordEncrypted' => $this->bindPasswordEncrypted,
            'userFilter' => $this->userFilter,
            'nameAttribute' => $this->nameAttribute,
            'emailAttribute' => $this->emailAttribute,
            'idAttribute' => $this->idAttribute,
            'titleAttribute' => $this->titleAttribute,
            'phoneAttribute' => $this->phoneAttribute,
            'locationAttribute' => $this->locationAttribute,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'autoProvision' => $this->autoProvision,
            'defaultRole' => $this->defaultRole,
            'organisationName' => $this->organisationName,
            'organisationAttribute' => $this->organisationAttribute,
            'groupAttribute' => $this->groupAttribute,
            'roleMappings' => array_values($this->roleMappings),
        ];
    }

    /** @return array<int, array{group:string,role:string}> */
    private static function normalizeMappings(mixed $raw): array
    {
        $out = [];
        if (!is_array($raw)) {
            return $out;
        }
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $group = trim((string) ($row['group'] ?? ''));
            $role = trim((string) ($row['role'] ?? ''));
            if ($group !== '' && $role !== '') {
                $out[] = ['group' => $group, 'role' => $role];
            }
        }
        return $out;
    }
}
