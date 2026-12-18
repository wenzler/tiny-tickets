<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\RoleAssignmentDTO;

/**
 * Project-scoped permission checks layered on top of the shared scoped role
 * assignments. Tenant-wide project roles (e.g. tenant administrator) apply to
 * every project; project roles assigned with scopeType=project apply only to
 * that project.
 */
final class ProjectAccessService
{
    public function __construct(private readonly ?ProjectRepositoryInterface $projects = null)
    {
    }

    public function can(AuthContextDTO $ctx, string $permission, ?string $projectId = null): bool
    {
        if (!$ctx->tokenAllows($permission) || !$ctx->can($permission)) {
            return false;
        }
        if ($ctx->tenantCan($permission)) {
            return true;
        }
        return $projectId !== null && $ctx->allowsScoped($permission, RoleAssignmentDTO::SCOPE_PROJECT, [$projectId]);
    }

    public function canView(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.view', $projectId);
    }

    public function canWork(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.work', $projectId) || $this->can($ctx, 'app:scope_crepe:projects.manage', $projectId);
    }

    public function canCeremony(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.ceremonies', $projectId) || $this->can($ctx, 'app:scope_crepe:projects.manage', $projectId);
    }

    public function canManage(AuthContextDTO $ctx, ?string $projectId = null): bool
    {
        return $this->can($ctx, 'app:scope_crepe:projects.manage', $projectId);
    }

    /** True when the actor can create a new project (tenant-wide manage capability). */
    public function canCreate(AuthContextDTO $ctx): bool
    {
        return $ctx->tenantCan('app:scope_crepe:projects.manage');
    }

    public function requireView(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canView($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to view this project.');
        }
    }

    public function requireViewAny(AuthContextDTO $ctx): void
    {
        if (!$this->canViewAny($ctx)) {
            throw HttpException::forbidden('You do not have permission to view projects.');
        }
    }

    public function requireWork(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canWork($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to update project work.');
        }
    }

    public function requireCeremony(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canCeremony($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to run project ceremonies.');
        }
    }

    public function requireManage(AuthContextDTO $ctx, ?string $projectId = null): void
    {
        if (!$this->canManage($ctx, $projectId)) {
            throw HttpException::forbidden('You do not have permission to manage this project.');
        }
    }

    public function canViewAny(AuthContextDTO $ctx): bool
    {
        if (!$ctx->tokenAllows('app:scope_crepe:projects.view')) {
            return false;
        }
        if ($ctx->tenantCan('app:scope_crepe:projects.view')) {
            return true;
        }
        return $this->accessibleProjectIds($ctx, 'app:scope_crepe:projects.view') !== [];
    }

    /**
     * Project ids the actor can access for a permission, or null when the
     * permission is tenant-wide (all projects).
     *
     * @return string[]|null
     */
    public function accessibleProjectIds(AuthContextDTO $ctx, string $permission): ?array
    {
        if (!$ctx->tokenAllows($permission) || !$ctx->can($permission)) {
            return [];
        }
        if ($ctx->tenantCan($permission)) {
            return null;
        }
        $ids = [];
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType !== RoleAssignmentDTO::SCOPE_PROJECT || $assignment->scopeId === null) {
                continue;
            }
            if ($ctx->roleAllows($assignment->role, $permission) && !in_array($assignment->scopeId, $ids, true)) {
                $ids[] = $assignment->scopeId;
            }
        }
        return $ids;
    }

    /** True when the actor is listed as project lead/member or has a project-scoped role for the project. */
    public function isMember(AuthContextDTO $ctx, ProjectDTO $project): bool
    {
        if ($ctx->user->id === $project->leadId || in_array($ctx->user->id, $project->memberIds, true)) {
            return true;
        }
        foreach ($ctx->user->assignments as $assignment) {
            if ($assignment->scopeType === RoleAssignmentDTO::SCOPE_PROJECT && $assignment->scopeId === $project->id) {
                return true;
            }
        }
        return false;
    }
}
