<?php

namespace Tests\Feature\Audit;

use App\Audit\AuditActor;
use App\Audit\AuditDefinition;
use App\Audit\AuditEntry;
use App\Audit\AuditLog;
use App\Companies\CurrentCompany;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Concerns\RefreshDatabase;
use Tests\Feature\Audit\Fixtures\AuditedCategory;
use Tests\TestCase;

/**
 * The audit log records who changed what, from what to what; it never keeps private values and can't be
 * rewritten (README "Audit log").
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        AuditedCategory::$nameIsPrivate = false;
        AuditedCategory::$supplierId = 7;

        parent::tearDown();
    }

    public function test_creating_a_record_keeps_its_starting_values_the_person_and_the_request()
    {
        $buyer = User::factory()->buyer()->create();
        $this->actingAs($buyer);
        Context::add('request_id', '0b3c9b8e-62a4-4a8e-9d43-3f1d8f2f6b11');

        $category = AuditedCategory::query()->create(['name' => 'Steel']);

        $entry = AuditEntry::query()->sole();
        $this->assertSame([
            'company_id' => $this->company->id,
            'actor_type' => 'user',
            'actor_user_id' => $buyer->id,
            'subject_type' => 'test.category',
            'subject_id' => $category->id,
            'event' => 'created',
            'subject_label' => 'Steel',
            'changes' => ['name' => [null, 'Steel']],
            'request_id' => '0b3c9b8e-62a4-4a8e-9d43-3f1d8f2f6b11',
        ], $entry->only(['company_id', 'actor_type', 'actor_user_id', 'subject_type', 'subject_id', 'event', 'subject_label', 'changes', 'request_id']));
        $this->assertSame(7, $entry->getAttribute('supplier_id'));
    }

    public function test_an_id_a_form_sent_as_text_places_the_entry_on_its_history()
    {
        AuditedCategory::$supplierId = '42';

        AuditedCategory::query()->create(['name' => 'Steel']);

        $this->assertSame(42, AuditEntry::query()->sole()->getAttribute('supplier_id'));
    }

    public function test_an_update_keeps_the_old_and_new_values_of_the_recorded_fields_only()
    {
        $category = $this->withoutAudit(fn () => AuditedCategory::query()->create(['name' => 'Steel']));

        $category->update(['name' => 'Stainless steel']);
        $category->touch();
        $category->save();

        $entry = AuditEntry::query()->sole();
        $this->assertSame('updated', $entry->event);
        $this->assertSame(['name' => ['Steel', 'Stainless steel']], $entry->changes);
        $this->assertSame('Stainless steel', $entry->subject_label);
    }

    public function test_a_deletion_keeps_the_records_name()
    {
        $category = $this->withoutAudit(fn () => AuditedCategory::query()->create(['name' => 'Steel']));

        $category->delete();

        $entry = AuditEntry::query()->sole();
        $this->assertSame(['deleted', 'Steel', null], [$entry->event, $entry->subject_label, $entry->changes]);
    }

    public function test_a_private_field_is_recorded_as_changed_without_its_values()
    {
        AuditedCategory::$nameIsPrivate = true;
        $category = AuditedCategory::query()->create(['name' => 'Jane Doe']);
        $category->update(['name' => 'Jane Roe']);

        $this->assertSame([['name' => null], ['name' => null]], AuditEntry::query()->orderBy('id')->pluck('changes')->all());

        // Even when the code recording it passes the values.
        app(AuditLog::class)->record(AuditedCategory::auditDefinition(), 'updated', $category->id, ['name' => ['Jane Roe', 'J. Roe']]);

        $this->assertSame(['name' => null], AuditEntry::query()->latest('id')->first()?->changes);
        $this->assertSame(0, DB::table('audit_entries')->whereRaw("changes::text like '%Roe%'")->count());
    }

    public function test_only_fields_of_the_definition_can_be_recorded()
    {
        $this->expectException(LogicException::class);

        app(AuditLog::class)->record(AuditedCategory::auditDefinition(), 'updated', 1, ['email' => ['a', 'b']]);
    }

    public function test_a_state_column_gives_its_own_event()
    {
        $definition = AuditDefinition::standalone('test.thing', 'Thing')->dateTime('archived_at', 'Archived')->stateColumn('archived_at', 'archived', 'restored');
        $model = new class extends AuditedCategory
        {
            public static AuditDefinition $definitionUsed;

            public static function auditDefinition(): AuditDefinition
            {
                return self::$definitionUsed;
            }
        };
        $model::$definitionUsed = $definition;
        $model->forceFill(['id' => 5, 'name' => 'x', 'archived_at' => null])->syncOriginal();
        $model->forceFill(['archived_at' => '2026-12-06 10:00:00'])->syncChanges();

        app(AuditLog::class)->recordModel('updated', $model);

        $entry = AuditEntry::query()->sole();
        $this->assertSame('archived', $entry->event);
        $this->assertSame(['archived_at' => [null, '2026-12-06T10:00:00+00:00']], $entry->changes);
    }

    public function test_work_nobody_is_signed_in_for_is_the_systems_and_platform_work_says_so()
    {
        $platformAdmin = User::factory()->create();

        AuditedCategory::query()->create(['name' => 'Steel']);
        app(AuditLog::class)->actingAs(AuditActor::platform($platformAdmin), fn () => AuditedCategory::query()->create(['name' => 'Wood']));
        AuditedCategory::query()->create(['name' => 'Glass']);

        $this->assertSame(
            [['system', null], ['platform', $platformAdmin->id], ['system', null]],
            AuditEntry::query()->orderBy('id')->get()->map(fn (AuditEntry $entry) => [$entry->actor_type, $entry->actor_user_id])->all(),
        );
    }

    public function test_nothing_is_recorded_while_paused()
    {
        $this->withoutAudit(fn () => AuditedCategory::query()->create(['name' => 'Steel']));

        $this->assertSame(0, AuditEntry::query()->count());
    }

    public function test_many_entries_are_written_together_with_their_history_columns()
    {
        $definition = AuditedCategory::auditDefinition();
        $entries = array_map(fn (int $i) => [
            'definition' => $definition,
            'event' => 'created',
            'subject_id' => $i,
            'changes' => ['name' => [null, "Category {$i}"]],
            'context' => ['supplier_id' => $i],
            'label' => "Category {$i}",
        ], range(1, 1200));

        DB::enableQueryLog();
        app(AuditLog::class)->recordMany($entries);

        $this->assertCount(3, DB::getQueryLog());
        $this->assertSame(1200, AuditEntry::query()->count());
        $this->assertSame(1200, AuditEntry::query()->where('supplier_id', 1200)->sole()->subject_id);
    }

    public function test_entries_are_recorded_only_inside_a_company()
    {
        app(CurrentCompany::class)->clear();

        $this->expectException(LogicException::class);

        app(AuditLog::class)->record(AuditedCategory::auditDefinition(), 'deleted', 1);
    }

    public function test_a_model_saved_with_no_company_open_is_recorded_in_its_own_company()
    {
        $category = $this->withoutAudit(fn () => AuditedCategory::query()->create(['name' => 'Steel']));
        app(CurrentCompany::class)->clear();

        $category->update(['name' => 'Iron']);

        $this->assertNull(app(CurrentCompany::class)->id(), 'The company is opened for the insert only.');
        $this->enterCompany($this->company);
        $this->assertSame(['name' => ['Steel', 'Iron']], AuditEntry::query()->sole()->changes);
    }

    public function test_the_database_refuses_to_change_or_delete_entries()
    {
        AuditedCategory::query()->create(['name' => 'Steel']);

        foreach ([
            fn () => DB::table('audit_entries')->update(['event' => 'deleted']),
            fn () => DB::table('audit_entries')->delete(),
            fn () => DB::statement('TRUNCATE audit_entries'),
        ] as $attempt) {
            try {
                DB::transaction($attempt);
                $this->fail('The change went through.');
            } catch (QueryException $refused) {
                // TRUNCATE is refused before the trigger: the app's user never had the right.
                $this->assertMatchesRegularExpression('/never changed or deleted|permission denied/', $refused->getMessage());
            }
        }

        $this->assertSame('created', AuditEntry::query()->sole()->event);
    }

    public function test_the_model_refuses_too()
    {
        AuditedCategory::query()->create(['name' => 'Steel']);
        $entry = AuditEntry::query()->sole();

        $this->expectException(LogicException::class);

        $entry->forceFill(['event' => 'deleted'])->save();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withoutAudit(callable $callback): mixed
    {
        return app(AuditLog::class)->withoutRecording($callback(...));
    }
}
