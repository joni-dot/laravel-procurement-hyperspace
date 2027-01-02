<?php

namespace App\Modules\Sourcing\Http\Requests\Api\V1;

use App\Modules\Ppr\Http\Requests\Api\V1\PackageWriteRequest;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Http\Resources\Api\V1\PackageSupplierResource;
use App\Modules\Sourcing\Models\PackageSupplier;
use Illuminate\Validation\Rule;
use LogicException;

/**
 * Where a supplier on a package stands now, sent by another system. The entry is looked up in the project before the
 * field is checked, and without its note. Whether the supplier may be chosen is checked while saving
 * (SaveSupplierOnOpenPackage).
 */
class ChangePackageSupplierRequest extends PackageWriteRequest
{
    private ?PackageSupplier $candidate = null;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['status' => ['filled', Rule::enum(QuoteStatus::class)]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['status' => __('Choose a quote status from the list.')];
    }

    /** The entry, with its package loaded. */
    public function candidate(): PackageSupplier
    {
        return $this->candidate ?? throw new LogicException('The entry is looked up before the fields are checked.');
    }

    public function status(): ?QuoteStatus
    {
        return $this->enum('status', QuoteStatus::class);
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->candidate = PackageSupplier::query()
            ->select(PackageSupplierResource::COLUMNS)
            ->with('package:id,project_id')
            ->whereIn('package_id', $this->project()->packages()->select('id'))
            ->findOrFail((int) $this->route('packageSupplier'));
    }

    protected function writableFields(): array
    {
        return ['status'];
    }
}
