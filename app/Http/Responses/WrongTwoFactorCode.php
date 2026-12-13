<?php

namespace App\Http\Responses;

/**
 * The one message for a wrong code from the authenticator app, when signing in and when turning two-factor
 * sign-in on.
 */
final class WrongTwoFactorCode
{
    public static function message(): string
    {
        return __('That code didn’t work. Enter the 6-digit code your authenticator app shows now.');
    }
}
