<?php

use App\Companies\CompanyIsolation;
use App\Database\SquashedMigrations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Core's tables: accounts, companies and memberships, settings, API clients, notifications, list
 * columns and the audit log. Modules add their own columns to some of them in their own migrations.
 */
return new class extends Migration
{
    /** The migrations this one was squashed from; a database that ran them already has these tables. */
    private const array REPLACES = [
        '0001_01_01_000000_create_users_table',
        '0001_01_01_000001_create_cache_table',
        '0001_01_01_000002_create_jobs_table',
        '2024_01_01_000000_create_passkeys_table',
        '2025_08_14_170933_add_two_factor_columns_to_users_table',
        '2026_10_29_192753_add_role_and_deactivation_to_users_table',
        '2026_10_29_192754_create_invitation_tokens_table',
        '2026_10_29_201635_create_settings_table',
        '2026_11_07_110608_create_oauth_auth_codes_table',
        '2026_11_07_110609_create_oauth_access_tokens_table',
        '2026_11_07_110610_create_oauth_refresh_tokens_table',
        '2026_11_07_110611_create_oauth_clients_table',
        '2026_11_07_110612_create_oauth_device_codes_table',
        '2026_11_21_100000_create_companies_and_memberships',
        '2026_11_21_100010_create_notifications_table',
        '2026_11_21_100020_add_notification_email_choice',
        '2026_11_21_110000_move_invitations_to_memberships',
        '2026_11_22_100000_add_onboarding_to_companies',
        '2026_11_23_100000_add_account_security_to_users',
        '2026_11_29_120000_create_user_table_settings_table',
        '2026_12_06_100000_create_audit_entries_table',
        '2026_12_06_200000_allow_company_links_to_oauth_clients',
        '2026_12_07_100000_add_api_client_actor_to_audit_entries',
    ];

    public function up(): void
    {
        if (SquashedMigrations::alreadyRan(self::REPLACES)) {
            return;
        }

        $this->createFrameworkTables();
        $this->createCompanies();
        $this->createAccounts();
        $this->createMemberships();
        $this->createSettings();
        $this->createApiClients();
        $this->createNotifications();
        $this->createUserTableSettings();
        $this->createAuditLog();
    }

    public function down(): void
    {
        // A database the older migrations built keeps its tables: rolling back only removes this migration's record.
        if (SquashedMigrations::alreadyRan(self::REPLACES)) {
            return;
        }

        Schema::dropIfExists('audit_entries');
        DB::statement('DROP FUNCTION IF EXISTS audit_entries_refuse_change()');

        foreach ([
            'user_table_settings', 'notifications', 'oauth_device_codes', 'oauth_clients', 'oauth_refresh_tokens',
            'oauth_access_tokens', 'oauth_auth_codes', 'settings', 'memberships', 'passkeys', 'sessions',
            'password_reset_tokens', 'users', 'company_slugs', 'companies', 'failed_jobs', 'job_batches', 'jobs',
            'cache_locks', 'cache',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** Laravel's cache and queue tables. */
    private function createFrameworkTables(): void
    {
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->bigInteger('expiration')->index();
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->string('connection');
            $table->string('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
            $table->index(['connection', 'queue', 'failed_at']);
        });
    }

    private function createCompanies(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 40)->unique();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
            // Filled with made-up data for demos and trials; marked "Demo" wherever the company is named.
            $table->boolean('is_demo')->default(false);
            // When an admin hid the getting-started checklist; it stays hidden for the whole company.
            $table->timestamp('onboarding_hidden_at')->nullable();
            // When an admin's Home first found every step done. The checklist then stays away for good, even
            // if a step later looks open again (the only colleague leaves), and costs no queries.
            $table->timestamp('onboarding_completed_at')->nullable();
        });

        // Every address a company has ever had, its current one included. The primary key means an
        // address, once used, never goes to another company, so old links can't lead somewhere else.
        Schema::create('company_slugs', function (Blueprint $table) {
            $table->string('slug', 40)->primary();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index('company_id');
        });
    }

    /** One account per person, the same in every company they belong to. */
    private function createAccounts(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            // Empty until an invited person sets one.
            $table->string('password')->nullable();
            $table->rememberToken();
            $table->timestamps();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->boolean('is_platform_admin')->default(false);
            $table->foreignId('last_company_id')->nullable()->constrained('companies')->nullOnDelete();
            // Whether the person also gets their notifications by email (App\Enums\NotificationEmail). The same in every company.
            $table->string('notification_email', 10)->default('daily');
            // A new email address waits here until its owner opens the link sent to it, so nobody can
            // take over an address (and the invitations sent to it) by typing it into their profile.
            $table->string('pending_email')->nullable();
            // Goes up when the ways to sign in change (two-factor sign-in, passkeys); every session
            // signed in before then is ended (EndOutdatedSessions).
            $table->unsignedInteger('sign_in_version')->default(0);
        });

        DB::statement("ALTER TABLE users ADD CONSTRAINT users_notification_email_check CHECK (notification_email IN ('daily', 'off'))");

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });

        Schema::create('passkeys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('credential_id')->unique();
            $table->json('credential');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->index('user_id');
        });
    }

    /** A person's role in a company. Roles belong here: someone can be an admin in one company and a viewer in another. */
    private function createMemberships(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role', 20);
            // An invitation is a membership that hasn't been accepted yet (joined_at is null).
            $table->string('known_name')->nullable();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('invitation_token', 64)->nullable()->unique();
            $table->timestamp('invitation_sent_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamp('deactivated_at')->nullable();
            $table->timestamps();
            // Up to when the daily summary has covered this company's notifications for the person, so each
            // summary lists only what came after the last one, and nothing is listed twice.
            $table->timestamp('notifications_summarized_at')->nullable();
            // The address the company typed, so its list never shows an address the person changed to
            // later: that one belongs to their account, which the company doesn't see until they join.
            $table->string('known_email')->nullable();
            $table->unique(['company_id', 'user_id']);
            $table->index('user_id');
        });

        DB::statement("ALTER TABLE memberships ADD CONSTRAINT memberships_role_check CHECK (role IN ('admin', 'buyer', 'viewer'))");
    }

    private function createSettings(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 100);
            $table->text('value')->nullable();
            $table->timestamps();
        });

        CompanyIsolation::addCompanyColumn('settings');

        Schema::table('settings', function (Blueprint $table) {
            $table->primary(['company_id', 'key']);
        });

        CompanyIsolation::enable('settings');
    }

    /** Passport's tables, for other systems that read and write through the API. */
    private function createApiClients(): void
    {
        Schema::create('oauth_auth_codes', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->index();
            $table->foreignUuid('client_id');
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });

        Schema::create('oauth_access_tokens', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->foreignUuid('client_id')->index();
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });

        Schema::create('oauth_refresh_tokens', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->boolean('revoked');
            $table->dateTime('expires_at')->nullable();
        });

        // API clients belong to one company. The token endpoint looks clients up before any company
        // is known, so this table has no row-level security; the API sets the client's company instead.
        Schema::create('oauth_clients', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->nullableMorphs('owner');
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            // Passport treats a missing scope list as "every scope", so an empty list is the safe default.
            $table->json('scopes')->default('[]');
            $table->foreignId('responsible_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->index('company_id');
        });

        // Modules keep what an API client may read (the projects picked for it, for example) in tables that
        // link to the client within the company, so a client can't be linked to another company's records.
        CompanyIsolation::allowLinksTo('oauth_clients');

        Schema::create('oauth_device_codes', function (Blueprint $table) {
            $table->char('id', 80)->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->foreignUuid('client_id')->index();
            $table->char('user_code', 8)->unique();
            $table->text('scopes');
            $table->boolean('revoked');
            $table->dateTime('user_approved_at')->nullable();
            $table->dateTime('last_polled_at')->nullable();
            $table->dateTime('expires_at')->nullable();
        });
    }

    /**
     * In-app notifications of every module, in Laravel's own table layout plus the company. "type" holds the
     * kind (such as "package_assigned"), not a class name; App\Notifications\NotificationKinds knows which
     * module each kind belongs to. A module adds the columns its kinds need (projects add project_id).
     */
    private function createNotifications(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type', 50);
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->jsonb('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            // A person's notifications, newest first: the notifications page and the daily summary.
            $table->index(['notifiable_type', 'notifiable_id', 'created_at']);
        });

        // The unread count every page shows. Partial, so it stays small however many old notifications there are.
        DB::statement('CREATE INDEX notifications_unread_index ON notifications (notifiable_type, notifiable_id, type) WHERE read_at IS NULL');

        CompanyIsolation::addCompanyColumn('notifications');
        // Only people of the company are told about its work.
        CompanyIsolation::linkToMember('notifications', 'notifiable_id');
        CompanyIsolation::enable('notifications');
    }

    /**
     * A person's own choice of the columns a list table shows. It is the same in every company,
     * so there is no company_id: the rows hold no company data, only column names.
     */
    private function createUserTableSettings(): void
    {
        Schema::create('user_table_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('table_key', 60);
            $table->jsonb('hidden_columns');
            $table->timestamps();
            $table->unique(['user_id', 'table_key']);
        });
    }

    /**
     * The audit log: who changed which of the company's records, when, and from what to what (README "Audit log").
     * Entries are only ever added. A trigger refuses every UPDATE, DELETE and TRUNCATE, whoever runs it, so not
     * even a bug or a break-in through the app can rewrite history; a trigger, unlike a revoked right, can't be
     * undone by re-running docker/pgsql/app-role.sql, and only the table's owner could drop it.
     *
     * "subject_type" is a stable name such as "srm.supplier", never a class name. A module adds the columns its
     * history pages filter on (suppliers add supplier_id and contract_id, projects add project_id and package_id).
     * Those columns, like subject_id, have no foreign keys: the history outlives the records it describes.
     *
     * Changes made by another system through the API are recorded with the API client that made them. A client's
     * id is a UUID, so it gets its own column next to the person's. Revoked clients are kept, so their entries
     * keep their name.
     */
    private function createAuditLog(): void
    {
        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->string('actor_type', 16);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->uuid('actor_api_client_id')->nullable();
            $table->string('subject_type', 64);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('event', 32);
            $table->string('subject_label')->nullable();
            $table->jsonb('changes')->nullable();
            $table->uuid('request_id')->nullable();
            $table->timestamp('created_at');
        });

        CompanyIsolation::addCompanyColumn('audit_entries');
        CompanyIsolation::linkWithinCompany('audit_entries', 'actor_api_client_id', 'oauth_clients', 'RESTRICT');
        DB::statement("ALTER TABLE audit_entries ADD CONSTRAINT audit_entries_api_client_actor_check CHECK ((actor_type = 'api_client') = (actor_api_client_id IS NOT NULL))");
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
};
