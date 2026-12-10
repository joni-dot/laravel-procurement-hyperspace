<?php

namespace App\Modules\Srm\Suppliers;

use App\Forms\FormVersion;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Validation\ValidationException;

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

    /**
     * Archiving makes a supplier read-only, so a form opened before it is outdated too, with its own reason.
     *
     * @throws ValidationException
     */
    public static function ensureNotArchived(Supplier $supplier): void
    {
        if ($supplier->isArchived()) {
            throw ValidationException::withMessages([FormVersion::FIELD => __('This supplier was archived after this form was opened, so the changes were not saved. Reload the page to see it.')]);
        }
    }

    public static function outdatedMessage(): string
    {
        return __('This supplier has changed since this form was opened. Reload the page to see the latest version, then make your changes again.');
    }
}
