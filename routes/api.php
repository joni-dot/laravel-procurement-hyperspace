<?php

use App\Http\Middleware\Api\GuardTokenEndpoint;
use App\Http\Middleware\Api\LogTokenRequestsOverLimit;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Controllers\AccessTokenController;

Route::name('api.')->group(function () {
    // The only way in: a system trades its client id and secret for a short-lived access token.
    Route::post('oauth/token', [AccessTokenController::class, 'issueToken'])
        ->middleware([LogTokenRequestsOverLimit::class, 'throttle:30,1,api-token', GuardTokenEndpoint::class])
        ->name('oauth.token');
});
