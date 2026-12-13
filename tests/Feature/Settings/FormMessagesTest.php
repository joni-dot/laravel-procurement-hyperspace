<?php

namespace Tests\Feature\Settings;

use App\Actions\Fortify\ResetUserPassword;
use App\Auth\StrongSignIn;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\AssertsPlainFormMessages;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Messages of the account settings forms name each field the way the page labels it, in plain words.
 */
class FormMessagesTest extends TestCase
{
    use AssertsPlainFormMessages, RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_profile_messages_name_the_fields()
    {
        $this->assertPlainMessage(
            $this->patch(route('profile.update'), ['name' => str_repeat('x', 256), 'email' => $this->user->email]),
            'name', 'The name field must not be longer than 255 characters.',
        );
        $this->assertPlainMessage(
            $this->patch(route('profile.update'), ['name' => 'Anna', 'email' => 'not an address', 'current_password' => 'password']),
            'email', 'The email address field must be a valid email address.',
        );
    }

    public function test_password_messages_name_the_new_password()
    {
        $this->assertPlainMessage(
            $this->put(route('user-password.update'), ['current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'other-password']),
            'password', 'The two passwords don’t match.',
        );
        $this->assertPlainMessage(
            $this->put(route('user-password.update'), ['current_password' => 'password', 'password' => '', 'password_confirmation' => '']),
            'password', 'The new password field is required.',
        );
    }

    public function test_resetting_a_password_says_when_the_two_do_not_match()
    {
        try {
            app(ResetUserPassword::class)->reset($this->user, ['password' => 'new-password', 'password_confirmation' => 'other-password']);
            $this->fail('A mismatched confirmation must be refused.');
        } catch (ValidationException $refused) {
            $this->assertSame(['password' => ['The two passwords don’t match.']], $refused->errors());
        }
    }

    public function test_notification_email_messages_say_what_to_choose()
    {
        $this->assertPlainMessage(
            $this->put(route('notification-settings.update'), ['notification_email' => 'nonsense']),
            'notification_email', 'Choose an option for notifications by email.',
        );
    }

    public function test_a_passkey_without_a_name_is_told_so_by_the_label_people_see()
    {
        $this->skipUnlessFortifyHas(Features::passkeys());

        $this->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $this->user->id]);
        $credential = ['id' => 'x', 'rawId' => 'x', 'type' => 'public-key', 'response' => ['made' => 'up']];

        $this->assertPlainMessage(
            $this->post(route('passkey.store'), ['name' => '', 'credential' => $credential]),
            'name', 'The passkey name field is required.',
        );
        $this->assertPlainMessage(
            $this->post(route('passkey.store'), ['name' => str_repeat('x', 256), 'credential' => $credential]),
            'name', 'The passkey name field must not be longer than 255 characters.',
        );
    }

    public function test_a_wrong_password_on_the_confirm_page_is_told_plainly()
    {
        $this->assertPlainMessage(
            $this->post(route('password.confirm.store'), ['password' => 'wrong-password']),
            'password', 'That isn’t your password. Try again.',
        );
    }

    public function test_a_wrong_code_when_turning_on_two_factor_sign_in_is_told_plainly()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
        $this->user->forceFill(['two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey())])->save();

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('two-factor.confirm'), ['code' => '000000'])
            ->assertSessionHasErrorsIn('confirmTwoFactorAuthentication', ['code' => 'That code didn’t work. Enter the 6-digit code your authenticator app shows now.']);
    }

    public function test_a_wrong_code_when_signing_in_is_told_plainly()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
        Auth::guard('web')->logout();
        $user = User::factory()->withTwoFactor()->create(['two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey())]);
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])->assertRedirect(route('two-factor.login'));

        $this->assertPlainMessage(
            $this->post(route('two-factor.login.store'), ['code' => '000000']),
            'code', 'That code didn’t work. Enter the 6-digit code your authenticator app shows now.',
        );
        $this->assertPlainMessage(
            $this->post(route('two-factor.login.store'), ['recovery_code' => 'not-a-code']),
            'recovery_code', 'That recovery code didn’t work. Check it, or use another one: each works only once.',
        );
    }

    public function test_a_passkey_added_a_moment_ago_says_just_now()
    {
        $this->skipUnlessFortifyHas(Features::passkeys());
        Passkey::query()->forceCreate([
            'user_id' => $this->user->id,
            'name' => 'Work laptop',
            'credential_id' => 'credential-'.$this->user->id,
            'credential' => ['made' => 'up'],
            'last_used_at' => now()->subHours(3),
        ]);

        $this->withSession(['auth.password_confirmed_at' => time(), StrongSignIn::SESSION_KEY => $this->user->id])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('passkeys.0.created_at_diff', 'just now')
                ->where('passkeys.0.last_used_at_diff', '3 hours ago'),
            );
    }
}
