<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\DrawerRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\RoleAssignmentDTO;

/**
 * Doc Drawer role checks combining tenant-wide permissions, drawer-scoped role
 * assignments (Users page), and per-drawer ACL entries for users, Tiny Tickets
 * groups and AD/LDAP directory groups.
 */
final class DrawerAccessService
{
    /** @var array<string, string[]> */
    private const ROLE_PERMISSIONS = [
        'app:doc_drawer:drawer_reader' => ['app:doc_drawer:drawer.view'],
        'app:doc_drawer:drawer_author' => ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit'],
        'app:doc_drawer:drawer_reviewer' => ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.review'],
        'app:doc_drawer:drawer_publisher' => ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.publish'],
        'app:doc_drawer:drawer_admin' => ['app:doc_drawer:drawer.view', 'app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'],
    ];

    public function __construct(private readonly ?DrawerRepositoryInterface $drawers = null)
    {
    }

    public function rolePermissions(): array
    {
        return self::ROLE_PERMISSIONS;
    }

    public function canManageDrawers(AuthContextDTO $ctx): bool
    {
        return $ctx->tenantCan('app:doc_drawer:drawer.manage');
    }

    public function canManage(AuthContextDTO $ctx, string $drawerId): bool
    {
        if ($ctx->tenantCan('app:doc_drawer:drawer.manage') || $ctx->allowsScoped('app:doc_drawer:drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])) {
            return true;
        }
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->aclAllows($ctx, $drawer, 'app:doc_drawer:drawer.manage');
    }

    public function canEdit(AuthContextDTO $ctx, string $drawerId): bool
    {
        if ($ctx->tenantCan('app:doc_drawer:drawer.edit') || $ctx->tenantCan('app:doc_drawer:drawer.manage')
            || $ctx->allowsScoped('app:doc_drawer:drawer.edit', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('app:doc_drawer:drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])) {
            return true;
        }
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->aclAllows($ctx, $drawer, 'app:doc_drawer:drawer.edit');
    }

    public function canReview(AuthContextDTO $ctx, string $drawerId): bool
    {
        if ($ctx->tenantCan('app:doc_drawer:drawer.review') || $ctx->tenantCan('app:doc_drawer:drawer.publish') || $ctx->tenantCan('app:doc_drawer:drawer.manage')
            || $ctx->allowsScoped('app:doc_drawer:drawer.review', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('app:doc_drawer:drawer.publish', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('app:doc_drawer:drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])) {
            return true;
        }
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->aclAllows($ctx, $drawer, 'app:doc_drawer:drawer.review');
    }

    public function canPublish(AuthContextDTO $ctx, string $drawerId): bool
    {
        if ($ctx->tenantCan('app:doc_drawer:drawer.publish') || $ctx->tenantCan('app:doc_drawer:drawer.manage')
            || $ctx->allowsScoped('app:doc_drawer:drawer.publish', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('app:doc_drawer:drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])) {
            return true;
        }
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->aclAllows($ctx, $drawer, 'app:doc_drawer:drawer.publish');
    }

    public function canViewRestricted(AuthContextDTO $ctx, string $drawerId): bool
    {
        if ($ctx->tenantCan('app:doc_drawer:drawer.view') || $ctx->tenantCan('app:doc_drawer:drawer.manage')
            || $ctx->allowsScoped('app:doc_drawer:drawer.view', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('app:doc_drawer:drawer.edit', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('app:doc_drawer:drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])) {
            return true;
        }
        $drawer = $this->drawer($ctx, $drawerId);
        return $drawer !== null && $this->aclAllows($ctx, $drawer, 'app:doc_drawer:drawer.view');
    }

    public function canView(AuthContextDTO $ctx, DrawerDTO $drawer): bool
    {
        if ($drawer->archived && !$this->canManage($ctx, $drawer->id)) {
            return false;
        }
        if ($drawer->visibility === 'tenant') {
            // "Public" inside a tenant means every authenticated tenant user can read.
            return true;
        }
        return $this->canViewRestricted($ctx, $drawer->id);
    }

    /**
     * Can this actor approve the given revision? Normal content: publisher or
     * admin, with self-approval only for drawer admins. Restricted content:
     * drawer admin (or higher tenant-wide admin) only; admin authors may
     * self-approve with audit.
     */
    public function canApprove(AuthContextDTO $ctx, DrawerDTO $drawer, bool $restricted, string $authorId): bool
    {
        $isAdmin = $this->canManage($ctx, $drawer->id);
        $isSelf = $ctx->user->id === $authorId;
        if ($restricted) {
            return $isAdmin;
        }
        if ($isSelf) {
            return $isAdmin;
        }
        return $isAdmin || $this->canPublish($ctx, $drawer->id);
    }

    public function requireView(AuthContextDTO $ctx, DrawerDTO $drawer): void
    {
        if (!$this->canView($ctx, $drawer)) {
            throw HttpException::forbidden('You do not have permission to view this drawer.');
        }
    }

    public function requireEdit(AuthContextDTO $ctx, DrawerDTO $drawer): void
    {
        if (!$this->canView($ctx, $drawer) || !$this->canEdit($ctx, $drawer->id)) {
            throw HttpException::forbidden('You do not have permission to edit this drawer.');
        }
    }

    public function requireManage(AuthContextDTO $ctx, DrawerDTO $drawer): void
    {
        if (!$this->canManage($ctx, $drawer->id)) {
            throw HttpException::forbidden('You do not have permission to manage this drawer.');
        }
    }

    public function requireManageAny(AuthContextDTO $ctx): void
    {
        if (!$this->canManageDrawers($ctx)) {
            throw HttpException::forbidden('You do not have permission to create or manage drawers.');
        }
    }

    private function drawer(AuthContextDTO $ctx, string $drawerId): ?DrawerDTO
    {
        return $this->drawers?->findDrawer($ctx->tenant->id, $drawerId);
    }

    private function aclAllows(AuthContextDTO $ctx, DrawerDTO $drawer, string $permission): bool
    {
        foreach ($drawer->access as $entry) {
            $role = (string) ($entry['role'] ?? '');
            $perms = self::ROLE_PERMISSIONS[$role] ?? [];
            if (!in_array($permission, $perms, true)) {
                continue;
            }
            if ($this->principalMatches($ctx, $entry)) {
                return true;
            }
        }
        return false;
    }

    /** @param array{principalType?:string,principalId?:string,role?:string} $entry */
    private function principalMatches(AuthContextDTO $ctx, array $entry): bool
    {
        $type = (string) ($entry['principalType'] ?? '');
        $id = trim((string) ($entry['principalId'] ?? ''));
        if ($id === '') {
            return false;
        }
        if ($type === 'user') {
            return $ctx->user->id === $id;
        }
        if ($type === 'group') {
            return in_array($id, $ctx->user->groupIds, true);
        }
        if ($type === 'directory_group') {
            return $this->directoryGroupMatches($id, $ctx->user->directoryGroups);
        }
        return false;
    }

    /** @param string[] $userGroups */
    private function directoryGroupMatches(string $mappingGroup, array $userGroups): bool
    {
        $wantedFull = mb_strtolower(trim($mappingGroup));
        $wantedCn = $this->groupCommonName($mappingGroup);
        foreach ($userGroups as $group) {
            $candidate = mb_strtolower(trim((string) $group));
            if ($candidate === '' || $wantedFull === '') {
                continue;
            }
            if ($candidate === $wantedFull) {
                return true;
            }
            $candidateCn = $this->groupCommonName((string) $group);
            if ($wantedCn !== '' && ($candidateCn === $wantedCn || $candidate === $wantedCn || $wantedFull === $candidateCn)) {
                return true;
            }
        }
        return false;
    }

    private function groupCommonName(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\s*cn\s*=\s*([^,]+)/i', $value, $m) === 1) {
            return mb_strtolower(trim(stripslashes(trim($m[1]))));
        }
        return mb_strtolower($value);
    }
}
