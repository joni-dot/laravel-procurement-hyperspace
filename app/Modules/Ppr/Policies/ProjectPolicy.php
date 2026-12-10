<?php

namespace App\Modules\Ppr\Policies;

use App\Models\User;
use App\Modules\Ppr\Access\ProjectRoles;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Project;
use Illuminate\Auth\Access\Response;

/**
 * Admins can do everything in every project. Everyone else gets their rights
 * from their role in the project, and can't even see projects they don't belong to.
 */
class ProjectPolicy
{
    public function __construct(private readonly ProjectRoles $projectRoles) {}

    /**
     * Someone outside the project gets "not found" for every ability, never "no access".
     */
    public function before(User $user, string $ability, mixed ...$arguments): ?Response
    {
        return $this->projectRoles->refuseOutsiders($user, $arguments);
    }

    /**
     * Everyone may open the project list; it only shows the projects they can see.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Project $project): bool
    {
        return $this->projectRoles->canSee($user, $project);
    }

    public function create(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Change the project's details, risk warnings, numbering and categories.
     */
    public function update(User $user, Project $project): bool
    {
        return $this->isAdminOrManager($user, $project);
    }

    public function manageMembers(User $user, Project $project): bool
    {
        return $this->isAdminOrManager($user, $project);
    }

    /**
     * The whole project's history (README "Audit log"). Everyone in the project sees each package's history.
     */
    public function viewHistory(User $user, Project $project): bool
    {
        return $this->isAdminOrManager($user, $project);
    }

    private function isAdminOrManager(User $user, Project $project): bool
    {
        return $user->isAdmin() || $this->projectRoles->of($user, $project) === ProjectRole::ProjectManager;
    }
}
