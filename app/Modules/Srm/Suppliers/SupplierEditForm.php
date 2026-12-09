<?php

namespace App\Modules\Srm\Suppliers;

use App\Modules\Srm\Models\Supplier;

/**
 * What the supplier edit form shows, read the same way for the page and for the check that refuses a save from
 * an outdated form (App\Forms\FormVersion).
 */
final class SupplierEditForm
{
    private const array FIELDS = [
        'name', 'supplier_number', 'status', 'responsible_user_id', 'country_code', 'business_id', 'vat_number',
        'street_address', 'postal_code', 'city', 'website', 'email', 'phone',
        'payment_terms', 'currency_code', 'delivery_term', 'delivery_place', 'notes',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function values(Supplier $supplier): array
    {
        return [
            ...$supplier->only(self::FIELDS),
            'category_ids' => $supplier->categories()->orderBy('categories.id')->pluck('categories.id')->all(),
        ];
    }

    public static function outdatedMessage(): string
    {
        return __('This supplier has changed since this form was opened. Reload the page to see the latest version, then make your changes again.');
    }
}
