<?php

namespace Tests\Concerns;

use App\Forms\FormVersion;
use App\Modules\Ppr\Forms\PackageDatesForm;
use App\Modules\Ppr\Forms\PackageEditForm;
use App\Modules\Ppr\Models\Package;
use App\Modules\Srm\Forms\ContractEditForm;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierEditForm;

/**
 * The version an edit form would carry if it were opened now (App\Forms\FormVersion), for tests that save a form
 * without opening its page first. Spread it into the saved fields: [...$this->packageFormVersion($package), ...].
 */
trait SendsFormVersions
{
    /**
     * @return array{form_version: string}
     */
    protected function supplierFormVersion(Supplier $supplier): array
    {
        return [FormVersion::FIELD => FormVersion::of(SupplierEditForm::values($supplier->fresh() ?? $supplier))];
    }

    /**
     * @return array{form_version: string}
     */
    protected function packageFormVersion(Package $package): array
    {
        return [FormVersion::FIELD => FormVersion::of(PackageEditForm::values($package->fresh() ?? $package))];
    }

    /**
     * @return array{form_version: string}
     */
    protected function packageDatesFormVersion(Package $package): array
    {
        return [FormVersion::FIELD => FormVersion::of(PackageDatesForm::values($package))];
    }

    /**
     * @return array{form_version: string}
     */
    protected function contractFormVersion(Contract $contract): array
    {
        return [FormVersion::FIELD => FormVersion::of(ContractEditForm::values($contract->fresh() ?? $contract))];
    }
}
