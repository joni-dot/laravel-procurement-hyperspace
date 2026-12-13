<?php

namespace App\Modules\Ppr\Http\Requests\Packages;

use App\Concerns\AcceptsDecimalComma;
use App\Forms\FormVersion;
use App\Forms\ReportsOutdatedFormFirst;
use App\Http\DecimalText;
use App\Http\SeparatorMeaning;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Enums\PurchaseType;
use App\Modules\Ppr\Forms\PackageEditForm;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class UpdatePackageRequest extends FormRequest
{
    use AcceptsDecimalComma, ReportsOutdatedFormFirst;

    private const int MAX_QUANTITY = 99_999_999_999;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $project = $this->project();

        return [
            'title' => ['required', 'string', 'max:200'],
            'category_id' => [
                Rule::requiredIf($project->number_includes_category && $this->package()->parent_id === null),
                'nullable',
                'integer',
                Rule::exists('project_categories', 'id')->where('project_id', $project->id),
            ],
            'status' => ['required', Rule::enum(PackageStatus::class)],
            'purchase_type' => ['nullable', Rule::enum(PurchaseType::class)],
            'owner_id' => $this->personRules('owner_id', ProjectRole::owningPackages()),
            'buyer_id' => $this->personRules('buyer_id', ProjectRole::buyingPackages()),
            'quantity' => ['nullable', 'numeric', $this->thousandsToldApart(), 'decimal:0,3', 'gt:0', 'max:'.self::MAX_QUANTITY],
            'quantity_meaning' => ['nullable', Rule::enum(SeparatorMeaning::class)],
            'unit' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            FormVersion::FIELD => FormVersion::RULES,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // One message for both limits, so whichever was crossed, the person sees the whole range.
        $quantityRange = __('Enter a quantity above 0, at most :max.', ['max' => number_format(self::MAX_QUANTITY)]);

        return [
            'category_id.required' => __('Choose a category. It is part of the package number.'),
            'category_id.exists' => __('This category was removed. Choose another one.'),
            'owner_id.exists' => __('Choose a project member who may own packages.'),
            'buyer_id.exists' => __('Choose a project member who is a buyer or project manager.'),
            ...$this->decimalCommaMessages(3, 'quantity'),
            'quantity.gt' => $quantityRange,
            'quantity.max' => $quantityRange,
            ...FormVersion::messages(PackageEditForm::outdatedMessage()),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'category_id' => __('category'),
            'owner_id' => __('package owner'),
            'buyer_id' => __('responsible buyer'),
            'quantity_meaning' => __('meaning of the quantity'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->acceptDecimalComma('quantity');

        $quantity = $this->input('quantity');
        $meaning = $this->chosenQuantityMeaning();

        if (is_string($quantity) && $meaning !== null) {
            $this->merge(['quantity' => $meaning->read($quantity)]);
        }
    }

    /**
     * Sent by the form's "Save as 2125" and "Save as 2,125" buttons, after a quantity was refused as ambiguous.
     */
    private function chosenQuantityMeaning(): ?SeparatorMeaning
    {
        $meaning = $this->input('quantity_meaning');

        return is_string($meaning) ? SeparatorMeaning::tryFrom($meaning) : null;
    }

    /**
     * The version of the edit form this save comes from (App\Forms\FormVersion).
     */
    public function formVersion(): string
    {
        return $this->string(FormVersion::FIELD)->value();
    }

    /**
     * Only people who may assign packages send an owner or buyer; for others the fields are left out.
     * A newly chosen person must be an active project member with a suitable role. Keeping the
     * current person is always allowed, so a package whose owner was deactivated can still be saved.
     *
     * @param  list<ProjectRole>  $roles
     * @return list<mixed>
     */
    private function personRules(string $field, array $roles): array
    {
        if (! $this->user()->can('create', [Package::class, $this->project()])) {
            return ['exclude'];
        }

        $isUnchanged = $this->input($field) !== null && (int) $this->input($field) === $this->package()->getAttribute($field);

        return ['nullable', 'integer', Rule::when(! $isUnchanged, [$this->activeMemberWithRole($roles)])];
    }

    /**
     * @param  list<ProjectRole>  $roles
     */
    private function activeMemberWithRole(array $roles): Exists
    {
        return Rule::exists('project_members', 'user_id')
            ->where('project_id', $this->project()->id)
            ->whereIn('role', array_map(fn (ProjectRole $role) => $role->value, $roles))
            ->where(fn ($member) => $member
                ->whereExists(fn ($user) => $user
                    ->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'project_members.user_id')
                    ->whereNull('users.deactivated_at'))
                ->whereExists(fn ($membership) => $membership
                    ->selectRaw('1')
                    ->from('memberships')
                    ->whereColumn('memberships.company_id', 'project_members.company_id')
                    ->whereColumn('memberships.user_id', 'project_members.user_id')
                    ->whereNotNull('memberships.joined_at')
                    ->whereNull('memberships.deactivated_at')));
    }

    /**
     * "1,000" could be one thousand or 1.000, so it is asked rather than guessed, unless the person chose what
     * they meant. The saved quantity is let through: the edit form shows 1.125 as it is, and saving the form
     * unchanged must still work. A negative one isn't asked about: either reading is refused, and gt:0 says why.
     */
    private function thousandsToldApart(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (DecimalText::couldBeThousands($value) && ! str_starts_with((string) $value, '-')
                && $this->chosenQuantityMeaning() === null && $value !== $this->package()->quantity) {
                $fail(__('Is this a thousand or a number with three decimals? Type thousands without a separator, e.g. 1000.'));
            }
        };
    }

    private function project(): Project
    {
        /** @var Project */
        return $this->route('project');
    }

    private function package(): Package
    {
        /** @var Package */
        return $this->route('package');
    }

    protected function currentFormValues(): ?array
    {
        return PackageEditForm::values($this->package());
    }

    protected function outdatedFormMessage(): string
    {
        return PackageEditForm::outdatedMessage();
    }
}
