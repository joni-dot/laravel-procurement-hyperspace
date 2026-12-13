<?php

namespace Tests\Feature\Companies;

use App\Companies\CurrentCompany;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Company;
use App\Models\Membership;
use App\Models\User;
use Tests\Concerns\ReadsInertiaPages;
use Tests\Concerns\ReadsSecurityLog;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * A member who opens a suspended company is told so inside the app's usual layout, with their account menu and
 * company switcher, while the company itself stays closed: nothing from inside it is read or sent.
 */
class SuspendedCompanyPageTest extends TestCase
{
    use ReadsInertiaPages, ReadsSecurityLog, RefreshDatabase;

    private Company $suspended;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->suspended = $this->company;
        $this->suspended->forceFill(['name' => 'Paused Company', 'suspended_at' => now()])->save();
    }

    public function test_the_page_has_the_shared_data_of_the_usual_layout_without_opening_the_company()
    {
        $member = User::factory()->buyer()->create();
        app(CurrentCompany::class)->clear();

        foreach ([$this->inertiaHeaders(), []] as $headers) {
            $response = $this->actingAs($member)->get("/{$this->suspended->slug}/suppliers", $headers)->assertForbidden();

            $this->assertPage($response, 'companies/Suspended', [
                'companyName' => 'Paused Company',
                'auth.user.id' => $member->id,
                'auth.isPlatformAdmin' => false,
                // The suspended company is not opened, so the menu points into none.
                'company' => null,
                'companies' => [['name' => 'Paused Company', 'slug' => $this->suspended->slug, 'suspended' => true, 'is_demo' => false]],
                'sourceCodeUrl' => config('app.source_code_url'),
            ]);
            // Back must not show the company's pages the browser kept from before it was suspended.
            $this->assertClearsHistory($response);
        }

        $this->assertNull(app(CurrentCompany::class)->get());
        $this->enterCompany($this->suspended);
    }

    public function test_a_member_with_another_company_has_its_menu_on_the_page()
    {
        $member = User::factory()->buyer()->create();
        $other = Company::factory()->create(['name' => 'Open Company']);
        Membership::factory()->create(['company_id' => $other->id, 'user_id' => $member->id]);
        app(CurrentCompany::class)->clear();

        $response = $this->actingAs($member)->get("/{$this->suspended->slug}", $this->inertiaHeaders())->assertForbidden();

        $this->assertPage($response, 'companies/Suspended', ['company.slug' => $other->slug]);
        $this->assertCount(2, $response->json('props.companies'));

        $this->enterCompany($this->suspended);
    }

    public function test_a_change_sent_to_a_suspended_company_gets_the_same_page()
    {
        $member = User::factory()->admin()->create();
        app(CurrentCompany::class)->clear();

        $this->actingAs($member)
            ->post("/{$this->suspended->slug}/admin/categories", ['name' => 'X'], [...$this->inertiaHeaders(), 'Referer' => url("/{$this->suspended->slug}/admin/categories")])
            ->assertForbidden()
            ->assertJsonPath('component', 'companies/Suspended');

        $this->enterCompany($this->suspended);
    }

    public function test_json_requests_get_a_short_answer()
    {
        $member = User::factory()->create();
        app(CurrentCompany::class)->clear();

        $this->actingAs($member)
            ->getJson("/{$this->suspended->slug}/suppliers")
            ->assertForbidden()
            ->assertExactJson(['message' => 'This company is suspended.']);

        $this->enterCompany($this->suspended);
    }

    public function test_opening_a_suspended_company_is_neither_an_error_report_nor_a_security_event()
    {
        $this->captureLog();
        $member = User::factory()->create();
        app(CurrentCompany::class)->clear();

        $this->actingAs($member)->get("/{$this->suspended->slug}/suppliers")->assertForbidden();

        $this->assertSame([], $this->securityEvents());
        $this->assertSame([], array_filter($this->logLines(), fn (array $line): bool => $line['level_name'] === 'ERROR'));

        $this->enterCompany($this->suspended);
    }

    public function test_outsiders_still_get_not_found()
    {
        $outsider = User::factory()->withoutCompany()->create();
        app(CurrentCompany::class)->clear();

        $response = $this->actingAs($outsider)->get("/{$this->suspended->slug}/suppliers", $this->inertiaHeaders())->assertNotFound();

        $this->assertPage($response, 'errors/Error', ['status' => 404], ['companyName']);
        $this->assertStringNotContainsString('Paused Company', (string) $response->getContent());

        $this->enterCompany($this->suspended);
    }

    /**
     * @return array<string, string>
     */
    private function inertiaHeaders(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
    }
}
