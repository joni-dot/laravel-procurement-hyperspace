<?php

namespace App\Actions\ApiClients;

use App\Audit\AuditLog;
use App\Models\ApiClient;
use Illuminate\Support\Facades\DB;

class RevokeApiClient
{
    public function __construct(private readonly AuditLog $auditLog) {}

    public function handle(ApiClient $client): void
    {
        DB::transaction(function () use ($client) {
            $client->update(['revoked' => true]);
            $client->revokeTokens();

            // "revoked" is not a recorded field, so the save records nothing: revoking is an event of its own.
            $this->auditLog->record(ApiClient::auditDefinition(), 'revoked', null, label: $client->name);
        });
    }
}
