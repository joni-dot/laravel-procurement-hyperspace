<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Concerns\DateValidationRules;
use App\Http\Requests\Api\JsonWriteRequest;
use App\Modules\Srm\Suppliers\CertificateFields;

/**
 * The fields of a certificate another system changes, never its supplier. Only what was sent is checked;
 * ChangeCertificate compares a date sent alone with the other one as it is stored.
 */
class UpdateCertificateRequest extends JsonWriteRequest
{
    use DateValidationRules;

    protected function writableFields(): array
    {
        return CertificateFields::KEYS;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return array_map(fn (array $rules) => ['sometimes', ...$rules], CertificateFields::apiRules());
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return CertificateFields::attributes();
    }

    /**
     * @return array<string, mixed> only the fields sent
     */
    public function certificateAttributes(): array
    {
        return $this->validated();
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->keepDatesText('issued_on', 'expires_on');
    }
}
