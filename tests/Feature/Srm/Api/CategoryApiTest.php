<?php

namespace Tests\Feature\Srm\Api;

use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Models\Category;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The supplier categories, the names the supplier answers list, for a client with "Read suppliers".
 */
class CategoryApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
    }

    public function test_categories_are_listed_by_name_with_only_their_id_and_name()
    {
        $logistics = Category::factory()->create(['name' => 'Logistics']);
        $electrical = Category::factory()->create(['name' => 'Electrical']);
        $theirs = app(CurrentCompany::class)->runAs(Company::factory()->create(), fn () => Category::factory()->create(['name' => 'Cleaning']));

        $response = $this->getJson(route('api.v1.categories.index'), $this->headersFor([SrmApiScopes::SUPPLIERS_READ]))
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => $electrical->id, 'name' => 'Electrical'],
                ['id' => $logistics->id, 'name' => 'Logistics'],
            ]]);

        $this->assertStringNotContainsString((string) $theirs->name, (string) $response->getContent());
    }

    public function test_categories_need_a_token_with_read_suppliers()
    {
        $this->getJson(route('api.v1.categories.index'))->assertUnauthorized();

        foreach ([SrmApiScopes::CONTRACTS_READ, SrmApiScopes::CERTIFICATES_READ, 'projects:read'] as $otherScope) {
            $this->getJson(route('api.v1.categories.index'), $this->headersFor([$otherScope]))->assertForbidden();
        }
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, string>
     */
    private function headersFor(array $scopes): array
    {
        return ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient($scopes))];
    }
}
