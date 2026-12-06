<?php

namespace App\Modules\Ppr\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Modules\Ppr\Audit\RiskWarningSettingsAuditKind;
use App\Modules\Ppr\Enums\SettingKey;
use App\Modules\Ppr\Http\Requests\Admin\SettingsRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('ppr/admin/RiskWarnings', [
            'riskAmberDays' => SettingKey::RiskAmberDays->savedOrDefault(),
            'riskRedDays' => SettingKey::RiskRedDays->savedOrDefault(),
        ]);
    }

    public function update(SettingsRequest $request, AuditLog $auditLog): RedirectResponse
    {
        DB::transaction(function () use ($request, $auditLog): void {
            $changes = [];

            foreach ([SettingKey::RiskAmberDays, SettingKey::RiskRedDays] as $key) {
                $old = $key->savedOrDefault();
                $new = $request->integer($key->value);
                Setting::put($key, (string) $new);

                if ($old !== $new) {
                    $changes[$key->value] = [$old, $new];
                }
            }

            if ($changes !== []) {
                $auditLog->record(RiskWarningSettingsAuditKind::riskWarnings(), 'updated', null, $changes);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return back();
    }
}
