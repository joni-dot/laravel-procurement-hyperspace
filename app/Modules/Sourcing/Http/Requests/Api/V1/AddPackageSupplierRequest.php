<?php

namespace App\Modules\Sourcing\Http\Requests\Api\V1;

use App\Modules\Ppr\Http\Requests\Api\V1\PackageWriteRequest;
use App\Modules\Ppr\Models\Package;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Sourcing\Models\PackageSupplier;
use App\Rules\NotBoolean;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LogicException;

/**
 * A supplier another system adds to a package of the project. Whether it may be added is checked while saving
 * (SaveSupplierOnOpenPackage). The note is for people.
 */
class AddPackageSupplierRequest extends PackageWriteRequest
{
    private ?PackageSupplier $candidate = null;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'package_id' => ['bail', 'required', new NotBoolean, 'integer', 'min:1'],
            'supplier_id' => ['bail', 'required', new NotBoolean, 'integer', 'min:1'],
            'status' => ['filled', Rule::enum(QuoteStatus::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status' => __('Choose a quote status from the list.'),
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [...parent::after(), $this->findPackage(...)];
    }

    /** The new entry, with its package loaded; not saved yet. */
    public function candidate(): PackageSupplier
    {
        return $this->candidate ?? throw new LogicException('The package is found while the fields are checked.');
    }

    public function status(): QuoteStatus
    {
        return $this->enum('status', QuoteStatus::class) ?? QuoteStatus::Asked;
    }

    protected function writableFields(): array
    {
        return ['package_id', 'supplier_id', 'status'];
    }

    private function findPackage(Validator $validator): void
    {
        if ($validator->errors()->hasAny(['package_id', 'supplier_id'])) {
            return;
        }

        /** @var Package|null $package */
        $package = $this->project()->packages()->find($this->integer('package_id'), ['id', 'project_id']);

        if ($package === null) {
            $validator->errors()->add('package_id', __('This package is not part of the project.'));

            return;
        }

        $this->candidate = (new PackageSupplier)
            ->forceFill(['package_id' => $package->id, 'supplier_id' => $this->integer('supplier_id')])
            ->setRelation('package', $package);
    }
}
