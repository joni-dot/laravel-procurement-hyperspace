<?php

namespace App\Modules\Ppr\Http\Presenters;

use App\Models\User;
use App\Modules\Ppr\Models\Project;

/**
 * What every project page needs for its title, breadcrumbs and tabs.
 */
final class ProjectHeader
{
    /**
     * @return array{id: int, name: string, code: string, can: array{update: bool, manageMembers: bool, viewHistory: bool}}
     */
    public static function for(Project $project, User $user): array
    {
        return [
            'id' => $project->id,
            'name' => $project->name,
            'code' => $project->code,
            'can' => [
                'update' => $user->can('update', $project),
                'manageMembers' => $user->can('manageMembers', $project),
                'viewHistory' => $user->can('viewHistory', $project),
            ],
        ];
    }
}
