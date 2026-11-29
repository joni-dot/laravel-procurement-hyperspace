<?php

use App\Http\Controllers\Settings\ConfirmEmailChangeController;
use App\Http\Controllers\Settings\NotificationSettingsController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\UpdateTableColumnsController;
use App\Tables\ColumnSettings;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:6,1,profile')
        ->name('profile.update');
    Route::get('settings/profile/email', ConfirmEmailChangeController::class)
        ->middleware(['signed:relative', 'throttle:6,1,profile'])
        ->name('profile.email.confirm');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1,password-update')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/Appearance')->name('appearance.edit');

    Route::get('settings/notifications', [NotificationSettingsController::class, 'edit'])->name('notification-settings.edit');
    Route::put('settings/notifications', [NotificationSettingsController::class, 'update'])->name('notification-settings.update');

    Route::put('settings/tables/{tableKey}', UpdateTableColumnsController::class)
        ->where('tableKey', ColumnSettings::TABLE_KEY_PATTERN)
        ->middleware('throttle:60,1,table-columns')
        ->name('table-columns.update');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
