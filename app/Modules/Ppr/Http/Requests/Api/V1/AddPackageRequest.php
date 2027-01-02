<?php

namespace App\Modules\Ppr\Http\Requests\Api\V1;

use App\Modules\Ppr\Packages\PackageApiFields;

/**
 * A package another system adds to a project.
 */
class AddPackageRequest extends PackageWriteRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return PackageApiFields::rulesForNew($this->projectIfKnown(), isTopLevel: ($this->body()['parent_id'] ?? null) === null);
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
        return PackageApiFields::WRITABLE_WHEN_NEW;
    }
}
