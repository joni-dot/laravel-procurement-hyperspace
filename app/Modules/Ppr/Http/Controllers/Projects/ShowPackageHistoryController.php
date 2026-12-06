<?php

namespace App\Modules\Ppr\Http\Controllers\Projects;

use App\Audit\AuditEntry;
use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Modules\Ppr\Http\Presenters\ProjectHeader;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The recorded changes to one package: its details, dates, risk flag and suppliers (README "Audit log"). For
 * everyone who may open the package.
 */
class ShowPackageHistoryController extends Controller
{
    public function __invoke(Request $request, Project $project, Package $package, AuditTrail $auditTrail): Response
    {
        $user = $request->user();

        return Inertia::render('ppr/projects/packages/History', [
            'project' => ProjectHeader::for($project, $user),
            'package' => ['id' => $package->id, 'number' => $package->number, 'title' => $package->title],
            'history' => $auditTrail->page(AuditEntry::query()
                ->visibleTo($user)
                ->where('audit_entries.package_id', $package->id), $request),
        ]);
    }
}
