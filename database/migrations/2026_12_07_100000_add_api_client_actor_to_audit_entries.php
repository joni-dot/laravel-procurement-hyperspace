<?php

use App\Companies\CompanyIsolation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Changes made by another system through the API are recorded with the API client that made them. A client's id
 * is a UUID, so it gets its own column next to the person's. Revoked clients are kept, so their entries keep
 * their name.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->uuid('actor_api_client_id')->nullable()->after('actor_user_id');
        });

        CompanyIsolation::linkWithinCompany('audit_entries', 'actor_api_client_id', 'oauth_clients', 'RESTRICT');
        DB::statement("ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_api_client_actor_check CHECK ((actor_type = 'api_client') = (actor_api_client_id IS NOT NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE audit_entries DROP CONSTRAINT audit_entries_api_client_actor_check');
        DB::statement('ALTER TABLE audit_entries DROP CONSTRAINT audit_entries_actor_api_client_id_company_foreign');

        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropColumn('actor_api_client_id');
        });
    }
};
