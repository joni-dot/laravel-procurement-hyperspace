<?php

namespace Tests\Feature\Srm\Api;

use App\Actions\ApiClients\RevokeApiClient;
use App\Api\ApiScopes;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Company;
use App\Models\User;
use App\Modules\Srm\Api\SrmApiScopes;
use App\Modules\Srm\Http\Requests\Api\V1\ListRatingsRequest;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Everyone in the company sees ratings in the app, so a client with "Read ratings" reads them all; but the
 * comment written with a rating and who rated stay inside the app, and are never even read.
 */
class RatingApiTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    private ApiClient $client;

    private Supplier $supplier;

    private RatingCriterion $quality;

    private RatingCriterion $delivery;

    private SupplierRating $rating;

    /** @var array<string, string> */
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPassportKeys();
        // A new company starts with a few criteria of its own.
        [$this->quality, $this->delivery] = RatingCriterion::query()->orderBy('id')->get()->all();
        $this->supplier = Supplier::factory()->create(['supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd']);
        $this->rating = $this->ratingOf($this->supplier, [$this->quality->id => 4, $this->delivery->id => 3]);
        $this->client = $this->createApiClient([SrmApiScopes::RATINGS_READ]);
        $this->headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->client)];
    }

    public function test_a_rating_is_returned_with_only_the_listed_fields()
    {
        // Saved in the other order, so the answer's order comes from the query.
        $rating = $this->ratingOf($this->supplier, [$this->delivery->id => 3, $this->quality->id => 5], ['rated_on' => '2026-09-15', 'overall_score' => '3.75']);

        $response = $this->getJson(route('api.v1.ratings.show', $rating->id), $this->headers)
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $rating->id,
                'supplier' => ['id' => $this->supplier->id, 'supplier_number' => 'S-1001', 'name' => 'Example Fasteners Ltd', 'archived' => false],
                'rated_on' => '2026-09-15',
                'overall_score' => 3.75,
                'scores' => [
                    ['rating_criterion_id' => $this->quality->id, 'score' => 5],
                    ['rating_criterion_id' => $this->delivery->id, 'score' => 3],
                ],
                'created_at' => $rating->created_at?->toIso8601String(),
                'updated_at' => $rating->updated_at?->toIso8601String(),
            ]]);

        $this->assertSame(['id', 'supplier', 'rated_on', 'overall_score', 'scores', 'created_at', 'updated_at'], array_keys($response->json('data')));
        $this->assertSame(['rating_criterion_id', 'score'], array_keys($response->json('data.scores.0')));
        $this->assertSame(
            $this->getJson(route('api.v1.ratings.index'), $this->headers)->json('data.1'),
            $response->json('data'),
        );
    }

    public function test_the_overall_score_is_the_stored_one_as_a_number()
    {
        $this->rating->forceFill(['overall_score' => '4.00'])->saveQuietly();
        $low = $this->ratingOf($this->supplier, [$this->quality->id => 1], ['overall_score' => '1.33']);

        $this->getJson(route('api.v1.ratings.show', $this->rating->id), $this->headers)->assertJsonPath('data.overall_score', 4);
        $this->assertSame(1.33, $this->getJson(route('api.v1.ratings.show', $low->id), $this->headers)->json('data.overall_score'));
    }

    public function test_the_comment_and_who_rated_never_appear()
    {
        // An id no other record of the test has, so finding it anywhere in the answer means the rater leaked.
        $rater = User::factory()->buyer()->create(['id' => 987654321, 'name' => 'Rita Raterson', 'email' => 'rita.rater@example.com']);
        $this->rating->forceFill(['comment' => 'Slow to answer our emails', 'rated_by_user_id' => $rater->id])->save();

        foreach ([route('api.v1.ratings.show', $this->rating->id), route('api.v1.ratings.index')] as $url) {
            $body = (string) $this->getJson($url, $this->headers)->assertOk()->getContent();

            foreach (['Slow to answer', 'Rita', 'Raterson', 'rita.rater', '987654321', 'comment', 'rated_by', 'user'] as $hidden) {
                $this->assertStringNotContainsStringIgnoringCase($hidden, $body, "{$url} shows {$hidden}");
            }
        }
    }

    public function test_the_comment_and_who_rated_are_never_read_from_the_database()
    {
        DB::enableQueryLog();
        $this->getJson(route('api.v1.ratings.show', $this->rating->id), $this->headers)->assertOk();
        $this->getJson(route('api.v1.ratings.index', ['rated_since' => '2000-01-01', 'supplier_id' => $this->supplier->id]), $this->headers)->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query');
        $ratingQueries = $queries->filter(fn (string $sql) => str_contains($sql, 'from "supplier_ratings"'));
        $scoreQueries = $queries->filter(fn (string $sql) => str_contains($sql, 'from "rating_scores"'));

        $this->assertCount(2, $ratingQueries);
        $this->assertCount(2, $scoreQueries);
        foreach ([...$ratingQueries, ...$scoreQueries] as $sql) {
            $this->assertStringNotContainsString('*', $sql);
            $this->assertStringNotContainsString('comment', $sql);
            $this->assertStringNotContainsString('rated_by_user_id', $sql);
        }
    }

    public function test_the_list_leaves_out_ratings_of_archived_suppliers_unless_asked()
    {
        $archived = $this->ratingOf(Supplier::factory()->archived()->create(), [$this->quality->id => 2]);

        $this->getJson(route('api.v1.ratings.index'), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', [$this->rating->id])
            ->assertJsonPath('next_cursor', null);

        $this->getJson(route('api.v1.ratings.index', ['include_archived' => 'true']), $this->headers)
            ->assertJsonPath('data.*.id', [$this->rating->id, $archived->id])
            ->assertJsonPath('data.1.supplier.archived', true);

        $this->getJson(route('api.v1.ratings.show', $archived->id), $this->headers)->assertOk()->assertJsonPath('data.supplier.archived', true);
    }

    public function test_the_list_filters_by_supplier_rating_date_and_last_change()
    {
        $this->rating->forceFill(['rated_on' => '2026-03-01', 'updated_at' => now()->subDays(10)])->saveQuietly();
        $other = Supplier::factory()->create();
        $ofOther = $this->ratingOf($other, [$this->quality->id => 3], ['rated_on' => '2026-05-31']);
        $onTheDay = $this->ratingOf($this->supplier, [$this->quality->id => 5], ['rated_on' => '2026-06-01']);

        $this->assertListed(['supplier_id' => $other->id], [$ofOther]);
        $this->assertListed(['supplier_id' => $this->supplier->id], [$this->rating, $onTheDay]);
        $this->assertListed(['rated_since' => '2026-06-01'], [$onTheDay]);
        $this->assertListed(['rated_since' => '2026-05-31'], [$ofOther, $onTheDay]);
        $this->assertListed(['rated_since' => '2026-06-02'], []);
        $this->assertListed(['updated_since' => now()->subDay()->toIso8601String()], [$ofOther, $onTheDay]);
        $this->assertListed(['updated_since' => now()->subDay()->toIso8601String(), 'supplier_id' => $this->supplier->id], [$onTheDay]);
    }

    public function test_invalid_filters_are_rejected()
    {
        $cursorOfAnotherKind = (new Cursor(['id' => 'not-a-number']))->encode();

        foreach ([
            ['supplier_id' => 'abc'], ['supplier_id' => '99999999999999999999999'], ['supplier_id' => 0], ['supplier_id' => 1.5],
            ['rated_since' => 'last-year'], ['rated_since' => '2026-13-01'], ['rated_since' => '15.09.2026'], ['rated_since' => '2026-09-15T10:00:00+02:00'], ['rated_since' => ['2026-01-01']],
            ['updated_since' => 'yesterday-ish'], ['include_archived' => 'maybe'],
            ['per_page' => ListRatingsRequest::MAX_PER_PAGE + 1], ['per_page' => 0], ['cursor' => 'garbage'], ['cursor' => $cursorOfAnotherKind],
        ] as $query) {
            $this->getJson(route('api.v1.ratings.index', $query), $this->headers)->assertUnprocessable();
        }
    }

    public function test_pages_follow_each_other_without_gaps_or_repeats()
    {
        $ratings = collect([$this->rating]);
        foreach (range(1, 4) as $score) {
            $ratings->push($this->ratingOf($this->supplier, [$this->quality->id => $score]));
        }

        $first = $this->getJson(route('api.v1.ratings.index', ['per_page' => 3]), $this->headers)->assertOk();
        $second = $this->getJson(route('api.v1.ratings.index', ['per_page' => 3, 'cursor' => $first->json('next_cursor')]), $this->headers);

        $this->assertSame($ratings->pluck('id')->all(), [...$first->json('data.*.id'), ...$second->json('data.*.id')]);
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_the_list_uses_the_same_number_of_queries_for_any_page_size()
    {
        foreach (Supplier::factory()->count(40)->create() as $supplier) {
            $this->ratingOf($supplier, [$this->quality->id => 4, $this->delivery->id => 2]);
        }

        // The first call also records when the client was last used; counting starts after it.
        $this->getJson(route('api.v1.ratings.index', ['per_page' => 1]), $this->headers)->assertOk();

        DB::enableQueryLog();
        $this->getJson(route('api.v1.ratings.index', ['per_page' => 5]), $this->headers)->assertOk();
        $smallPage = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->getJson(route('api.v1.ratings.index', ['per_page' => 40, 'include_archived' => 'true']), $this->headers)
            ->assertOk()
            ->assertJsonCount(40, 'data')
            ->assertJsonCount(2, 'data.39.scores');

        $this->assertSame($smallPage, count(DB::getQueryLog()));
    }

    public function test_every_criterion_is_listed_by_name_with_its_weight_retired_ones_too()
    {
        $criteria = RatingCriterion::query()->orderBy('id')->get();
        foreach (['Zero defects', 'Accuracy', 'Morale', 'Bids'] as $index => $name) {
            $criteria[$index]->forceFill(['name' => $name, 'weight' => [40, 30, 0, 30][$index]])->save();
        }
        $criteria[2]->forceFill(['retired_at' => now()])->save();

        $response = $this->getJson(route('api.v1.rating-criteria.index'), $this->headers)->assertOk();

        $this->assertSame(['data'], array_keys($response->json()));
        $this->assertSame([
            ['id' => $criteria[1]->id, 'name' => 'Accuracy', 'weight' => 30, 'retired' => false],
            ['id' => $criteria[3]->id, 'name' => 'Bids', 'weight' => 30, 'retired' => false],
            ['id' => $criteria[2]->id, 'name' => 'Morale', 'weight' => 0, 'retired' => true],
            ['id' => $criteria[0]->id, 'name' => 'Zero defects', 'weight' => 40, 'retired' => false],
        ], $response->json('data'));
    }

    public function test_every_rating_endpoint_needs_a_token()
    {
        foreach ($this->endpoints() as $url) {
            $this->getJson($url)->assertUnauthorized();
            $this->getJson($url, ['Authorization' => 'Bearer not-a-token'])->assertUnauthorized();
        }
    }

    public function test_a_client_with_every_other_scope_but_not_read_ratings_is_forbidden()
    {
        $otherScopes = array_values(array_diff(app(ApiScopes::class)->values(), [SrmApiScopes::RATINGS_READ]));
        $this->assertNotEmpty($otherScopes);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($this->createApiClient($otherScopes))];

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $headers)->assertForbidden();
        }
    }

    public function test_a_token_asked_without_read_ratings_is_forbidden_even_for_a_client_that_has_it()
    {
        $client = $this->createApiClient([SrmApiScopes::SUPPLIERS_READ, SrmApiScopes::RATINGS_READ]);
        $headers = ['Authorization' => 'Bearer '.$this->accessTokenFor($client, SrmApiScopes::SUPPLIERS_READ)];

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $headers)->assertForbidden();
        }
    }

    public function test_a_revoked_client_is_refused()
    {
        app(RevokeApiClient::class)->handle($this->client);
        $this->forgetRememberedClients();

        foreach ($this->endpoints() as $url) {
            $this->getJson($url, $this->headers)->assertUnauthorized();
        }
    }

    public function test_another_companys_ratings_and_criteria_are_never_seen()
    {
        $otherCompany = Company::factory()->create();
        [$theirs, $theirCriterion] = app(CurrentCompany::class)->runAs($otherCompany, function () {
            $criterion = RatingCriterion::query()->firstOrFail();

            return [$this->ratingOf(Supplier::factory()->create(), [$criterion->id => 5]), $criterion];
        });

        $this->assertNotFoundAnswers([route('api.v1.ratings.show', $theirs->id)]);
        $this->getJson(route('api.v1.ratings.index', ['include_archived' => 'true']), $this->headers)->assertJsonPath('data.*.id', [$this->rating->id]);
        $this->getJson(route('api.v1.ratings.index', ['supplier_id' => $theirs->supplier_id]), $this->headers)->assertOk()->assertJsonPath('data', []);
        $this->assertNotContains($theirCriterion->id, $this->getJson(route('api.v1.rating-criteria.index'), $this->headers)->json('data.*.id'));
    }

    public function test_unknown_and_impossible_ids_are_not_found()
    {
        $this->assertNotFoundAnswers([
            route('api.v1.ratings.show', 999999),
            '/api/v1/ratings/abc',
            '/api/v1/ratings/99999999999999999999',
            '/api/v1/ratings/99999999999999999999999',
            '/api/v1/ratings/9223372036854775807',
            '/api/v1/ratings/-1',
            '/api/v1/ratings/1.5',
        ]);
    }

    /**
     * @param  array<int, int>  $scores  score by criterion id, saved in this order
     * @param  array<string, mixed>  $attributes
     */
    private function ratingOf(Supplier $supplier, array $scores, array $attributes = []): SupplierRating
    {
        $rating = SupplierRating::factory()->for($supplier)->create($attributes);

        foreach ($scores as $criterionId => $score) {
            $rating->scores()->create(['rating_criterion_id' => $criterionId, 'score' => $score]);
        }

        return $rating;
    }

    /**
     * @return list<string>
     */
    private function endpoints(): array
    {
        return [
            route('api.v1.ratings.index'),
            route('api.v1.ratings.show', $this->rating->id),
            route('api.v1.rating-criteria.index'),
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  list<SupplierRating>  $ratings
     */
    private function assertListed(array $query, array $ratings): void
    {
        $this->getJson(route('api.v1.ratings.index', $query), $this->headers)
            ->assertOk()
            ->assertJsonPath('data.*.id', array_map(fn (SupplierRating $rating) => $rating->id, $ratings));
    }

    /**
     * Another company's rating looks exactly like an id that doesn't exist.
     *
     * @param  list<string>  $urls
     */
    private function assertNotFoundAnswers(array $urls): void
    {
        foreach ($urls as $url) {
            $this->getJson($url, $this->headers)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }
}
