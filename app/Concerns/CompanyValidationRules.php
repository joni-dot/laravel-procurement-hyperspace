<?php

namespace App\Concerns;

use App\Models\Company;
use App\Rules\CompanySlug;
use App\Rules\FullEmailAddress;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The rules for a company and its first admin, shared by the platform pages and the
 * app:create-company command.
 */
trait CompanyValidationRules
{
    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function companyRules(?Company $company = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'slug' => ['required', 'string', new CompanySlug($company)],
        ];
    }

    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function firstAdminRules(): array
    {
        return [
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['bail', 'required', 'string', 'email', 'max:255', new FullEmailAddress],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function companyAttributes(): array
    {
        return [
            'name' => __('company name'),
            'slug' => __('address'),
            'admin_name' => __("admin's name"),
            'admin_email' => __("admin's email"),
        ];
    }
}
