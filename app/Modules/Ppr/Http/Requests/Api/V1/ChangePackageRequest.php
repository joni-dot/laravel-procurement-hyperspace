<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Modules\Ppr\Packages\PackageApiFields;

/**
 * The fields of a package another system changes.
 */
class ChangePackageRequest extends PackageWriteRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $package = $this->packageIfKnown();

        return $package === null
            ? PackageApiFields::rules($this->projectIfKnown(), isTopLevel: true)
            : PackageApiFields::rulesForChange($this->projectIfKnown(), $package, array_keys($this->body()));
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
