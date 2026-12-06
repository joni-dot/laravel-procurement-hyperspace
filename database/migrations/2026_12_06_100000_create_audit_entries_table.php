<?php

use App\Companies\CompanyIsolation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The audit log: who changed which of the company's records, when, and from what to what (README "Audit log").
 *
 * Entries are only ever added. A trigger refuses every UPDATE, DELETE and TRUNCATE, whoever runs it, so not
 * even a bug or a break-in through the app can rewrite history; a trigger, unlike a revoked right, can't be
 * undone by re-running docker/pgsql/app-role.sql, and only the table's owner could drop it.
 *
 * "subject_type" is a stable name such as "srm.supplier", never a class name. A module adds the columns its
 * history pages filter on (suppliers add supplier_id and contract_id, projects add project_id and package_id).
 * Those columns, like subject_id, have no foreign keys: the history outlives the records it describes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->string('actor_type', 16);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('event', 32);
            $table->string('subject_label')->nullable();
            $table->jsonb('changes')->nullable();
            $table->uuid('request_id')->nullable();
            $table->timestamp('created_at');
        });

        CompanyIsolation::addCompanyColumn('audit_entries');
        CompanyIsolation::enable('audit_entries');

        // The company's log, newest first, and its filters by person and by record.
        DB::statement('CREATE INDEX audit_entries_company_index ON audit_entries (company_id, id DESC)');
        DB::statement('CREATE INDEX audit_entries_actor_index ON audit_entries (company_id, actor_user_id, id DESC) WHERE actor_user_id IS NOT NULL');
        DB::statement('CREATE INDEX audit_entries_subject_index ON audit_entries (company_id, subject_type, subject_id, id DESC)');
        // The log's date filter: without it, a range far back reads every newer entry.
        DB::statement('CREATE INDEX audit_entries_created_index ON audit_entries (company_id, created_at DESC)');

        // migrate:fresh drops tables but not functions, hence OR REPLACE.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION audit_entries_refuse_change() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Audit entries are never changed or deleted.' USING ERRCODE = 'insufficient_privilege';
            END
            $$;

            CREATE TRIGGER audit_entries_append_only BEFORE UPDATE OR DELETE ON audit_entries
                FOR EACH ROW EXECUTE FUNCTION audit_entries_refuse_change();

            CREATE TRIGGER audit_entries_no_truncate BEFORE TRUNCATE ON audit_entries
                FOR EACH STATEMENT EXECUTE FUNCTION audit_entries_refuse_change();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
        DB::statement('DROP FUNCTION IF EXISTS audit_entries_refuse_change()');
    }
};
