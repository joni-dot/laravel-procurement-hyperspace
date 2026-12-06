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

            Route::get('categories', ListCategoriesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ))
                ->name('categories.index');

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

            Route::get('certificates', [CertificateController::class, 'index'])
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('certificates.index');

            Route::get('certificates/{certificate}', [CertificateController::class, 'show'])
                ->whereNumber('certificate')
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('certificates.show');

            Route::get('certificate-types', ListCertificateTypesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('certificate-types.index');

            Route::get('missing-certificates', ListMissingCertificatesController::class)
                ->middleware(RequireApiScope::for(SrmApiScopes::CERTIFICATES_READ))
                ->name('missing-certificates.index');
        });
});
