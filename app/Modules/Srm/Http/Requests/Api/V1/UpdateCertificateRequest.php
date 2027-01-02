<?php

namespace App\Modules\Srm\Http\Requests\Api\V1;

use App\Concerns\DateValidationRules;
use App\Http\Requests\Api\JsonWriteRequest;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Suppliers\CertificateFields;

/**
 * The fields of a certificate another system changes, never its supplier. Only what was sent is checked, and a date
 * sent back as it is stored is no change, so an older one that today's rules refuse is accepted. SaveCertificate
 * compares a date sent alone with the other one as it is stored.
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
        $rules = array_map(fn (array $rules) => ['sometimes', ...$rules], CertificateFields::apiRules());

        foreach (['issued_on', 'expires_on'] as $date) {
            if ($this->wasSent($date) && $this->isStoredDate($date)) {
                $rules[$date] = ['sometimes'];
            }
        }

        return $rules;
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
        return CertificateFields::from($this->validated());
    }

    private function isStoredDate(string $field): bool
    {
        $certificate = $this->route('certificate');
        $sent = $this->body()[$field];

        return $sent !== null && $certificate instanceof Certificate && $certificate->getAttribute($field)?->toDateString() === $sent;
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->keepDatesText('issued_on', 'expires_on');
    }
}
