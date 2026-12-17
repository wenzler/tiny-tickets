<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DrawerDTO;
use TinyTickets\Dto\RoleAssignmentDTO;

/** Doc Drawer role checks: tenant-public read, drawer-scoped edit/manage roles. */
final class DrawerAccessService
{
    public function canManageDrawers(AuthContextDTO $ctx): bool
    {
        return $ctx->tenantCan('drawer.manage');
    }

    public function canManage(AuthContextDTO $ctx, string $drawerId): bool
    {
        return $ctx->tenantCan('drawer.manage') || $ctx->allowsScoped('drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId]);
    }

    public function canEdit(AuthContextDTO $ctx, string $drawerId): bool
    {
        return $ctx->tenantCan('drawer.edit') || $ctx->tenantCan('drawer.manage')
            || $ctx->allowsScoped('drawer.edit', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId]);
    }

    public function canViewRestricted(AuthContextDTO $ctx, string $drawerId): bool
    {
        return $ctx->tenantCan('drawer.view') || $ctx->tenantCan('drawer.manage')
            || $ctx->allowsScoped('drawer.view', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('drawer.edit', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId])
            || $ctx->allowsScoped('drawer.manage', RoleAssignmentDTO::SCOPE_DRAWER, [$drawerId]);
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
}
