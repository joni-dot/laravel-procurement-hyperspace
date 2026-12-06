<?php

namespace App\Modules\Ppr\Http\Controllers\Projects;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Modules\Ppr\Http\Presenters\ProjectHeader;
use App\Modules\Ppr\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every recorded change in the project, its packages and the suppliers on them (README "Audit log"). For project
 * managers and admins (ProjectPolicy::viewHistory); everyone in the project sees each package's own history.
 */
class ShowProjectHistoryController extends Controller
{
    public function __invoke(Request $request, Project $project, AuditTrail $auditTrail): Response
    {
        $user = $request->user();

        return Inertia::render('ppr/projects/History', [
            'project' => ProjectHeader::for($project, $user),
            'history' => $auditTrail->page(AuditEntry::query()
                ->visibleTo($user)
                ->where('audit_entries.project_id', $project->id), $request),
        ]);
    }
}
