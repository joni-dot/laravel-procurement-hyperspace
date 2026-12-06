<?php

namespace Tests\Feature\Api;

use App\Audit\AuditActor;
use App\Audit\AuditEntry;
use App\Audit\AuditLog;
use App\Http\Middleware\Api\AuthenticateApiClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\IssuesApiTokens;
use Tests\Concerns\RefreshDatabase;
use Tests\Feature\Audit\Fixtures\AuditedCategory;
use Tests\TestCase;

/**
 * A change another system makes through the API is recorded as that API client's, never as a person's or as
 * "System" (README "Audit log").
 */
class ApiClientAuditActorTest extends TestCase
{
    use IssuesApiTokens;
    use RefreshDatabase;

    public function test_a_change_made_as_an_api_client_names_the_client()
    {
        $client = $this->createApiClient();

        app(AuditLog::class)->actingAs(AuditActor::apiClient($client), fn () => AuditedCategory::query()->create(['name' => 'Steel']));

        $entry = AuditEntry::query()->latest('id')->firstOrFail();
        $this->assertSame([AuditActor::API_CLIENT, null, $client->id], [$entry->actor_type, $entry->actor_user_id, $entry->actor_api_client_id]);
    }

    public function test_every_api_request_acts_as_its_client_and_the_next_request_does_not()
    {
        $this->setUpPassportKeys();
        $client = $this->createApiClient(['suppliers:read']);
        Route::middleware(['api', AuthenticateApiClient::class])->get('api/test-actor', fn () => get_object_vars(app(AuditLog::class)->actor()));

        $this->getJson('api/test-actor', ['Authorization' => 'Bearer '.$this->accessTokenFor($client)])
            ->assertOk()
            ->assertExactJson(['type' => AuditActor::API_CLIENT, 'userId' => null, 'apiClientId' => $client->id]);

        $this->assertSame(AuditActor::SYSTEM, app(AuditLog::class)->actor()->type);
    }

    public function test_the_database_refuses_an_api_client_entry_without_its_client_and_a_client_on_another_actor()
    {
        $client = $this->createApiClient();
        $row = ['company_id' => $this->company->id, 'subject_type' => 'test', 'event' => 'created', 'created_at' => now()];

        foreach ([
            ['actor_type' => AuditActor::API_CLIENT, 'actor_api_client_id' => null],
            ['actor_type' => AuditActor::SYSTEM, 'actor_api_client_id' => $client->id],
        ] as $actor) {
            try {
                DB::transaction(fn () => DB::table('audit_entries')->insert([...$row, ...$actor]));
                $this->fail('The database took '.json_encode($actor));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
