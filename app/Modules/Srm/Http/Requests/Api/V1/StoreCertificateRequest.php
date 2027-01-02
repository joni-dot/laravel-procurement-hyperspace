<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Concerns\DateValidationRules;
use App\Http\Requests\Api\JsonWriteRequest;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\CertificateFields;
use App\Rules\NotBoolean;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * A certificate another system adds, checked as in the certificate form (CertificateFields). Files and reminders
 * stay in the app.
 */
class StoreCertificateRequest extends JsonWriteRequest
{
    use DateValidationRules;

    protected function writableFields(): array
    {
        return ['supplier_id', ...CertificateFields::KEYS];
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['bail', new NotBoolean, 'required', 'integer', Rule::exists(Supplier::class, 'id')],
            ...CertificateFields::apiRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return CertificateFields::attributes();
    }

    public function supplierId(): int
    {
        return (int) $this->validated('supplier_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function certificateAttributes(): array
    {
        return Arr::only($this->validated(), CertificateFields::KEYS);
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->keepDatesText('issued_on', 'expires_on');
    }
}
