<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The supplier and contract an audit entry belongs to, so a supplier's and a contract's history pages read
 * one index, and contract entries can be kept from people who may not see contract details. No foreign keys:
 * a deleted contract keeps its history.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE audit_entries ADD COLUMN supplier_id bigint, ADD COLUMN contract_id bigint');
        DB::statement('CREATE INDEX audit_entries_supplier_index ON audit_entries (company_id, supplier_id, id DESC) WHERE supplier_id IS NOT NULL');
        DB::statement('CREATE INDEX audit_entries_contract_index ON audit_entries (company_id, contract_id, id DESC) WHERE contract_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE audit_entries DROP COLUMN supplier_id, DROP COLUMN contract_id');
    }
};
