<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Concerns\AcceptsDecimalComma;
use App\Concerns\AcceptsWholeNumbers;
use App\Concerns\DateValidationRules;
use App\Concerns\ShortensLongLists;
use App\Forms\FormVersion;
use App\Forms\ReportsOutdatedFormFirst;
use App\Modules\Srm\Concerns\ReminderDayMessages;
use App\Modules\Srm\Enums\ContractStatus;
use App\Modules\Srm\Enums\ContractValuePeriod;
use App\Modules\Srm\Enums\Currency;
use App\Modules\Srm\Forms\ContractEditForm;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\SupplierEditForm;
use App\Rules\ActiveBuyerOrAdmin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ContractRequest extends FormRequest
{
    use AcceptsDecimalComma;
    use AcceptsWholeNumbers;
    use DateValidationRules;
    use ReminderDayMessages;
    use ReportsOutdatedFormFirst;
    use ShortensLongLists;

    public const int MAX_REMINDERS = 5;

    /**
     * The edit route lets people who may edit suppliers through (SupplierPolicy::useEditForm), so a form of a
     * contract whose supplier was archived after it was opened is told so before any field error, like the
     * supplier form. A new contract's route already refuses archived suppliers.
     */
    public function authorize(): bool
    {
        $supplier = $this->route('supplier');

        if (! $this->route('contract') instanceof Contract || ! $supplier instanceof Supplier) {
            return true;
        }

        SupplierEditForm::ensureNotArchived($supplier);

        return $this->user()?->can('update', $supplier) === true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $contract = $this->route('contract');

        $rules = [
            'title' => ['required', 'string', 'max:255'],
            'contract_number' => ['nullable', 'string', 'max:50', Rule::unique(Contract::class)->ignore($contract instanceof Contract ? $contract->id : null)],
            'contract_type_id' => ['required', 'integer', Rule::exists(ContractType::class, 'id')],
            'status' => ['required', Rule::enum(ContractStatus::class)],
            'owner_user_id' => [
                'nullable', 'integer',
                new ActiveBuyerOrAdmin,
            ],
            'starts_on' => ['nullable', ...$this->dateRules()],
            'ends_on' => ['nullable', ...$this->dateRules(), 'after_or_equal:starts_on', 'required_if_accepted:auto_renews'],
            'auto_renews' => ['boolean'],
            'renewal_term_months' => ['nullable', 'integer', 'between:1,120', 'required_if_accepted:auto_renews'],
            'notice_period_days' => ['nullable', 'integer', 'between:0,730'],
            'value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'currency_code' => ['nullable', Rule::enum(Currency::class), 'required_with:value'],
            'value_period' => ['nullable', Rule::enum(ContractValuePeriod::class), 'required_with:value'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'reminder_days' => ['array', 'max:'.self::MAX_REMINDERS],
            'reminder_days.*' => ['integer', 'between:1,365', 'distinct'],
        ];

        if ($contract instanceof Contract) {
            $rules[FormVersion::FIELD] = FormVersion::RULES;
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'contract_type_id' => __('type'),
            'owner_user_id' => __('contract owner'),
            'starts_on' => __('start date'),
            'ends_on' => __('end date'),
            'renewal_term_months' => __('renews for (months)'),
            'notice_period_days' => __('notice period (days)'),
            'value' => __('amount'),
            'currency_code' => __('currency'),
            'value_period' => __('period'),
            ...$this->reminderDayAttributes(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ends_on.required_if_accepted' => __('A contract that renews automatically needs an end date.'),
            'renewal_term_months.required_if_accepted' => __('Type how many months the contract renews for.'),
            ...$this->wholeNumberMessages('renewal_term_months', __('Renews for (months)'), 1, 120),
            ...$this->wholeNumberMessages('notice_period_days', __('Notice period (days)'), 0, 730),
            'owner_user_id.active_buyer_or_admin' => __('Choose a contract owner from the list.'),
            ...$this->reminderDayMessages(self::MAX_REMINDERS),
            ...$this->decimalCommaMessages(2, 'value'),
            ...FormVersion::messages(ContractEditForm::outdatedMessage()),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->shortenLongLists(['reminder_days' => self::MAX_REMINDERS]);
        $this->keepDatesText('starts_on', 'ends_on');
        $this->acceptDecimalComma('value');
        $this->acceptWholeNumbers('renewal_term_months', 'notice_period_days', 'reminder_days.*');

        $autoRenews = $this->boolean('auto_renews');

        $this->merge([
            'auto_renews' => $autoRenews,
            'renewal_term_months' => $autoRenews ? $this->input('renewal_term_months') : null,
            'notice_period_days' => $autoRenews ? $this->input('notice_period_days') : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function contractAttributes(): array
    {
        return $this->safe()->except(['reminder_days', FormVersion::FIELD]);
    }

    /**
     * @return list<int>
     */
    public function reminderDays(): array
    {
        return array_values(array_map(intval(...), $this->validated('reminder_days', [])));
    }

    /**
     * The version of the edit form this save comes from (App\Forms\FormVersion).
     */
    public function formVersion(): string
    {
        return $this->string(FormVersion::FIELD)->value();
    }

    protected function currentFormValues(): ?array
    {
        $contract = $this->route('contract');

        return $contract instanceof Contract ? ContractEditForm::values($contract) : null;
    }

    protected function outdatedFormMessage(): string
    {
        return ContractEditForm::outdatedMessage();
    }
}
