<?php

namespace App\Modules\Srm\Suppliers;

use App\Concerns\DateRules;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\CertificateType;
use App\Rules\NotBoolean;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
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
     * The certificate's own fields among the checked ones. The type's id may have arrived as text ("2", "+2"), which
     * would count as another type than 2.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function from(array $validated): array
    {
        $fields = Arr::only($validated, self::KEYS);

        if (array_key_exists('certificate_type_id', $fields)) {
            $fields['certificate_type_id'] = (int) $fields['certificate_type_id'];
        }

        return $fields;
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
     * The expiry date is not before the issue date, as the certificate will have them: a change may send only one of
     * the two. Dates stored before this was checked block no other change.
     */
    public static function checkDateOrder(Certificate $certificate): void
    {
        if (! $certificate->isDirty(['issued_on', 'expires_on']) || $certificate->issued_on === null || $certificate->expires_on === null) {
            return;
        }

        if ($certificate->expires_on->isBefore($certificate->issued_on)) {
            throw ValidationException::withMessages(['expires_on' => trans('validation.after_or_equal', ['attribute' => __('expiry date'), 'date' => __('issue date')])]);
        }
    }
}
