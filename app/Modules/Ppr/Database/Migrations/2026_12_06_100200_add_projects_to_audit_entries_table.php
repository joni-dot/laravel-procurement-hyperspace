<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The project and package an audit entry belongs to, so the project's and a package's history pages read
 * one index, and entries of projects a person can't see stay hidden from them. No foreign keys: packages are
 * never deleted, but the history must not depend on that.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE audit_entries ADD COLUMN project_id bigint, ADD COLUMN package_id bigint');
        DB::statement('CREATE INDEX audit_entries_project_index ON audit_entries (company_id, project_id, id DESC) WHERE project_id IS NOT NULL');
        DB::statement('CREATE INDEX audit_entries_package_index ON audit_entries (company_id, package_id, id DESC) WHERE package_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE audit_entries DROP COLUMN project_id, DROP COLUMN package_id');
    }
};
