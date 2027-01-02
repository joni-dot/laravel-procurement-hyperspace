<?php

use App\Http\CheckRouteIds;
use App\Http\Middleware\Api\AuthenticateApiClient;
use App\Http\Middleware\Api\LogApiRequest;
use App\Http\Middleware\Api\RequireApiScope;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Sourcing\Http\Controllers\Api\V1\PackageSupplierController;
use App\Modules\Srm\Api\SrmApiScopes;
use Illuminate\Support\Facades\Route;

// The suppliers on a project's packages join both modules' data, so a client needs both scopes: the project
// picked for it, and "Read suppliers" for the suppliers named. The controllers look projects up themselves,
// only among the client's picked projects, so the ids are plain numbers here: no route model binding.
Route::name('api.')->group(function () {
    Route::prefix('v1')
        ->name('v1.')
        ->middleware([
            LogApiRequest::class, AuthenticateApiClient::class, 'throttle:api', 'cache.headers:no_store;private',
            RequireApiScope::for(ProjectApiAccess::SCOPE), RequireApiScope::for(SrmApiScopes::SUPPLIERS_READ),
        ])
        ->where(['project' => CheckRouteIds::ID_PATTERN, 'packageSupplier' => CheckRouteIds::ID_PATTERN])
        ->group(function () {
            Route::get('projects/{project}/package-suppliers', [PackageSupplierController::class, 'index'])
                ->name('projects.package-suppliers.index');

            // Changing a project needs "Write projects" too; the answer is the entry as GET shows it.
            Route::middleware(RequireApiScope::for(ProjectApiAccess::WRITE_SCOPE))->group(function () {
                Route::post('projects/{project}/package-suppliers', [PackageSupplierController::class, 'store'])
                    ->name('projects.package-suppliers.store');
                Route::patch('projects/{project}/package-suppliers/{packageSupplier}', [PackageSupplierController::class, 'update'])
                    ->name('projects.package-suppliers.update');
            });
        });
});
