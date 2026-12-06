<?php

namespace App\Actions\ApiClients;

use App\Api\ApiScopes;
use App\Audit\AuditLog;
use App\Models\ApiClient;
use App\Monitoring\SecurityEvents;
use Illuminate\Support\Facades\DB;

class UpdateApiClient
{
    public function __construct(
        private readonly AuditLog $auditLog,
        private readonly ApiScopes $apiScopes,
    ) {}

    /**
     * Existing tokens keep the scopes they were issued with, so they are revoked when a scope is taken away.
     * Picked records need no such care: the API checks them on every request.
     *
     * @param  list<string>  $scopes
     * @param  array<string, list<int>>  $records  the records picked for each scope limited to them, by their key;
     *                                             a scope left out loses its picks
     */
    public function handle(ApiClient $client, string $name, array $scopes, int $responsibleUserId, array $records = []): void
    {
        DB::transaction(function () use ($client, $name, $scopes, $responsibleUserId, $records) {
            $scopeRemoved = array_diff($client->scopes, $scopes) !== [];

            $lists = ['scopes' => [ApiClient::scopeNames($client->scopes), ApiClient::scopeNames($scopes)]];
            $changedRecords = [];
            foreach ($this->apiScopes->records() as $scopeRecords) {
                $before = $scopeRecords->chosenFor(collect([$client]))[$client->id] ?? [];
                $after = $records[$scopeRecords->key()] ?? [];
                $lists[$scopeRecords->key()] = [$scopeRecords->labels($before), $scopeRecords->labels($after)];

                if (array_diff($before, $after) !== [] || array_diff($after, $before) !== []) {
                    $changedRecords[] = $scopeRecords->key();
                }
            }

            $this->auditLog->withListChanges($client, $lists, function () use ($client, $name, $scopes, $responsibleUserId, $records) {
                $client->update([
                    'name' => $name,
                    'scopes' => $scopes,
                    'responsible_user_id' => $responsibleUserId,
                ]);

                foreach ($this->apiScopes->records() as $scopeRecords) {
                    $scopeRecords->replace($client, $records[$scopeRecords->key()] ?? []);
                }
            });

            if ($scopeRemoved) {
                $client->revokeTokens();
            }

            // Like a change of scopes, a change of what the client may read is a security event; which records is in the audit log.
            foreach ($changedRecords as $key) {
                SecurityEvents::record('api_client.records_changed', ['company_id' => $client->company_id, 'api_client_id' => $client->id, 'records' => $key]);
            }
        });
    }
}
