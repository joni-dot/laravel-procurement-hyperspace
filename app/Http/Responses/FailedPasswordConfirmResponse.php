<?php

namespace App\Http\Responses;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordConfirmationResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fortify's own answer to a wrong password on the confirm page ("The provided password was incorrect.") in
 * plain words.
 */
class FailedPasswordConfirmResponse implements FailedPasswordConfirmationResponse
{
    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        $message = __('That isn’t your password. Try again.');

        if ($request->wantsJson()) {
            throw ValidationException::withMessages(['password' => [$message]]);
        }

        return back()->withErrors(['password' => $message]);
    }
}
