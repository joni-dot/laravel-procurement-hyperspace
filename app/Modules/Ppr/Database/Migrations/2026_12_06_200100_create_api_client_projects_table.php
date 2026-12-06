<?php

use App\Companies\CompanyIsolation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The projects an admin picked for each API client with "Read projects". A client reads no project
     * that isn't here. Both links stay within the company.
     */
    public function up(): void
    {
        Schema::create('api_client_projects', function (Blueprint $table) {
            $table->id();
            $table->uuid('api_client_id');
            $table->unsignedBigInteger('project_id');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['api_client_id', 'project_id']);
            $table->index('project_id');
        });

        CompanyIsolation::addCompanyColumn('api_client_projects');
        // Revoked clients are kept, so a client's rows only go when the company does; projects are never deleted.
        CompanyIsolation::linkWithinCompany('api_client_projects', 'api_client_id', 'oauth_clients', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('api_client_projects', 'project_id', 'projects', 'RESTRICT');
        CompanyIsolation::enable('api_client_projects');
    }

    public function down(): void
    {
        Schema::dropIfExists('api_client_projects');
    }
};
