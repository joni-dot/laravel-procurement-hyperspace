<?php

namespace App\Http\Middleware;

use App\Auth\SignedOutMessage;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Session\Middleware\AuthenticateSession;

/**
 * Signs out a session that signed in with an older password, as Laravel does, and says why on the sign-in page.
 * Laravel compares password hashes, which also change when an operator changes the hashing or app key settings, so
 * the message doesn't claim that the password changed.
 */
class EndSessionsWithOldPassword extends AuthenticateSession
{
    protected function logout($request): void
    {
        try {
            parent::logout($request);
        } catch (AuthenticationException $signedOut) {
            // After Laravel emptied the session, which would take the message with it.
            if (! $request->expectsJson()) {
                SignedOutMessage::show(__('You were signed out. This happens when the password of your account changes. Sign in again.'));
            }

            throw $signedOut;
        }
    }
}
