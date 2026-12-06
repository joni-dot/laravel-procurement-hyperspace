<?php

namespace App\Modules\Srm\Api;

use App\Api\ApiScope;

/**
 * The supplier module's API scopes. None of them gives contacts, notes, the responsible buyer, files, comments,
 * who rated or contract values.
 */
final class SrmApiScopes
{
    public const string SUPPLIERS_READ = 'suppliers:read';

    public const string SUPPLIERS_WRITE = 'suppliers:write';

    public const string RATINGS_READ = 'ratings:read';

    public const string CERTIFICATES_READ = 'certificates:read';

    public const string CONTRACTS_READ = 'contracts:read';

    public const string SPEND_READ = 'spend:read';

    /**
     * @return list<ApiScope> in the order the API clients page shows them
     */
    public static function all(): array
    {
        return [
            new ApiScope(
                self::SUPPLIERS_READ,
                fn () => __('Read suppliers'),
                fn () => __('Supplier details, categories, latest rating and risk level. Not contacts, notes, contracts or spend.'),
            ),
            new ApiScope(
                self::SUPPLIERS_WRITE,
                fn () => __('Write suppliers'),
                fn () => __('Add suppliers and change their details, address, terms and categories. Not their status, archiving, risk, responsible buyer or notes.'),
                // A client answers with the supplier it changed, and finds suppliers to change by reading them.
                requires: [self::SUPPLIERS_READ],
            ),
            new ApiScope(
                self::RATINGS_READ,
                fn () => __('Read ratings'),
                fn () => __('Every rating with its date, overall score and score per criterion, and the criteria with their weights. Not comments or who rated.'),
            ),
            new ApiScope(
                self::CERTIFICATES_READ,
                fn () => __('Read certificates'),
                fn () => __('Every supplier\'s certificates with their dates and status, and the required certificates each supplier is missing. Not the files.'),
            ),
            new ApiScope(
                self::CONTRACTS_READ,
                fn () => __('Read contracts'),
                fn () => __('Contract titles, numbers, types, status, dates, renewal and notice terms. Not values, notes, owners, files or comments.'),
                // Only buyers and admins see contract details in the app.
                restricted: true,
            ),
            new ApiScope(
                self::SPEND_READ,
                fn () => __('Read spend'),
                fn () => __('Each supplier\'s spend per year, with its currency.'),
                // Only buyers and admins see spend in the app.
                restricted: true,
            ),
        ];
    }
}
