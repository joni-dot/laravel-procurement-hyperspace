<?php

namespace App\Actions\ApiClients;

use App\Audit\AuditLog;
use App\Models\ApiClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RegenerateApiClientSecret
{
    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * A new secret is usually issued because the old one may have leaked, so tokens got with it stop working too.
     *
     * @return string the new secret, which is not stored anywhere in readable form
     */
    public function handle(ApiClient $client): string
    {
        $secret = Str::random(CreateApiClient::SECRET_LENGTH);

        DB::transaction(function () use ($client, $secret) {
            $client->update(['secret' => $secret]);
            $client->revokeTokens();

            // The secret is never recorded, not even its hash: only that a new one was made.
            $this->auditLog->record(ApiClient::auditDefinition(), 'secret_regenerated', null, label: $client->name);
        });

        return $secret;
    }
}
