<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Project;

/**
 * For a save that locks packages and then the project's milestones: waits for a change to the milestone list, the
 * members or the numbers that is going on, and keeps the next one waiting. Those lock the project first, and the
 * milestones or packages after it, so without this the two could each wait for the other. Saves that only keep the
 * project in place don't wait for each other.
 *
 * Must run inside a database transaction, before anything else in it is locked.
 */
class KeepProjectInPlace
{
    public function handle(int $projectId): void
    {
        Project::query()->whereKey($projectId)->lock('for key share')->value('id');
    }
}
