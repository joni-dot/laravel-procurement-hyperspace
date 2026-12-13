<?php

namespace App\Actions\Fortify;

use App\Http\Responses\WrongTwoFactorCode;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication as FortifyConfirmTwoFactorAuthentication;

/**
 * Fortify's check of the first code when two-factor sign-in is turned on, with the app's own message for a
 * wrong code instead of Fortify's "The provided two factor authentication code was invalid.".
 */
class ConfirmTwoFactorAuthentication extends FortifyConfirmTwoFactorAuthentication
{
    /**
     * @param  mixed  $user
     * @param  string  $code
     *
     * @throws ValidationException
     */
    public function __invoke($user, $code): void
    {
        try {
            parent::__invoke($user, $code);
        } catch (ValidationException $wrongCode) {
            throw ValidationException::withMessages(['code' => [WrongTwoFactorCode::message()]])
                ->errorBag($wrongCode->errorBag);
        }
    }
}
