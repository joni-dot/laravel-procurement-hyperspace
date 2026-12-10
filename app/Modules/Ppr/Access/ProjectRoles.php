<?php

namespace App\Modules\Ppr\Access;

use App\Models\User;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectMember;
use Illuminate\Auth\Access\Response;

/**
 * People's roles in projects, looked up once per request, so several permission checks on one page
 * cost one query. Scoped: a fresh one for every request and queued job.
 */
final class ProjectRoles
{
    /** @var array<string, ProjectRole|null> per "user id:project id" */
    private array $roles = [];

    /**
     * The person's role in the project, or null when they are not a member.
     */
    public function of(User $user, Project $project): ?ProjectRole
    {
        $key = "{$user->id}:{$project->id}";

        if (! array_key_exists($key, $this->roles)) {
            $this->roles[$key] = ProjectMember::query()
                ->where('project_id', $project->id)
                ->where('user_id', $user->id)
                ->value('role');
        }

        return $this->roles[$key];
    }

    /**
     * Whether the person may see the project at all: company admins see every project, everyone else only
     * the projects they are a member of.
     */
    public function canSee(User $user, Project $project): bool
    {
        return $user->isAdmin() || $this->of($user, $project) !== null;
    }

    /**
     * For the policies: anything about a project the person can't see answers "not found", the same as for a
     * project that doesn't exist, so nobody learns which projects there are. Null lets the ability decide.
     *
     * @param  array<mixed>  $arguments  the ability's arguments, which may start with a class name (create)
     */
    public function refuseOutsiders(User $user, array $arguments): ?Response
    {
        foreach ($arguments as $argument) {
            $project = match (true) {
                $argument instanceof Project => $argument,
                $argument instanceof Package => $argument->project,
                default => null,
            };

            if ($project !== null) {
                return $this->canSee($user, $project) ? null : Response::denyAsNotFound();
            }
        }

        return null;
    }
}
