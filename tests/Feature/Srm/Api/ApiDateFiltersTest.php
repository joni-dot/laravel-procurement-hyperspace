<?php

namespace Tests\Feature\Srm\Api;

use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Database\Eloquent\Model;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Systems in other time zones sync with updated_since. The time they send names an instant, so its offset counts:
 * otherwise a system ahead of UTC misses the changes between its local time and UTC.
 */
class ApiDateFiltersTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient([
            SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::CERTIFICATES_READ, SrmApiScopes::CONTRACTS_READ,
            SrmApiScopes::SPEND_READ,
            SrmApiScopes::RATINGS_READ,
        ]))];
    }

    public function test_updated_since_counts_the_offset_the_system_sends()
    {
        $supplier = Supplier::factory()->create();
        $records = [
            'api.v1.suppliers.index' => $supplier,
            'api.v1.certificates.index' => Certificate::factory()->for($supplier)->create(),
            'api.v1.contracts.index' => Contract::factory()->for($supplier)->create(),
            'api.v1.ratings.index' => SupplierRating::factory()->for($supplier)->create(),
            'api.v1.spend.index' => SupplierSpend::factory()->for($supplier)->create(),
        ];

        foreach ($records as $route => $record) {
            $this->changedAt($record, '2026-11-01 09:00:00');

            // 10:00 in Helsinki is 08:00 UTC, an hour before the change; 12:00 there is after it.
            $this->assertSame([$record->getKey()], $this->idsListed($route, '2026-11-01T10:00:00+02:00'), $route);
            $this->assertSame([], $this->idsListed($route, '2026-11-01T12:00:00+02:00'), $route);
        }
    }

    /**
     * The database has no year 0, which the date format alone would let through to the query.
     */
    public function test_a_day_the_database_cannot_hold_is_refused()
    {
        foreach ([
            ['api.v1.certificates.index', 'expires_before'],
            ['api.v1.contracts.index', 'action_by_before'],
            ['api.v1.certificates.index', 'updated_since'],
            ['api.v1.contracts.index', 'updated_since'],
            ['api.v1.suppliers.index', 'updated_since'],
            ['api.v1.ratings.index', 'rated_since'],
            ['api.v1.ratings.index', 'updated_since'],
            ['api.v1.spend.index', 'updated_since'],
        ] as [$route, $filter]) {
            $this->getJson(route($route, [$filter => '0000-01-01']), $this->headers)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($filter);
        }
    }

    private function changedAt(Model $record, string $utc): void
    {
        $record->newQuery()->whereKey($record->getKey())->update(['updated_at' => $utc]);
    }

    /**
     * @return list<int>
     */
    private function idsListed(string $route, string $since): array
    {
        return $this->getJson(route($route, ['updated_since' => $since]), $this->headers)
            ->assertOk()
            ->json('data.*.id');
    }
}
