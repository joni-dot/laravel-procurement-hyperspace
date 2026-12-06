<?php

namespace App\Modules\Srm\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Modules\Srm\Audit\SupplierSettingsAuditKind;
use App\Modules\Srm\Enums\SettingKey;
use App\Modules\Srm\Http\Requests\Admin\SettingsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('srm/admin/Settings', [
            'reminderEmail' => Setting::get(SettingKey::ReminderEmail),
        ]);
    }

    /**
     * Settings are shared rows of Core's table, so the change is recorded here, as the module's settings. The
     * address may be a person's, so the log says only that it changed.
     */
    public function update(SettingsRequest $request, AuditLog $auditLog): RedirectResponse
    {
        $reminderEmail = $request->validated('reminder_email');

        DB::transaction(function () use ($reminderEmail, $auditLog) {
            if (Setting::get(SettingKey::ReminderEmail) !== $reminderEmail) {
                $auditLog->record(SupplierSettingsAuditKind::settings(), 'updated', null, ['reminder_email' => null]);
            }

            Setting::put(SettingKey::ReminderEmail, $reminderEmail);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return back();
    }
}
