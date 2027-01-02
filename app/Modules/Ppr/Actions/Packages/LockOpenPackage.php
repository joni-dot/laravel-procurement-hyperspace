<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Reads a package again with its row locked, for a change another system sends, and refuses one that is finished
 * (closed or cancelled, itself or a package above it): a person finished it, so a person opens it again first.
 *
 * Must run inside a database transaction. The row stays locked until it ends, so nobody closes the package between
 * this check and the save.
 */
class LockOpenPackage
{
    /**
     * @param  string|null  $refusal  the message when the package is finished, if not about changing it
     *
     * @throws ConflictHttpException when the package is finished
     */
    public function handle(Package $package, ?string $refusal = null): Package
    {
        $locked = Package::query()->lockForUpdate()->findOrFail($package->id);

        if ($locked->status->isFinished() || $locked->isBelowAFinishedPackage()) {
            throw new ConflictHttpException($refusal ?? __('This package is finished: it, or a package above it, is closed or cancelled. Open it again in the app to make changes.'));
        }

        return $locked;
    }
}
