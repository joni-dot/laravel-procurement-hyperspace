<?php

use App\Http\CheckRouteIds;
use App\Http\Middleware\Api\AuthenticateApiClient;
use App\Http\Middleware\Api\LogApiRequest;
use App\Http\Middleware\Api\RequireApiScope;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Http\Controllers\Api\V1\CertificateController;
use App\Modules\Srm\Http\Controllers\Api\V1\ContractController;
use App\Modules\Srm\Http\Controllers\Api\V1\ListCategoriesController;
use App\Modules\Srm\Http\Controllers\Api\V1\ListCertificateTypesController;
use App\Modules\Srm\Http\Controllers\Api\V1\ListContractTypesController;
use App\Modules\Srm\Http\Controllers\Api\V1\ListMissingCertificatesController;
use App\Modules\Srm\Http\Controllers\Api\V1\ListRatingCriteriaController;
use App\Modules\Srm\Http\Controllers\Api\V1\ListSpendController;
use App\Modules\Srm\Http\Controllers\Api\V1\RatingController;
use App\Modules\Srm\Http\Controllers\Api\V1\SaveSpendController;
use App\Modules\Srm\Http\Controllers\Api\V1\SupplierController;
use Illuminate\Support\Facades\Route;

Route::name('api.')->group(function () {
    Route::prefix('v1')
        ->name('v1.')
        ->middleware([LogApiRequest::class, AuthenticateApiClient::class, 'throttle:api', 'cache.headers:no_store;private'])
        ->group(function () {
            Route::get('suppliers', [SupplierController::class, 'index'])
                ->middleware(RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ))
                ->name('suppliers.index');

            Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])
                ->whereNumber('supplier')
                ->middleware(RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ))
                ->name('suppliers.show');

            // Writing needs reading too: the answer is the supplier as GET shows it.
            Route::post('suppliers', [SupplierController::class, 'store'])
                ->middleware([RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ), RequireApiScope::for(SrmApiScopes::SUPPLIERS_WRITE)])
                ->name('suppliers.store');

            Route::patch('suppliers/{supplier}', [SupplierController::class, 'update'])
                ->whereNumber('supplier')
                ->middleware([RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ), RequireApiScope::for(SrmApiScopes::SUPPLIERS_WRITE)])
                ->name('suppliers.update');

            Route::get('categories', ListCategoriesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ))
                ->name('categories.index');

            Route::get('ratings', [RatingController::class, 'index'])
                ->middleware(RequireApiScope::for(SrmApiScopes::RATINGS_READ))
                ->name('ratings.index');

            // A plain number, not a record: the controller reads only the columns it shows (never the comment or who rated).
            Route::get('ratings/{rating}', [RatingController::class, 'show'])
                ->where('rating', CheckRouteIds::ID_PATTERN)
                ->middleware(RequireApiScope::for(SrmApiScopes::RATINGS_READ))
                ->name('ratings.show');

            Route::get('rating-criteria', ListRatingCriteriaController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::RATINGS_READ))
                ->name('rating-criteria.index');

            Route::get('contracts', [ContractController::class, 'index'])
                ->middleware(RequireApiScope::for(SrmApiScopes::CONTRACTS_READ))
                ->name('contracts.index');

            // A plain number, not a record: the controller reads only the columns it shows (never the value).
            Route::get('contracts/{contract}', [ContractController::class, 'show'])
                ->where('contract', CheckRouteIds::ID_PATTERN)
                ->middleware(RequireApiScope::for(SrmApiScopes::CONTRACTS_READ))
                ->name('contracts.show');

            Route::get('contract-types', ListContractTypesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::CONTRACTS_READ))
                ->name('contract-types.index');

            // Restricted data: in the app only buyers and admins see spend.
            Route::get('spend', ListSpendController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::SPEND_READ))
                ->name('spend.index');

            // Anything but a four-digit year is not found; the request checks that it is one the app takes.
            Route::put('suppliers/{supplier}/spend/{year}', SaveSpendController::class)
                ->whereNumber('supplier')
                ->where('year', '[0-9]{4}')
                ->middleware([RequireApiScope::for(SrmApiScopes::SPEND_READ), RequireApiScope::for(SrmApiScopes::SPEND_WRITE)])
                ->name('suppliers.spend.update');

            Route::get('certificates', [CertificateController::class, 'index'])
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('certificates.index');

            Route::get('certificates/{certificate}', [CertificateController::class, 'show'])
                ->whereNumber('certificate')
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('certificates.show');

            Route::post('certificates', [CertificateController::class, 'store'])
                ->middleware([RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ), RequireApiScope::for(SrmApiScopes::CERTIFICATES_WRITE)])
                ->name('certificates.store');

            Route::patch('certificates/{certificate}', [CertificateController::class, 'update'])
                ->whereNumber('certificate')
                ->middleware([RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ), RequireApiScope::for(SrmApiScopes::CERTIFICATES_WRITE)])
                ->name('certificates.update');

            Route::get('certificate-types', ListCertificateTypesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('certificate-types.index');

            Route::get('missing-certificates', ListMissingCertificatesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('missing-certificates.index');
        });
});
