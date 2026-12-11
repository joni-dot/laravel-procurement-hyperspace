<?php

namespace App\Http\Controllers\Admin;

use App\Companies\AdminLock;
use App\Events\MembershipDeactivated;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Takes a person out of this company, or withdraws their invitation. Their account, their other
 * companies and everything they did here stay.
 */
class DeactivateMembershipController extends Controller
{
    public function __invoke(Request $request, Membership $membership, AdminLock $adminLock): RedirectResponse
    {
        $adminLock->run($request->user(), function () use ($membership): void {
            $membership->rememberWhatTheCompanyKnew();
            $membership->forceFill([
                'deactivated_at' => now(),
                'invitation_token' => null,
            ])->save();
        });

        MembershipDeactivated::dispatch($membership, $request->user());

        $message = $membership->joined_at === null
            ? __('The invitation to :name was withdrawn.', ['name' => $membership->nameForCompany()])
            : __(':name was deactivated.', ['name' => $membership->nameForCompany()]);
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
