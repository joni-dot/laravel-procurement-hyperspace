<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Package;
use Illuminate\Support\Facades\DB;

/**
 * Saves the fields another system sent for a package, over the package as it is now: fields it didn't send keep
 * what people saved meanwhile.
 */
class ChangeOpenPackage
{
    public function __construct(private readonly LockOpenPackage $lockOpenPackage) {}

    /**
     * @param  array<string, mixed>  $fields  only the fields sent, checked
     * @return bool whether anything changed
     */
    public function handle(Package $package, array $fields): bool
    {
        return DB::transaction(function () use ($package, $fields): bool {
            $current = $this->lockOpenPackage->handle($package)->fill($fields);
            $changes = $current->isDirty();
            $current->save();

            return $changes;
        });
    }
}
