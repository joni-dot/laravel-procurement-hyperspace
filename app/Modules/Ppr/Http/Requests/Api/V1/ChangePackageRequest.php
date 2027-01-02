<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Modules\Ppr\Packages\PackageApiFields;
use Illuminate\Support\Arr;

/**
 * The fields of a package another system changes. Only the fields sent are checked, so an old value that a rule no
 * longer allows doesn't block other changes.
 */
class ChangePackageRequest extends PackageWriteRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $package = $this->packageIfKnown();
        $rules = PackageApiFields::rules($this->projectIfKnown(), isTopLevel: $package?->parent_id === null, package: $package);

        return $package === null ? $rules : Arr::only($rules, array_keys($this->body()));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return PackageApiFields::messages();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return PackageApiFields::attributes();
    }

    /**
     * Only the fields that were sent, checked.
     *
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        return PackageApiFields::withWholeIds($this->validated());
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->json()->replace(PackageApiFields::tidy($this->body()));
    }

    protected function writableFields(): array
    {
        return PackageApiFields::WRITABLE;
    }
}
