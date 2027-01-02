<?php

use App\Http\CheckRouteIds;
use App\Http\Middleware\Api\AuthenticateApiClient;
use App\Http\Middleware\Api\LogApiRequest;
use App\Http\Middleware\Api\RequireApiScope;
use App\Modules\Ppr\Api\ProjectApiAccess;
use App\Modules\Ppr\Http\Controllers\Api\V1\ChangePackageMilestonesController;
use App\Modules\Ppr\Http\Controllers\Api\V1\ChangePackagesController;
use App\Modules\Ppr\Http\Controllers\Api\V1\PackageController;
use App\Modules\Ppr\Http\Controllers\Api\V1\ProjectController;
use Illuminate\Support\Facades\Route;

// The controllers look projects and packages up themselves, only among the client's picked projects, so the
// ids are plain numbers here: no route model binding.
Route::name('api.')->group(function () {
    Route::prefix('v1')
        ->name('v1.')
        ->middleware([LogApiRequest::class, AuthenticateApiClient::class, 'throttle:api', 'cache.headers:no_store;private', RequireApiScope::for(ProjectApiAccess::SCOPE)])
        ->where(['project' => CheckRouteIds::ID_PATTERN, 'package' => CheckRouteIds::ID_PATTERN])
        ->group(function () {
            Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
            Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
            Route::middleware('throttle:api-packages')->group(function () {
                Route::get('projects/{project}/packages', [PackageController::class, 'index'])->name('projects.packages.index');
                Route::get('projects/{project}/packages/{package}', [PackageController::class, 'show'])->name('projects.packages.show');

                // Writing needs reading too: the answer is the package as GET shows it.
                Route::middleware(RequireApiScope::for(ProjectApiAccess::WRITE_SCOPE))->group(function () {
                    Route::post('projects/{project}/packages', [PackageController::class, 'store'])->name('projects.packages.store');
                    Route::patch('projects/{project}/packages', ChangePackagesController::class)->name('projects.packages.update-many');
                    Route::patch('projects/{project}/packages/{package}', [PackageController::class, 'update'])->name('projects.packages.update');
                    Route::patch('projects/{project}/packages/{package}/milestones', ChangePackageMilestonesController::class)->name('projects.packages.milestones.update');
                });
            });
        });
});
