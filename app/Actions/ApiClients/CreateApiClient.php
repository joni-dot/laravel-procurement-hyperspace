<?php

namespace App\Actions\ApiClients;

use App\Api\ApiScopes;
use App\Audit\AuditLog;
use App\Models\ApiClient;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateApiClient
{
    public const int SECRET_LENGTH = 40;

    public function __construct(
        private readonly AuditLog $auditLog,
        private readonly ApiScopes $apiScopes,
    ) {}

    /**
     * The returned client's plainSecret is the only copy of the secret; the database keeps a hash.
     *
     * @param  list<string>  $scopes
     * @param  array<string, list<int>>  $records  the records picked for each scope limited to them, by their key
     */
    public function handle(Company $company, string $name, array $scopes, int $responsibleUserId, array $records = []): ApiClient
    {
        $client = new ApiClient([
            'company_id' => $company->id,
            'name' => $name,
            'secret' => Str::random(self::SECRET_LENGTH),
            'scopes' => $scopes,
            'responsible_user_id' => $responsibleUserId,
            'grant_types' => [ApiClient::GRANT_TYPE],
            'redirect_uris' => [],
            'revoked' => false,
        ]);

        // The scopes and the picked records are lists, which the model's own entry doesn't see: they join that entry.
        $lists = ['scopes' => [[], ApiClient::scopeNames($scopes)]];
        foreach ($this->apiScopes->records() as $scopeRecords) {
            $lists[$scopeRecords->key()] = [[], $scopeRecords->labels($records[$scopeRecords->key()] ?? [])];
        }

        DB::transaction(fn () => $this->auditLog->withListChanges($client, $lists, function () use ($client, $records) {
            $client->save();

            foreach ($this->apiScopes->records() as $scopeRecords) {
                if (($records[$scopeRecords->key()] ?? []) !== []) {
                    $scopeRecords->replace($client, $records[$scopeRecords->key()]);
                }
            }
        }));

        return $client;
    }
}
