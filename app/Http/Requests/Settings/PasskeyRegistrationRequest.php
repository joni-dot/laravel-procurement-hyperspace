<?php

namespace App\Http\Requests\Settings;

use Laravel\Passkeys\Http\Requests\PasskeyRegistrationRequest as PackagePasskeyRegistrationRequest;

/**
 * The passkeys package's form for adding a passkey, with its name field called what the page calls it
 * ("Passkey name"), so a message never reads "The name field…".
 */
class PasskeyRegistrationRequest extends PackagePasskeyRegistrationRequest
{
    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => __('passkey name'),
        ];
    }
}
