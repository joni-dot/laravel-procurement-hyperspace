<?php

namespace Tests\Feature\Audit;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\AuditField;
use App\Audit\AuditKinds;
use App\Audit\HasAuditDefinition;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Nothing slips out of the audit log unnoticed: every table with company rows is recorded by a registered
 * definition or left out here with the reason, and every column of a recorded model is a field or ignored on
 * purpose. A new table or column fails here until someone decides, and a field named like a secret (a token, a
 * key, a password) fails until it is ignored.
 */
class AuditCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** Tables recorded through another record's definition, or not a company's own changes. */
    private const array NOT_RECORDED = [
        'audit_entries' => 'the log itself',
        'notifications' => 'messages to people, not records',
        'sent_reminders' => 'bookkeeping of the date reminders sent, so each is sent once',
        'settings' => 'recorded by each module\'s settings form (srm.settings, ppr.settings)',
        'category_supplier' => 'recorded as the supplier\'s categories',
        'certificate_reminders' => 'recorded as the certificate\'s reminder days; the dates and sent times are worked out and bookkeeping',
        'contract_reminders' => 'recorded as the contract\'s reminder days; the dates and sent times are worked out and bookkeeping',
        'rating_scores' => 'recorded as the rating\'s scores',
        'company_slugs' => 'recorded as the company\'s address (core.company)',
        'api_client_projects' => 'recorded as the API client\'s projects (core.api_client)',
    ];

    /** Columns no definition needs to list. */
    private const array BOOKKEEPING_COLUMNS = ['id', 'company_id', 'created_at', 'updated_at'];

    /** Words in a column name that mark a secret: such a column is ignore()d, or at most private(). */
    private const array SECRET_WORDS = ['secret', 'token', 'password', 'passcode', 'key', 'hash', 'salt', 'otp', 'credential', 'credentials'];

    public function test_every_table_with_company_rows_is_recorded_or_left_out_on_purpose()
    {
        $recorded = array_map(fn (AuditDefinition $definition) => $this->tableOf($definition), array_values(array_filter(
            app(AuditKinds::class)->definitions(),
            fn (AuditDefinition $definition) => $definition->model !== null,
        )));

        $companyTables = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('column_name', 'company_id')
            ->pluck('table_name')
            ->all();

        $unaccounted = array_diff($companyTables, $recorded, array_keys(self::NOT_RECORDED));

        $this->assertSame([], array_values($unaccounted), 'Record these tables in an audit definition, or add them to NOT_RECORDED with the reason.');
    }

    public function test_every_column_of_a_recorded_model_is_a_field_or_ignored_on_purpose()
    {
        foreach (app(AuditKinds::class)->definitions() as $definition) {
            if ($definition->model === null) {
                continue;
            }

            $this->assertContains(Audited::class, class_uses_recursive($definition->model), "{$definition->model} needs the Audited trait.");
            $this->assertTrue(is_a($definition->model, HasAuditDefinition::class, true));

            $columns = Schema::getColumnListing($this->tableOf($definition));
            $decided = [...array_keys($definition->fields()), ...$definition->ignored(), ...self::BOOKKEEPING_COLUMNS];

            $this->assertSame([], array_values(array_diff($columns, $decided)), "Record these columns of {$definition->subjectType} with a field, or ignore() them.");
            $this->assertSame([], array_values(array_diff(
                array_keys(array_filter($definition->fields(), fn ($field) => $field->type->value !== 'list')),
                $columns,
            )), "These fields of {$definition->subjectType} are not columns.");
        }
    }

    public function test_no_field_that_looks_secret_keeps_its_value()
    {
        foreach (app(AuditKinds::class)->definitions() as $definition) {
            $this->assertSame([], $this->secretFieldsWithValues($definition), "Ignore these fields of {$definition->subjectType}: they look secret.");
        }
    }

    public function test_the_secret_check_catches_a_secret_recorded_with_its_value()
    {
        $definition = AuditDefinition::standalone('test.webhook', 'Webhook')
            ->text('url', 'Address')
            ->text('webhook_secret', 'Secret')
            ->text('signingKey', 'Signing key')
            ->private('api_token', 'Token')
            ->text('monkey_count', 'Monkeys');

        $this->assertSame(['webhook_secret', 'signingKey'], $this->secretFieldsWithValues($definition));
    }

    /**
     * The fields whose names contain a secret word and whose values the log would keep.
     *
     * @param  AuditDefinition<*>  $definition
     * @return list<string>
     */
    private function secretFieldsWithValues(AuditDefinition $definition): array
    {
        $secret = array_filter($definition->fields(), fn (AuditField $field) => ! $field->isPrivate()
            && array_intersect(explode('_', Str::snake($field->name)), self::SECRET_WORDS) !== []);

        return array_keys($secret);
    }

    private function tableOf(AuditDefinition $definition): string
    {
        /** @var class-string<Model> $model */
        $model = $definition->model;

        return (new $model)->getTable();
    }
}
