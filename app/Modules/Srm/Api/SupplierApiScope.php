<?php

namespace App\Modules\Srm\Api;

use App\Api\ApiScope;

/**
 * The supplier module's API scope. Contacts, notes, the responsible buyer, contracts and spend are never
 * part of it.
 */
final class SupplierApiScope
{
    public const string READ = 'suppliers:read';

    public static function read(): ApiScope
    {
        return new ApiScope(
            self::READ,
            fn () => __('Read suppliers'),
            fn () => __('Supplier details, categories, latest rating and risk level. Not contacts, notes, contracts or spend.'),
        );
    }
}
