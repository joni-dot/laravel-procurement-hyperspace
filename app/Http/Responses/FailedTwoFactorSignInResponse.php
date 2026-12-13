<?php

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify's own answer to a wrong two-factor code ("The provided two factor authentication code was invalid.")
 * reads like a programmer's message. Same answer, plain words that say what to do.
 */
class FailedTwoFactorSignInResponse implements FailedTwoFactorLoginResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        [$key, $message] = $request->filled('recovery_code')
            ? ['recovery_code', __('That recovery code didn’t work. Check it, or use another one: each works only once.')]
            : ['code', WrongTwoFactorCode::message()];

        if ($request->wantsJson()) {
            throw ValidationException::withMessages([$key => [$message]]);
        }

        return redirect()->route('two-factor.login')->withErrors([$key => $message]);
    }
}
