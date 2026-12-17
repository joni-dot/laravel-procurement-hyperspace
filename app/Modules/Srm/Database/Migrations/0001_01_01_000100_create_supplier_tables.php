<?php

use App\Companies\CompanyIsolation;
use App\Database\SquashedMigrations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The supplier tables. Every one belongs to a company: its rows are only visible to that company
 * (row-level security), names and numbers are unique per company, and links between rows stay inside it.
 * A company gets its starting lists of contract types and rating criteria when it is created
 * (AddStartingLists), not here.
 */
return new class extends Migration
{
    /** The migrations this one was squashed from; a database that ran them already has these tables. */
    private const array REPLACES = [
        '2026_10_29_195033_create_categories_table',
        '2026_10_29_195035_create_suppliers_table',
        '2026_10_29_195037_create_category_supplier_table',
        '2026_10_29_195039_create_contacts_table',
        '2026_10_29_201637_add_responsible_user_to_suppliers_table',
        '2026_10_29_201639_create_certificate_types_table',
        '2026_10_29_201641_create_certificates_table',
        '2026_10_29_201643_create_certificate_reminders_table',
        '2026_10_30_150832_create_contract_types_table',
        '2026_10_30_150833_create_contracts_table',
        '2026_10_30_150835_create_contract_reminders_table',
        '2026_10_30_150837_create_documents_table',
        '2026_10_30_155327_create_rating_criteria_table',
        '2026_10_30_155329_create_supplier_ratings_table',
        '2026_10_30_155331_create_rating_scores_table',
        '2026_10_30_155333_create_supplier_spends_table',
        '2026_10_30_155335_add_rating_and_risk_to_suppliers_table',
        '2026_10_30_180000_add_weight_to_rating_criteria_table',
        '2026_10_30_190000_allow_zero_weight_on_rating_criteria_table',
        '2026_11_03_100000_create_comments_table',
        '2026_11_21_100100_add_companies_to_supplier_tables',
        '2026_12_06_100100_add_suppliers_to_audit_entries_table',
    ];

    /** Parents first, so the tables they link to already allow company links. */
    private const array TABLES = [
        'categories', 'certificate_types', 'contract_types', 'rating_criteria', 'suppliers',
        'category_supplier', 'contacts', 'certificates', 'certificate_reminders', 'contracts',
        'contract_reminders', 'documents', 'supplier_ratings', 'rating_scores', 'supplier_spends', 'comments',
    ];

    public function up(): void
    {
        if (SquashedMigrations::alreadyRan(self::REPLACES)) {
            return;
        }

        $this->createLists();
        $this->createSuppliers();
        $this->createCertificates();
        $this->createContracts();
        $this->createRatingsAndSpend();
        $this->createComments();

        foreach (self::TABLES as $table) {
            CompanyIsolation::addCompanyColumn($table);
        }

        $this->makeNamesUniquePerCompany();

        foreach (['categories', 'certificate_types', 'contract_types', 'rating_criteria', 'suppliers', 'certificates', 'contracts', 'supplier_ratings'] as $table) {
            CompanyIsolation::allowLinksTo($table);
        }

        $this->keepLinksInsideCompanies();

        foreach (self::TABLES as $table) {
            CompanyIsolation::enable($table);
        }

        $this->addSuppliersToAuditEntries();
    }

    public function down(): void
    {
        // A database the older migrations built keeps its tables: rolling back only removes this migration's record.
        if (SquashedMigrations::alreadyRan(self::REPLACES)) {
            return;
        }

        DB::statement('ALTER TABLE audit_entries DROP COLUMN supplier_id, DROP COLUMN contract_id');

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** The company's own lists that suppliers, certificates, contracts and ratings choose from. */
    private function createLists(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamps();
        });

        Schema::create('certificate_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->boolean('is_required')->default(false);
            $table->timestamps();
        });

        Schema::create('contract_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamps();
        });

        Schema::create('rating_criteria', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
            // New criteria start at zero, so adding one can never push the total weight over the limit.
            $table->unsignedSmallInteger('weight')->default(0);
        });

        DB::statement('ALTER TABLE rating_criteria ADD CONSTRAINT rating_criteria_weight_check CHECK (weight BETWEEN 0 AND 100)');
    }

    private function createSuppliers(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('supplier_number', 50)->nullable();
            $table->string('status', 20)->default('prospect')->index();
            $table->char('country_code', 2);
            $table->string('business_id', 50)->nullable();
            $table->string('vat_number', 50)->nullable();
            $table->string('street_address')->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('website')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('payment_terms', 100)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->string('delivery_term', 3)->nullable();
            $table->string('delivery_place', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->text('search_text')->storedAs(
                "name || ' ' || coalesce(supplier_number, '') || ' ' || coalesce(business_id, '') || ' ' || coalesce(vat_number, '')"
            );
            // Linked to a member of the company below, like the other people columns.
            $table->foreignId('responsible_user_id')->nullable();
            $table->decimal('latest_rating_score', 3, 2)->nullable();
            $table->string('risk_override', 10)->nullable();
            $table->text('risk_override_reason')->nullable();
            $table->foreignId('risk_overridden_by_user_id')->nullable();
            $table->timestamp('risk_overridden_at')->nullable();
            $table->index('risk_overridden_by_user_id');
        });

        DB::statement('CREATE INDEX suppliers_search_text_trgm_index ON suppliers USING gin (search_text gin_trgm_ops)');
        DB::statement("ALTER TABLE suppliers ADD CONSTRAINT suppliers_status_check CHECK (status IN ('prospect', 'active', 'inactive', 'blocked'))");
        DB::statement("ALTER TABLE suppliers ADD CONSTRAINT suppliers_delivery_term_check CHECK (delivery_term IN ('EXW', 'FCA', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP', 'FAS', 'FOB', 'CFR', 'CIF'))");
        DB::statement("ALTER TABLE suppliers ADD CONSTRAINT suppliers_risk_override_check CHECK (risk_override IN ('low', 'medium', 'high'))");

        Schema::create('category_supplier', function (Blueprint $table) {
            $table->foreignId('supplier_id');
            $table->foreignId('category_id');
            $table->primary(['supplier_id', 'category_id']);
            $table->index('category_id');
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id');
            $table->string('name');
            $table->string('job_title', 100)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX contacts_one_primary_per_supplier ON contacts (supplier_id) WHERE is_primary');
    }

    private function createCertificates(): void
    {
        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id');
            $table->foreignId('certificate_type_id');
            $table->string('reference', 100)->nullable();
            $table->date('issued_on')->nullable();
            $table->date('expires_on')->nullable();
            $table->string('file_path')->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime_type', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'certificate_type_id', 'expires_on']);
            $table->index('certificate_type_id');
        });

        Schema::create('certificate_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id');
            $table->unsignedSmallInteger('days_before');
            $table->date('remind_on');
            $table->timestamp('sent_at')->nullable();
            $table->unique(['certificate_id', 'days_before']);
        });

        // The daily reminder job only ever looks for unsent reminders, so index just those.
        DB::statement('CREATE INDEX certificate_reminders_unsent_index ON certificate_reminders (remind_on) WHERE sent_at IS NULL');
    }

    private function createContracts(): void
    {
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id');
            $table->foreignId('owner_user_id')->nullable();
            $table->string('title');
            $table->string('contract_number', 50)->nullable();
            $table->foreignId('contract_type_id');
            $table->string('status', 20);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->boolean('auto_renews')->default(false);
            $table->unsignedSmallInteger('renewal_term_months')->nullable();
            $table->unsignedSmallInteger('notice_period_days')->nullable();
            $table->decimal('value', 15, 2)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->string('value_period', 10)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            // The day someone must act: the last day to cancel an auto-renewing contract, otherwise the end date.
            $table->date('action_by')->nullable()->storedAs(
                'CASE WHEN auto_renews THEN ends_on - COALESCE(notice_period_days, 0) ELSE ends_on END'
            );
            $table->index('supplier_id');
            $table->index('owner_user_id');
            $table->index('contract_type_id');
            $table->index(['status', 'action_by']);
        });

        DB::statement("ALTER TABLE contracts ADD CONSTRAINT contracts_status_check CHECK (status IN ('draft', 'active', 'terminated'))");
        DB::statement("ALTER TABLE contracts ADD CONSTRAINT contracts_value_period_check CHECK (value_period IN ('total', 'yearly', 'monthly'))");
        DB::statement('ALTER TABLE contracts ADD CONSTRAINT contracts_renewal_check CHECK (NOT auto_renews OR (ends_on IS NOT NULL AND renewal_term_months >= 1))');

        Schema::create('contract_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id');
            $table->unsignedSmallInteger('days_before');
            $table->date('remind_on');
            $table->timestamp('sent_at')->nullable();
            $table->unique(['contract_id', 'days_before']);
        });

        // The daily reminder job only ever looks for unsent reminders, so index just those.
        DB::statement('CREATE INDEX contract_reminders_unsent_index ON contract_reminders (remind_on) WHERE sent_at IS NULL');

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id');
            $table->foreignId('contract_id')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable();
            $table->string('file_path');
            $table->string('file_name');
            $table->string('file_mime_type', 100);
            $table->unsignedInteger('file_size');
            $table->timestamps();
            $table->index(['supplier_id', 'contract_id']);
            $table->index('contract_id');
            $table->index('uploaded_by_user_id');
        });
    }

    private function createRatingsAndSpend(): void
    {
        Schema::create('supplier_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id');
            $table->foreignId('rated_by_user_id')->nullable();
            $table->date('rated_on');
            $table->decimal('overall_score', 3, 2);
            $table->text('comment')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'rated_on', 'id']);
            $table->index('rated_by_user_id');
        });

        Schema::create('rating_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_rating_id');
            $table->foreignId('rating_criterion_id');
            $table->unsignedTinyInteger('score');
            $table->unique(['supplier_rating_id', 'rating_criterion_id']);
            $table->index('rating_criterion_id');
        });

        DB::statement('ALTER TABLE rating_scores ADD CONSTRAINT rating_scores_score_check CHECK (score BETWEEN 1 AND 5)');

        Schema::create('supplier_spends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id');
            $table->unsignedSmallInteger('year');
            $table->decimal('amount', 15, 2);
            $table->char('currency_code', 3);
            $table->timestamps();
            $table->unique(['supplier_id', 'year']);
        });
    }

    private function createComments(): void
    {
        Schema::create('comments', function (Blueprint $table) {
            $table->id();
            // An empty contract_id means the comment is about the supplier itself.
            $table->foreignId('supplier_id');
            $table->foreignId('contract_id')->nullable();
            // Users are deactivated, never deleted, so the author is always known.
            $table->foreignId('user_id');
            $table->text('body');
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
            $table->index(['supplier_id', 'created_at', 'id']);
            $table->index(['contract_id', 'created_at', 'id']);
            $table->index('user_id');
        });
    }

    private function makeNamesUniquePerCompany(): void
    {
        foreach (['categories', 'certificate_types', 'contract_types', 'rating_criteria'] as $table) {
            DB::statement("CREATE UNIQUE INDEX {$table}_name_unique ON {$table} (company_id, lower(name))");
        }

        DB::statement('ALTER TABLE suppliers ADD CONSTRAINT suppliers_supplier_number_unique UNIQUE (company_id, supplier_number)');
        DB::statement('ALTER TABLE suppliers ADD CONSTRAINT suppliers_country_code_business_id_unique UNIQUE (company_id, country_code, business_id)');
        // The supplier list is ordered by name within one company.
        DB::statement('CREATE INDEX suppliers_name_index ON suppliers (company_id, name)');
        DB::statement('ALTER TABLE contracts ADD CONSTRAINT contracts_contract_number_unique UNIQUE (company_id, contract_number)');
    }

    private function keepLinksInsideCompanies(): void
    {
        foreach (['category_supplier', 'contacts', 'certificates', 'contracts', 'documents', 'supplier_ratings', 'supplier_spends', 'comments'] as $table) {
            CompanyIsolation::linkWithinCompany($table, 'supplier_id', 'suppliers');
        }

        CompanyIsolation::linkWithinCompany('category_supplier', 'category_id', 'categories');
        CompanyIsolation::linkWithinCompany('certificates', 'certificate_type_id', 'certificate_types', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('certificate_reminders', 'certificate_id', 'certificates');
        CompanyIsolation::linkWithinCompany('contracts', 'contract_type_id', 'contract_types', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('contract_reminders', 'contract_id', 'contracts');
        CompanyIsolation::linkWithinCompany('documents', 'contract_id', 'contracts');
        CompanyIsolation::linkWithinCompany('comments', 'contract_id', 'contracts');
        CompanyIsolation::linkWithinCompany('rating_scores', 'supplier_rating_id', 'supplier_ratings');
        CompanyIsolation::linkWithinCompany('rating_scores', 'rating_criterion_id', 'rating_criteria', 'RESTRICT');

        CompanyIsolation::linkToMember('suppliers', 'responsible_user_id');
        CompanyIsolation::linkToMember('suppliers', 'risk_overridden_by_user_id');
        CompanyIsolation::linkToMember('contracts', 'owner_user_id');
        CompanyIsolation::linkToMember('documents', 'uploaded_by_user_id');
        CompanyIsolation::linkToMember('supplier_ratings', 'rated_by_user_id');
        CompanyIsolation::linkToMember('comments', 'user_id');
    }

    /**
     * The supplier and contract an audit entry belongs to, so a supplier's and a contract's history pages read
     * one index, and contract entries can be kept from people who may not see contract details. No foreign keys:
     * a deleted contract keeps its history.
     */
    private function addSuppliersToAuditEntries(): void
    {
        DB::statement('ALTER TABLE audit_entries ADD COLUMN supplier_id bigint, ADD COLUMN contract_id bigint');
        DB::statement('CREATE INDEX audit_entries_supplier_index ON audit_entries (company_id, supplier_id, id DESC) WHERE supplier_id IS NOT NULL');
        DB::statement('CREATE INDEX audit_entries_contract_index ON audit_entries (company_id, contract_id, id DESC) WHERE contract_id IS NOT NULL');
    }
};
