<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * LockOpenPackage for many packages of one project at once, in two queries. They are locked in the order of their
 * ids, so two requests that name the same packages in another order don't each wait for the other.
 *
 * Must run inside a database transaction, before anything but the project is locked in it.
 */
class LockOpenPackages
{
    /**
     * @param  list<int>  $packageIds  each once
     * @return Collection<int, Package> per id
     *
     * @throws ConflictHttpException when one of them is finished
     */
    public function handle(Project $project, array $packageIds): Collection
    {
        $packages = $project->packages()->orderBy('id')->lockForUpdate()->findOrFail($packageIds)->keyBy('id')->toBase();
        $belowAFinishedPackage = Package::idsBelowAFinishedPackage($packages->all());
        $finished = $packages->filter(fn (Package $package) => $package->status->isFinished() || in_array($package->id, $belowAFinishedPackage, true));

        if ($finished->isNotEmpty()) {
            throw new ConflictHttpException(__('These packages are finished: they, or a package above them, are closed or cancelled. Leave them out, or open them again in the app: :ids.', ['ids' => $finished->keys()->implode(', ')]));
        }

        return $packages;
    }
}
