<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Http\Middleware\TrustHosts;
use Inertia\Support\SessionKey;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class SessionSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const string PASSWORD_CHANGED = 'You were signed out. This happens when the password of your account changes. Sign in again.';

    public function test_other_sessions_are_signed_out_when_the_password_changes()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->update(['password' => 'a-new-password']);

        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('inertia.clear_history', true)
            ->assertInertiaFlash('toast.type', 'warning')
            ->assertInertiaFlash('toast.message', self::PASSWORD_CHANGED);
        $this->assertGuest();
    }

    public function test_a_save_from_a_signed_out_session_is_sent_to_the_login_page_with_get()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->update(['password' => 'a-new-password']);

        $this->patch(route('profile.update'), ['name' => 'X', 'email' => $user->email], ['X-Inertia' => 'true'])
            ->assertStatus(303)
            ->assertRedirect(route('login'))
            ->assertInertiaFlash('toast.message', self::PASSWORD_CHANGED);
    }

    public function test_a_link_loaded_ahead_by_the_browser_does_not_use_up_the_reason_for_signing_out()
    {
        $user = User::factory()->create();
        $ahead = $this->loadedAhead();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $user->update(['password' => 'a-new-password']);

        // The mouse passes one link, whose page nobody sees, and the person opens another.
        $this->get(route('dashboard'), $ahead)->assertRedirect(route('login'));
        $this->get(route('login'), $ahead)->assertOk();
        $this->get(route('profile.edit'))->assertRedirect(route('login'));

        $this->assertSame(self::PASSWORD_CHANGED, $this->get(route('login'))->viewData('page')['flash']['toast']['message']);
    }

    public function test_another_message_on_a_page_loaded_ahead_is_not_kept()
    {
        $this->withSession([SessionKey::FLASH_DATA => ['toast' => ['type' => 'warning', 'message' => 'About a page nobody opened']]])
            ->get(route('login'), $this->loadedAhead())
            ->assertOk()
            ->assertInertiaFlashMissing('toast');
    }

    public function test_the_reason_for_signing_out_is_not_repeated_after_signing_in()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $user->update(['password' => 'a-new-password']);
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->get(route('login'), $this->loadedAhead())->assertOk();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'a-new-password'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlashMissing('toast');
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_expired_session_lands_on_a_login_page_that_clears_the_browser_history()
    {
        $this->get(route('dashboard'))
            ->assertRedirect(route('login'))
            ->assertSessionHas('inertia.clear_history', true)
            ->assertInertiaFlashMissing('toast');
    }

    public function test_the_session_that_changes_the_password_stays_signed_in()
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $this->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertSessionHasNoErrors();

        $this->get(route('dashboard'))->assertOk();
    }

    public function test_signing_out_clears_the_browser_history()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('logout'))
            ->assertSessionHas('inertia.clear_history', true);
    }

    public function test_pages_ask_the_browser_to_encrypt_its_history()
    {
        $user = User::factory()->create();

        $page = $this->actingAs($user)->get(route('dashboard'))->viewData('page');

        $this->assertTrue($page['encryptHistory']);
    }

    public function test_only_the_app_url_host_is_trusted()
    {
        config(['app.url' => 'https://ppr.example.com']);

        $this->assertSame(['^ppr\.example\.com$'], app(TrustHosts::class)->hosts());
    }

    /** @return array<string, string> */
    private function loadedAhead(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'Purpose' => 'prefetch'];
    }
}
