<?php

use App\Companies\CompanyIsolation;
use App\Database\SquashedMigrations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The project tables. Every one belongs to a company: its rows are only visible to that company
 * (row-level security), project codes are unique per company, links between rows stay inside it, and
 * every person a row names must belong to the company.
 */
return new class extends Migration
{
    /** The migrations this one was squashed from; a database that ran them already has these tables. */
    private const array REPLACES = [
        '2026_11_07_100000_create_projects_table',
        '2026_11_07_200000_create_packages_table',
        '2026_11_08_100000_create_milestones_tables',
        '2026_11_09_100000_add_risk_flag_to_packages_table',
        '2026_11_09_200100_add_notification_days_to_users_table',
        '2026_11_09_300000_add_risk_checker_tables',
        '2026_11_21_100200_add_companies_to_project_tables',
        '2026_11_21_100300_add_projects_to_notifications_table',
        '2026_12_06_100200_add_projects_to_audit_entries_table',
        '2026_12_06_200100_create_api_client_projects_table',
    ];

    /** Parents first, so the tables they link to already allow company links. */
    private const array TABLES = [
        'projects', 'project_members', 'project_categories', 'project_milestones', 'packages',
        'package_milestones', 'sent_reminders',
    ];

    public function up(): void
    {
        if (SquashedMigrations::alreadyRan(self::REPLACES)) {
            return;
        }

        $this->createProjects();
        $this->createPackages();
        $this->createMilestones();
        $this->createSentReminders();

        foreach (self::TABLES as $table) {
            CompanyIsolation::addCompanyColumn($table);
        }

        // Codes are part of package numbers, so "p100" and "P100" must not both exist.
        DB::statement('CREATE UNIQUE INDEX projects_code_unique ON projects (company_id, lower(code))');

        foreach (['projects', 'project_categories', 'project_milestones', 'packages'] as $table) {
            CompanyIsolation::allowLinksTo($table);
        }

        $this->keepLinksInsideCompanies();

        foreach (self::TABLES as $table) {
            CompanyIsolation::enable($table);
        }

        $this->addNotificationDaysToUsers();
        $this->addProjectsToNotifications();
        $this->addProjectsToAuditEntries();
        $this->createApiClientProjects();
    }

    public function down(): void
    {
        // A database the older migrations built keeps its tables: rolling back only removes this migration's record.
        if (SquashedMigrations::alreadyRan(self::REPLACES)) {
            return;
        }

        Schema::dropIfExists('api_client_projects');
        DB::statement('ALTER TABLE audit_entries DROP COLUMN project_id, DROP COLUMN package_id');
        DB::statement('ALTER TABLE notifications DROP COLUMN project_id');
        DB::statement('ALTER TABLE users DROP COLUMN notification_days');

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createProjects(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('code', 10);
            $table->text('description')->nullable();
            $table->smallInteger('risk_amber_days');
            $table->smallInteger('risk_red_days');
            $table->string('number_prefix', 10)->nullable();
            $table->boolean('number_includes_project_code')->default(true);
            $table->boolean('number_includes_category')->default(true);
            $table->string('number_separator', 20)->default('hyphen');
            $table->smallInteger('number_padding')->default(4);
            $table->integer('number_start')->default(1);
            $table->string('sub_number_separator', 20)->default('dot');
            $table->smallInteger('sub_number_padding')->default(2);
            $table->timestamps();
            // The highest running number ever given, so numbers are never reused.
            $table->integer('last_package_number')->nullable();
        });

        DB::statement('ALTER TABLE projects ADD CONSTRAINT projects_risk_days_check CHECK (risk_amber_days > risk_red_days)');
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_number_separator_check CHECK (number_separator IN ('hyphen', 'dot', 'slash', 'underscore', 'none'))");
        DB::statement("ALTER TABLE projects ADD CONSTRAINT projects_sub_number_separator_check CHECK (sub_number_separator IN ('hyphen', 'dot', 'slash', 'underscore'))");
        DB::statement('ALTER TABLE projects ADD CONSTRAINT projects_number_padding_check CHECK (number_padding BETWEEN 1 AND 8 AND sub_number_padding BETWEEN 1 AND 4)');
        DB::statement('ALTER TABLE projects ADD CONSTRAINT projects_number_start_check CHECK (number_start BETWEEN 1 AND 999999)');

        Schema::create('project_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id');
            $table->foreignId('user_id');
            $table->string('role', 20);
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
            // Finds the projects a person belongs to, which every project list filters on.
            $table->index(['user_id', 'project_id']);
        });

        DB::statement("ALTER TABLE project_members ADD CONSTRAINT project_members_role_check CHECK (role IN ('project_manager', 'buyer', 'package_owner', 'viewer'))");

        Schema::create('project_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id');
            $table->string('code', 10);
            $table->string('name', 100);
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX project_categories_code_unique ON project_categories (project_id, lower(code))');
    }

    private function createPackages(): void
    {
        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id');
            $table->foreignId('parent_id')->nullable();
            $table->text('number');
            // The highest sub-number ever given under this package, so sub-numbers are never reused either.
            $table->integer('last_sub_number')->default(0);
            $table->foreignId('category_id')->nullable();
            $table->string('title', 200);
            $table->text('description')->nullable();
            $table->foreignId('owner_id')->nullable();
            $table->foreignId('buyer_id')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('purchase_type', 20)->nullable();
            $table->decimal('quantity', 14, 3)->nullable();
            $table->string('unit', 20)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index('parent_id');
            $table->index('category_id');
        });

        // The running number followed by each sub-number, such as {7,1,3} for P100-ELE-0007.01.03.
        // Sorting by it lists every package right after its parent, with numbers compared as numbers,
        // and the unique index makes it impossible for two packages to get the same number.
        DB::statement('ALTER TABLE packages ADD COLUMN number_path integer[] NOT NULL');

        Schema::table('packages', function (Blueprint $table) {
            // Someone marked the package as high risk by hand, and why. See App\Modules\Ppr\Risk\PackageRisk.
            $table->text('risk_flag_reason')->nullable();
            // Users are deactivated, never deleted, so who flagged it stays known.
            $table->foreignId('risk_flagged_by_id')->nullable();
            $table->timestamp('risk_flagged_at')->nullable();
            // The risk level people were last told about, so the checker notices a change. NULL until the
            // package is first checked; that first check only stores the level. Never shown on a page.
            $table->string('notified_risk_level')->nullable();
        });

        DB::statement('CREATE UNIQUE INDEX packages_number_path_unique ON packages (project_id, number_path)');
        DB::statement('CREATE INDEX packages_project_number_index ON packages (project_id, number)');
        DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_status_check CHECK (status IN ('draft', 'planned', 'tendering', 'ordered', 'delivered', 'closed', 'cancelled'))");
        DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_purchase_type_check CHECK (purchase_type IN ('equipment', 'material', 'service', 'subcontract'))");
        DB::statement('ALTER TABLE packages ADD CONSTRAINT packages_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE packages ADD CONSTRAINT packages_parent_check CHECK (parent_id <> id)');
        DB::statement('ALTER TABLE packages ADD CONSTRAINT packages_risk_flag_check CHECK ((risk_flag_reason IS NULL) = (risk_flagged_at IS NULL))');
        DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_notified_risk_level_check CHECK (notified_risk_level IN ('none', 'amber', 'red'))");
    }

    /** A project's own milestones, and each package's dates for them. A new project gets its list from AddDefaultMilestones. */
    private function createMilestones(): void
    {
        Schema::create('project_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id');
            $table->string('name', 100);
            $table->smallInteger('position');
            // The milestone whose planned date is when the project needs the package, such as "Required on site".
            // Lead times count back from it to give the latest safe date of every earlier milestone.
            $table->boolean('is_need_date')->default(false);
            $table->timestamps();
            $table->index(['project_id', 'position']);
        });

        DB::statement('CREATE UNIQUE INDEX project_milestones_name_unique ON project_milestones (project_id, lower(name))');
        DB::statement('CREATE UNIQUE INDEX project_milestones_need_date_unique ON project_milestones (project_id) WHERE is_need_date');
        DB::statement('ALTER TABLE project_milestones ADD CONSTRAINT project_milestones_position_check CHECK (position >= 0)');

        Schema::create('package_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_id');
            $table->foreignId('project_milestone_id');
            $table->date('planned_date')->nullable();
            $table->date('forecast_date')->nullable();
            $table->date('actual_date')->nullable();
            // Calendar days from the previous milestone to this one.
            $table->smallInteger('lead_days')->nullable();
            $table->timestamps();
            $table->unique(['package_id', 'project_milestone_id']);
            $table->index('project_milestone_id');
        });

        DB::statement('ALTER TABLE package_milestones ADD CONSTRAINT package_milestones_lead_days_check CHECK (lead_days BETWEEN 0 AND 3650)');
    }

    /** One row per date reminder sent, so each is sent only once. A moved date is a new due date and gets its own. */
    private function createSentReminders(): void
    {
        Schema::create('sent_reminders', function (Blueprint $table) {
            $table->id();
            // Users are deactivated and packages are never deleted, so their rows stay.
            $table->foreignId('user_id');
            $table->foreignId('package_id');
            // Milestones can be removed, and their reminders go with them.
            $table->foreignId('project_milestone_id');
            $table->string('kind');
            $table->date('due_date');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'package_id', 'project_milestone_id', 'kind', 'due_date']);
            // For removing a milestone's reminders and for looking up a package's.
            $table->index('project_milestone_id');
            $table->index('package_id');
        });

        DB::statement("ALTER TABLE sent_reminders ADD CONSTRAINT sent_reminders_kind_check CHECK (kind IN ('coming_up', 'overdue'))");
    }

    private function keepLinksInsideCompanies(): void
    {
        CompanyIsolation::linkWithinCompany('project_members', 'project_id', 'projects');
        CompanyIsolation::linkWithinCompany('project_categories', 'project_id', 'projects');
        CompanyIsolation::linkWithinCompany('project_milestones', 'project_id', 'projects');
        CompanyIsolation::linkWithinCompany('packages', 'project_id', 'projects', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('packages', 'parent_id', 'packages', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('packages', 'category_id', 'project_categories', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('package_milestones', 'package_id', 'packages');
        CompanyIsolation::linkWithinCompany('package_milestones', 'project_milestone_id', 'project_milestones');
        CompanyIsolation::linkWithinCompany('sent_reminders', 'package_id', 'packages', 'RESTRICT');
        CompanyIsolation::linkWithinCompany('sent_reminders', 'project_milestone_id', 'project_milestones');

        CompanyIsolation::linkToMember('project_members', 'user_id');
        CompanyIsolation::linkToMember('packages', 'owner_id');
        CompanyIsolation::linkToMember('packages', 'buyer_id');
        CompanyIsolation::linkToMember('packages', 'risk_flagged_by_id');
        CompanyIsolation::linkToMember('sent_reminders', 'user_id');
    }

    /** How many days ahead a person is reminded of a package's coming dates; 0 turns the reminders off. */
    private function addNotificationDaysToUsers(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('notification_days')->default(7);
        });

        DB::statement('ALTER TABLE users ADD CONSTRAINT users_notification_days_check CHECK (notification_days BETWEEN 0 AND 90)');
    }

    /**
     * Project notifications name their project in a real column, not only in the data, so hiding the
     * notifications of projects a person has left can use an index. Other modules' notifications leave it empty.
     */
    private function addProjectsToNotifications(): void
    {
        DB::statement('ALTER TABLE notifications ADD COLUMN project_id bigint');
        CompanyIsolation::linkWithinCompany('notifications', 'project_id', 'projects');
        DB::statement('CREATE INDEX notifications_project_id_index ON notifications (company_id, project_id) WHERE project_id IS NOT NULL');
    }

    /**
     * The project and package an audit entry belongs to, so the project's and a package's history pages read
     * one index, and entries of projects a person can't see stay hidden from them. No foreign keys: packages are
     * never deleted, but the history must not depend on that.
     */
    private function addProjectsToAuditEntries(): void
    {
        DB::statement('ALTER TABLE audit_entries ADD COLUMN project_id bigint, ADD COLUMN package_id bigint');
        DB::statement('CREATE INDEX audit_entries_project_index ON audit_entries (company_id, project_id, id DESC) WHERE project_id IS NOT NULL');
        DB::statement('CREATE INDEX audit_entries_package_index ON audit_entries (company_id, package_id, id DESC) WHERE package_id IS NOT NULL');
    }

    /**
     * The projects an admin picked for each API client with "Read projects". A client reads no project
     * that isn't here. Both links stay within the company.
     */
    private function createApiClientProjects(): void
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
};
