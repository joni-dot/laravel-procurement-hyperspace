<?php

namespace Tests\Feature;

use App\Auth\SessionChecks;
use App\Auth\SignInVersion;
use App\Companies\CurrentCompany;
use App\Companies\NavigationCompany;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Responses\ErrorAnswers;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Inertia\Support\SessionKey;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\ReadsInertiaPages;
use Tests\Concerns\ReadsSecurityLog;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A refused or failed request gets an answer of the app, never Laravel's bare error page: a change sent from a
 * page goes back to that page with a message, and a page that can't be shown is an error page inside the app.
 * Nothing about the refused record or company is in the answer.
 */
class ErrorPagesTest extends TestCase
{
    use ReadsInertiaPages, ReadsSecurityLog, RefreshDatabase;

    private const string REFUSED_CHANGE = "This couldn't be done. It was changed or removed meanwhile, or you no longer have access. The page now shows what's there.";

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        Route::middleware('web')->get('/settings/answer-for-test/{status}', fn (string $status) => abort((int) $status));
        Route::middleware('web')->match(['POST', 'PUT', 'PATCH', 'DELETE'], '/settings/answer-for-test/{status}', fn (string $status) => abort((int) $status));
        Route::middleware('web')->post('/settings/expired-for-test', fn () => throw new TokenMismatchException('CSRF token mismatch.'));
        Route::middleware('web')->get('/settings/crash-for-test', fn () => throw new RuntimeException('Secret detail'));
    }

    public function test_a_refused_change_from_the_app_goes_back_to_its_page_with_a_message()
    {
        $this->actingAs(User::factory()->create());
        $page = url('/settings/profile');

        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            foreach ([403, 404] as $status) {
                $this->$method("/settings/answer-for-test/{$status}", [], $this->fromApp($page))
                    ->assertStatus(303)
                    ->assertRedirect($page);

                // "Not found" and "not allowed" read the same, so the answer doesn't tell whether a record exists.
                $this->assertSame(['type' => 'error', 'message' => self::REFUSED_CHANGE], session(SessionKey::FLASH_DATA)['toast']);
            }
        }
    }

    public function test_an_expired_page_and_too_many_tries_are_told_apart()
    {
        $this->actingAs(User::factory()->create());
        $page = url('/settings/profile');

        $this->post('/settings/expired-for-test', [], $this->fromApp($page))->assertStatus(303)->assertRedirect($page);
        $this->assertSame('This page expired. Please try again.', session(SessionKey::FLASH_DATA)['toast']['message']);

        $this->post('/settings/answer-for-test/429', [], $this->fromApp($page))->assertStatus(303)->assertRedirect($page);
        $this->assertSame('Too many tries. Wait a moment, then try again.', session(SessionKey::FLASH_DATA)['toast']['message']);
    }

    public function test_a_refused_change_never_goes_back_to_another_site()
    {
        $this->actingAs(User::factory()->create());

        $this->post('/settings/answer-for-test/403', [], $this->fromApp('https://elsewhere.example/page'))
            ->assertStatus(303)
            ->assertRedirect(url('/'));

        $this->post('/settings/answer-for-test/403', [], $this->fromApp(null))
            ->assertStatus(303)
            ->assertRedirect(url('/'));
    }

    public function test_a_refused_change_is_logged_as_before()
    {
        $this->captureLog();
        $viewer = User::factory()->create();

        $this->actingAs($viewer)
            ->post(route('admin.users.store'), ['name' => 'X', 'email' => 'x@example.com', 'role' => 'admin'], $this->fromApp(url('/')))
            ->assertStatus(303);

        $this->assertSame(['event' => 'authorization.denied', 'user_id' => $viewer->id, 'company_id' => $this->company->id, 'status' => 403], $this->securityLine('authorization.denied')['context']);
    }

    public function test_a_page_that_cannot_be_shown_is_an_error_page_of_the_app()
    {
        $user = User::factory()->create();

        foreach ([403, 404, 429] as $status) {
            foreach ([$this->inertiaHeaders(), []] as $headers) {
                $response = $this->actingAs($user)->get("/settings/answer-for-test/{$status}", $headers)->assertStatus($status);

                $this->assertPage($response, 'errors/Error', [
                    'status' => $status,
                    'auth.user.id' => $user->id,
                    'sourceCodeUrl' => config('app.source_code_url'),
                ]);
            }
        }
    }

    public function test_a_full_page_load_gets_the_app_page_with_the_source_code_link()
    {
        $response = $this->actingAs(User::factory()->create())->get('/settings/answer-for-test/404');

        $response->assertNotFound();
        $this->assertStringContainsString('errors\/Error', (string) $response->getContent());
        $this->assertStringContainsString(str_replace('/', '\/', config('app.source_code_url')), (string) $response->getContent());
    }

    public function test_guests_get_the_error_page_without_any_account_data()
    {
        $this->assertPage($this->get('/settings/answer-for-test/404')->assertNotFound(), 'errors/Error', [
            'status' => 404,
            'auth.user' => null,
            'companies' => [],
        ]);

        // An address no route knows runs no session at all; it still gets the app's page.
        $this->assertPage($this->get('/no/such/page/anywhere')->assertNotFound(), 'errors/Error', ['status' => 404], ['auth']);
    }

    public function test_opening_an_address_that_only_takes_form_posts_gets_the_app_page()
    {
        // People do type /logout. Like an unknown address, it gets the page signed in or not.
        foreach ([null, User::factory()->create()] as $user) {
            if ($user !== null) {
                $this->actingAs($user);
            }

            foreach (['/logout', '/settings/password', "/{$this->company->slug}/suppliers/1/archive"] as $address) {
                $response = $this->get($address)->assertStatus(405);

                $this->assertPage($response, 'errors/Error', ['status' => 405, 'sourceCodeUrl' => config('app.source_code_url')], $user === null ? ['auth.user'] : []);
                // HTTP says a 405 names the methods the address does take.
                $this->assertNotEmpty($response->headers->get('Allow'));
            }
        }

        $this->getJson('/logout')->assertStatus(405)->assertJsonMissingPath('component');
    }

    public function test_json_and_api_requests_keep_their_json_answers()
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/settings/answer-for-test/404')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->postJson('/settings/answer-for-test/403')->assertForbidden()->assertJsonMissingPath('component');
        $this->get('/api/v1/no-such-thing')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public function test_a_member_who_lost_access_sees_nothing_of_the_company()
    {
        $member = User::factory()->buyer()->create();
        $member->memberships()->update(['deactivated_at' => now()]);
        $lost = $this->company;
        app(CurrentCompany::class)->clear();

        foreach ([$this->inertiaHeaders(), []] as $headers) {
            $response = $this->actingAs($member)->get("/{$lost->slug}/suppliers", $headers);

            $this->assertPage($response->assertNotFound(), 'errors/Error', [
                'auth.user.id' => $member->id,
                'company' => null,
                'companies' => [],
                'auth.can.manageUsers' => false,
                'unreadNotificationCount' => 0,
            ]);
            $this->assertStringNotContainsString($lost->name, (string) $response->getContent());
            // Back must not show the company's pages the browser kept from before.
            $this->assertClearsHistory($response);
        }

        $this->enterCompany($lost);
    }

    public function test_a_page_refused_to_a_signed_in_person_makes_the_browser_forget_the_pages_it_kept()
    {
        $user = User::factory()->create();

        foreach ([403, 404] as $status) {
            foreach ([$this->inertiaHeaders(), []] as $headers) {
                $response = $this->actingAs($user)->get("/settings/answer-for-test/{$status}", $headers)->assertStatus($status);

                $this->assertClearsHistory($response);
            }
        }
    }

    public function test_a_refused_change_makes_the_browser_forget_the_pages_it_kept()
    {
        $this->actingAs(User::factory()->create());
        $page = url('/settings/profile');

        foreach ([403, 404] as $status) {
            $this->post("/settings/answer-for-test/{$status}", [], $this->fromApp($page))
                ->assertStatus(303)
                ->assertSessionHas(SessionKey::CLEAR_HISTORY, true);

            // The page the change goes back to carries it to the browser.
            $this->assertClearsHistory($this->get($page, $this->inertiaHeaders())->assertOk());
        }
    }

    public function test_answers_that_refuse_nobody_keep_the_pages_the_browser_kept()
    {
        $user = User::factory()->create();
        $page = url('/settings/profile');

        // A guest has no account whose pages the browser could have kept.
        $this->assertClearsHistory($this->get('/settings/answer-for-test/404', $this->inertiaHeaders())->assertNotFound(), false);

        // An expired page or too many tries: the person still has every right they had.
        $this->actingAs($user)->post('/settings/expired-for-test', [], $this->fromApp($page))->assertSessionMissing(SessionKey::CLEAR_HISTORY);
        $this->post('/settings/answer-for-test/429', [], $this->fromApp($page))->assertSessionMissing(SessionKey::CLEAR_HISTORY);
        $this->assertClearsHistory($this->get('/settings/answer-for-test/429', $this->inertiaHeaders())->assertStatus(429), false);
        $this->assertClearsHistory($this->get($page, $this->inertiaHeaders())->assertOk(), false);
    }

    public function test_a_refusal_whose_page_could_not_be_drawn_leaves_nothing_for_a_later_page()
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->app->bind(HandleInertiaRequests::class, fn () => new class(app(NavigationCompany::class)) extends HandleInertiaRequests
        {
            public function share(Request $request): array
            {
                throw new RuntimeException('The shared data failed.');
            }
        });
        $request = Request::create('/settings/answer-for-test/404', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $user);
        SessionChecks::markPassed($request);
        $plain = new Response('', 404);

        $this->assertSame($plain, app(ErrorAnswers::class)($plain, new HttpException(404), $request));

        // Otherwise the next ordinary page would clear the history although nothing refused the person.
        $this->assertFalse(session()->has(SessionKey::CLEAR_HISTORY));
    }

    public function test_a_member_who_lost_one_company_sees_their_other_company_only()
    {
        $member = User::factory()->buyer()->create();
        $other = Company::factory()->create(['name' => 'Other Company Ltd']);
        Membership::factory()->create(['company_id' => $other->id, 'user_id' => $member->id]);
        $member->memberships()->where('company_id', $this->company->id)->update(['deactivated_at' => now()]);
        $lost = $this->company;
        app(CurrentCompany::class)->clear();

        $response = $this->actingAs($member)->get("/{$lost->slug}/suppliers", $this->inertiaHeaders());

        $this->assertPage($response->assertNotFound(), 'errors/Error', [
            'company.slug' => $other->slug,
            'companies' => [['name' => $other->name, 'slug' => $other->slug, 'suspended' => false, 'is_demo' => false]],
        ]);
        $this->assertStringNotContainsString($lost->name, (string) $response->getContent());

        $this->enterCompany($lost);
    }

    public function test_a_session_that_is_signed_out_never_sees_its_account_on_an_error_page()
    {
        $deactivated = User::factory()->buyer()->create(['deactivated_at' => now()]);
        $outdated = User::factory()->buyer()->create(['sign_in_version' => 5]);

        foreach ([$deactivated, $outdated] as $user) {
            // An unknown company, a record no one has, and a company page: each signs the session out first.
            foreach (['/no-such-company/suppliers', "/{$this->company->slug}/suppliers/99999999", "/{$this->company->slug}/suppliers"] as $address) {
                $this->actingAs($user)->withSession([SignInVersion::SESSION_KEY => 0])
                    ->get($address, $this->inertiaHeaders())
                    ->assertRedirect(route('login'));

                $this->assertGuest();
            }
        }
    }

    public function test_an_answer_before_the_session_checks_ran_shows_no_account()
    {
        $user = User::factory()->buyer()->create();
        $this->actingAs($user);
        $request = Request::create('/settings/profile', 'GET', server: ['HTTP_X_INERTIA' => 'true']);
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $user);

        // A throttled request, say: the session hasn't been checked, so its account may already be signed out.
        $response = app(ErrorAnswers::class)->page(new HttpException(429), $request, 429, 'errors/Error', ['status' => 429]);

        $page = json_decode((string) $response->getContent(), true);
        $this->assertSame('errors/Error', $page['component']);
        $this->assertArrayNotHasKey('auth', $page['props']);
        $this->assertArrayNotHasKey('companies', $page['props']);
        $this->assertStringNotContainsString($user->email, (string) $response->getContent());
    }

    public function test_a_refused_change_is_a_refusal_for_the_page_so_its_forms_keep_what_was_typed()
    {
        $this->actingAs(User::factory()->create());

        $this->post('/settings/answer-for-test/404', [], $this->fromApp(url('/settings/profile')))
            ->assertStatus(303)
            ->assertSessionHasErrors(['refused' => self::REFUSED_CHANGE]);
    }

    public function test_a_platform_admin_gets_no_company_data_on_an_error_page()
    {
        $admin = User::factory()->platformAdmin()->create();
        app(CurrentCompany::class)->clear();

        $response = $this->actingAs($admin)->get("/{$this->company->slug}/suppliers", $this->inertiaHeaders())->assertNotFound();

        $this->assertPage($response, 'errors/Error', ['company' => null, 'companies' => [], 'unreadNotificationCount' => 0]);
        $this->assertStringNotContainsString($this->company->name, (string) $response->getContent());

        $this->enterCompany($this->company);
    }

    public function test_a_crash_gets_the_error_page_without_any_shared_data_or_details()
    {
        config(['app.debug' => false]);
        $this->actingAs(User::factory()->create());

        foreach ([$this->inertiaHeaders(), []] as $headers) {
            $response = $this->get('/settings/crash-for-test', $headers);

            $this->assertPage($response->assertServerError(), 'errors/Error', ['status' => 500], ['auth', 'company', 'companies']);
            $this->assertStringNotContainsString('Secret detail', (string) $response->getContent());
        }

        // A failed change is not sent back: going back could hide a fault that keeps happening.
        $this->assertPage($this->post('/settings/answer-for-test/503', [], $this->fromApp(url('/')))->assertStatus(503), 'errors/Error', ['status' => 503], ['auth']);
    }

    public function test_developers_keep_the_detailed_crash_page()
    {
        config(['app.debug' => true]);

        $response = $this->actingAs(User::factory()->create())->get('/settings/crash-for-test');

        // Laravel's debug page shows the message; ours never does.
        $response->assertServerError()->assertSee('Secret detail');
    }

    /**
     * @return array<string, string>
     */
    private function inertiaHeaders(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
    }

    /**
     * @return array<string, string>
     */
    private function fromApp(?string $page): array
    {
        return [...$this->inertiaHeaders(), ...($page === null ? [] : ['Referer' => $page])];
    }
}
