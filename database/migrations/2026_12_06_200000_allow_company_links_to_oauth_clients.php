<?php

use App\Companies\CompanyIsolation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Modules keep what an API client may read (the projects picked for it, for example) in tables that
     * link to the client within the company, so a client can't be linked to another company's records.
     */
    public function up(): void
    {
        CompanyIsolation::allowLinksTo('oauth_clients');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE oauth_clients DROP CONSTRAINT oauth_clients_company_id_id_unique');
    }
};
