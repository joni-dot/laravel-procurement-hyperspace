<?php

namespace App\Modules\Ppr\Forms;

use App\Modules\Ppr\Models\Package;

/**
 * The values the package edit form saves, for the check that refuses a save from an outdated form
 * (App\Forms\FormVersion). Names of people are left out: a renamed owner changes nothing the form saves.
 */
final class PackageEditForm
{
    private const array FIELDS = [
        'title', 'category_id', 'status', 'purchase_type', 'owner_id', 'buyer_id', 'quantity', 'unit', 'description', 'notes',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function values(Package $package): array
    {
        return $package->only(self::FIELDS);
    }

    public static function outdatedMessage(): string
    {
        return __('This package has changed since this form was opened. Reload the page to see the latest version, then make your changes again.');
    }
}
