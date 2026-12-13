<?php

namespace App\Http\Requests\Admin;

use App\Api\ApiScopeRecords;
use App\Api\ApiScopes;
use App\Concerns\ShortensLongLists;
use App\Rules\ActiveBuyerOrAdmin;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApiClientRequest extends FormRequest
{
    use ShortensLongLists;

    /** The most records an admin may pick for one scope; each pick is looked up while checking the form. */
    public const int MAX_RECORDS = 1000;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['required', 'array', 'min:1', 'max:'.count($this->registeredScopes()), $this->requiredScopesAreTicked(...)],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in($this->registeredScopes())],
            'responsible_user_id' => [
                'required', 'integer',
                new ActiveBuyerOrAdmin,
            ],
            'records' => ['nullable', 'array'],
            ...$this->recordRules(),
        ];
    }

    /**
     * A scope that needs others (ApiScope::$requires), such as changing suppliers needs reading them, is refused
     * without them, whether it is ticked now or the scope it needs is unticked later.
     *
     * @param  Closure(string): mixed  $fail
     */
    private function requiredScopesAreTicked(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        $registered = app(ApiScopes::class);
        $ticked = array_filter($value, is_string(...));

        foreach (array_filter(array_map($registered->find(...), $ticked)) as $scope) {
            foreach (array_diff($scope->requires, $ticked) as $missing) {
                $fail(__(':scope needs :required.', [
                    'scope' => $scope->label(),
                    'required' => $registered->find($missing)?->label() ?? $missing,
                ]));
            }
        }
    }

    /**
     * A scope limited to picked records needs at least one pick while it is ticked. A list over the limit is
     * refused on its length alone: its items are never looked up.
     *
     * @return array<string, array<mixed>>
     */
    private function recordRules(): array
    {
        $rules = [];

        foreach ($this->registeredRecords() as $scope => $records) {
            $field = 'records.'.$records->key();
            $rules[$field] = [Rule::requiredIf($this->isTicked($scope)), 'array', 'max:'.self::MAX_RECORDS];

            if (! $this->isTooLong($field)) {
                $rules[$field.'.*'] = ['required', 'distinct', ...$records->rules()];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [
            'scopes.required' => __('Tick at least one kind of access.'),
            'scopes.min' => __('Tick at least one kind of access.'),
            'scopes.*.in' => __('Choose from the kinds of access listed.'),
        ];

        foreach ($this->registeredRecords() as $records) {
            $messages['records.'.$records->key().'.required'] = __('Pick at least one.');
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [
            'scopes' => __('access'),
            'scopes.*' => __('access'),
            'responsible_user_id' => __('responsible person'),
        ];

        foreach ($this->registeredRecords() as $records) {
            $attributes['records.'.$records->key()] = $records->label();
            $attributes['records.'.$records->key().'.*'] = $records->label();
        }

        return $attributes;
    }

    protected function prepareForValidation(): void
    {
        $this->shortenLongLists(['scopes' => count($this->registeredScopes())]);
    }

    /**
     * @return list<string>
     */
    private function registeredScopes(): array
    {
        return app(ApiScopes::class)->values();
    }

    /**
     * @return array<string, ApiScopeRecords> by scope value
     */
    private function registeredRecords(): array
    {
        return app(ApiScopes::class)->records();
    }

    private function isTicked(string $scope): bool
    {
        $scopes = $this->input('scopes');

        return is_array($scopes) && in_array($scope, $scopes, true);
    }

    private function isTooLong(string $field): bool
    {
        $list = $this->input($field);

        return is_array($list) && count($list) > self::MAX_RECORDS;
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        return array_values($this->validated('scopes'));
    }

    /**
     * The records picked for each scope limited to picked records, by their key; none for a scope that isn't
     * ticked, so picks left over from an unticked scope are never kept.
     *
     * @return array<string, list<int>>
     */
    public function records(): array
    {
        $records = [];

        foreach ($this->registeredRecords() as $scope => $scopeRecords) {
            $picked = $this->validated('records.'.$scopeRecords->key()) ?? [];
            $records[$scopeRecords->key()] = in_array($scope, $this->scopes(), true)
                ? array_values(array_map(intval(...), $picked))
                : [];
        }

        return $records;
    }
}
