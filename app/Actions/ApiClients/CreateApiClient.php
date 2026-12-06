<?php

namespace App\Actions\ApiClients;

use App\Audit\AuditLog;
use App\Models\ApiClient;
use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateApiClient
{
    public const int SECRET_LENGTH = 40;

    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * The returned client's plainSecret is the only copy of the secret; the database keeps a hash.
     *
     * @param  list<string>  $scopes
     */
    public function handle(Company $company, string $name, array $scopes, int $responsibleUserId): ApiClient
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

        // The scopes are a list, which the model's own entry doesn't see: they join that entry.
        DB::transaction(fn () => $this->auditLog->withListChanges($client, ['scopes' => [[], ApiClient::scopeNames($scopes)]], fn () => $client->save()));

        return $client;
    }
}
