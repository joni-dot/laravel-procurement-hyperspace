<?php

namespace App\Auth;

use Illuminate\Auth\Events\Login;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Support\RequestAttribute;
use Inertia\Support\SessionKey;

/**
 * Tells someone on the sign-in page why they were signed out.
 *
 * The browser loads pages ahead when the mouse passes a link, and such a request may be the one that ends the
 * session and takes the message along, on a page nobody may ever see. So the message is kept until a page is
 * opened for real. Its id lets the browser show it once when the page loaded ahead is opened after all
 * (flashToast.ts). Other messages are not kept: one about a page the person never opened would only confuse.
 */
final class SignedOutMessage
{
    /** What the sign-in page had to say is over once someone signs in. */
    public static function listen(): void
    {
        Event::listen(Login::class, fn () => session()->forget(SessionKey::FLASH_DATA));
    }

    public static function show(string $message): void
    {
        Inertia::flash('toast', ['type' => 'warning', 'message' => $message, 'id' => Str::random(16)]);
    }

    public static function keepIfLoadedAhead(Request $request): void
    {
        $taken = $request->attributes->get(RequestAttribute::PULLED_FLASH_DATA, []);

        if ($request->prefetch() && isset($taken['toast']['id'])) {
            Inertia::flash('toast', $taken['toast']);
        }
    }

    /** From the page that was asked for to the sign-in page. */
    public static function keepForSignInPage(Request $request): void
    {
        $waiting = Inertia::getFlashed($request);

        if (isset($waiting['toast']['id'])) {
            Inertia::flash('toast', $waiting['toast']);
        }
    }
}
