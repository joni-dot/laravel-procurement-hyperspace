<?php

use App\Http\CheckRouteIds;
use App\Http\Middleware\Api\AuthenticateApiClient;
use App\Http\Middleware\Api\LogApiRequest;
use App\Http\Middleware\Api\RequireApiScope;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Sourcing\Http\Controllers\Api\V1\ListPackageSuppliersController;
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
        ->where(['project' => CheckRouteIds::ID_PATTERN])
        ->group(function () {
            Route::get('projects/{project}/package-suppliers', ListPackageSuppliersController::class)
                ->name('projects.package-suppliers.index');
        });
});
