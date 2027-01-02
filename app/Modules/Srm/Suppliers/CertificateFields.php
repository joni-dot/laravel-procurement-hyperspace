<?php

namespace App\Modules\Srm\Suppliers;

use App\Concerns\DateRules;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Rules\NotBoolean;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How a certificate's own fields are checked, in the certificate form and the API. Its file and reminders are set
 * only in the form.
 */
final class CertificateFields
{
    use DateRules;

    public const array KEYS = ['certificate_type_id', 'reference', 'issued_on', 'expires_on'];

    /**
     * The days before expiry a new certificate's reminders start with. The Add certificate dialog fills in the same
     * ones (CertificateDialog.vue, checked by CertificateReminderDefaultsTest).
     */
    public const array DEFAULT_REMINDER_DAYS = [60, 14];

    /**
     * @return array<string, list<ValidationRule|string|object>>
     */
    public static function rules(): array
    {
        $dateRules = self::dateRules();

        return [
            'certificate_type_id' => ['required', 'integer', Rule::exists(CertificateType::class, 'id')],
            'reference' => ['nullable', 'string', 'max:100'],
            'issued_on' => ['nullable', ...$dateRules],
            'expires_on' => ['nullable', ...$dateRules, 'after_or_equal:issued_on'],
        ];
    }

    /**
     * The same rules for a JSON body, where an id can also be true.
     *
     * @return array<string, list<ValidationRule|string|object>>
     */
    public static function apiRules(): array
    {
        $rules = self::rules();

        return [...$rules, 'certificate_type_id' => ['bail', new NotBoolean, ...$rules['certificate_type_id']]];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'certificate_type_id' => __('type'),
            'reference' => __('certificate number'),
            'issued_on' => __('issue date'),
            'expires_on' => __('expiry date'),
        ];
    }

    /**
     * Call inside the transaction that saves: nobody can remove the type before the certificate is saved with it,
     * and one removed since the fields were checked is refused like an unknown one.
     */
    public static function keepType(int $typeId): void
    {
        if (CertificateType::query()->whereKey($typeId)->sharedLock()->value('id') === null) {
            throw ValidationException::withMessages(['certificate_type_id' => trans('validation.exists', ['attribute' => __('type')])]);
        }
    }

    /**
     * For a change that sends only one of the dates: the two are checked as the certificate will have them.
     */
    public static function checkDatesOf(Certificate $certificate): void
    {
        Validator::validate([
            'issued_on' => $certificate->issued_on?->toDateString(),
            'expires_on' => $certificate->expires_on?->toDateString(),
        ], Arr::only(self::rules(), 'expires_on'), attributes: self::attributes());
    }
}
