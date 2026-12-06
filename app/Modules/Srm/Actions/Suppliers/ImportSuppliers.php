<?php

namespace App\Modules\Srm\Actions\Suppliers;

use App\Audit\AuditDefinition;
use App\Audit\AuditLog;
use App\Companies\CurrentCompany;
use App\Modules\Srm\Audit\SupplierAuditKind;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\Import\PlannedSupplier;
use App\Modules\Srm\Suppliers\Import\SupplierImportPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Saves the suppliers of an import plan, all or nothing, into the current company.
 *
 * Suppliers and their contacts are inserted many rows at a time: saving 5,000 suppliers one by one through
 * the model took 10 to 14 seconds, close to PHP's time limit, against one to three seconds this way. That skips
 * model events, so this does what their listeners do (BelongsToCompany fills in the company; Audited records a
 * "created" entry for each supplier and contact, here many at a time), and SupplierImportRowsTest fails when a
 * new listener appears that would need the same. The import as a whole gets one entry of its own.
 */
class ImportSuppliers
{
    private const int ROWS_PER_INSERT = 500;

    public function __construct(
        private readonly CurrentCompany $currentCompany,
        private readonly AuditLog $auditLog,
    ) {}

    /**
     * @return int how many suppliers were added
     */
    public function handle(SupplierImportPlan $plan): int
    {
        if ($plan->suppliers === []) {
            return 0;
        }

        $companyId = $this->currentCompany->id() ?? throw new LogicException('Suppliers can only be imported inside a company.');
        $now = CarbonImmutable::now();

        DB::transaction(function () use ($plan, $companyId, $now): void {
            $newCategoryIds = $this->createCategories($plan->newCategories);
            $categoryNames = $this->existingCategoryNames($plan);
            $supplierIds = $this->newIds('suppliers', count($plan->suppliers));
            $contactIds = $this->newIds('contacts', count(array_filter($plan->suppliers, fn (PlannedSupplier $planned) => $planned->contact !== null)));
            $suppliers = $contacts = $categoryLinks = $supplierEntries = $contactEntries = [];
            $nextContact = 0;
            $supplierDefinition = Supplier::auditDefinition();
            $contactDefinition = Contact::auditDefinition();

            foreach ($plan->suppliers as $index => $planned) {
                $supplierId = $supplierIds[$index];
                $timestamps = ['company_id' => $companyId, 'created_at' => $now, 'updated_at' => $now];
                $suppliers[] = [...$planned->attributes, 'id' => $supplierId, ...$timestamps];
                $supplierEntries[] = $this->supplierEntry($supplierDefinition, $supplierId, $planned, [
                    ...array_map(fn (int $id) => $categoryNames[$id], $planned->categoryIds),
                    ...$planned->newCategories,
                ]);

                if ($planned->contact !== null) {
                    $contactId = $contactIds[$nextContact++];
                    $contacts[] = [...$planned->contact, 'id' => $contactId, 'supplier_id' => $supplierId, ...$timestamps];
                    $contactEntries[] = $this->contactEntry($contactDefinition, $contactId, $supplierId, $planned->contact);
                }

                foreach ($this->categoryIds($planned, $newCategoryIds) as $categoryId) {
                    $categoryLinks[] = ['supplier_id' => $supplierId, 'category_id' => $categoryId, 'company_id' => $companyId];
                }
            }

            $this->insertInChunks('suppliers', $suppliers);
            $this->insertInChunks('contacts', $contacts);
            $this->insertInChunks('category_supplier', $categoryLinks);

            // Apart, so each takes one insert per 500 rows like the rows themselves.
            $this->auditLog->recordMany($supplierEntries);
            $this->auditLog->recordMany($contactEntries);
            $this->auditLog->record(SupplierAuditKind::import(), 'imported', null, array_filter([
                'suppliers' => [null, count($suppliers)],
                'contacts' => $contacts === [] ? null : [null, count($contacts)],
                'new_categories' => $plan->newCategories === [] ? null : [null, $plan->newCategories],
            ]));
        });

        return count($plan->suppliers);
    }

    /**
     * Ids from the table's own sequence, taken in one query, so contacts, categories and audit entries can
     * point to rows inserted many at a time.
     *
     * @param  'suppliers'|'contacts'  $table
     * @return list<int>
     */
    private function newIds(string $table, int $count): array
    {
        return array_map(
            intval(...),
            array_column(DB::select("SELECT nextval(pg_get_serial_sequence('{$table}', 'id')) AS id FROM generate_series(1, ?)", [$count]), 'id'),
        );
    }

    /**
     * The names of the existing categories the plan uses, in one query.
     *
     * @return array<int, string>
     */
    private function existingCategoryNames(SupplierImportPlan $plan): array
    {
        $ids = array_values(array_unique(array_merge(...array_map(fn (PlannedSupplier $planned) => $planned->categoryIds, $plan->suppliers))));

        return Category::query()->whereKey($ids)->pluck('name', 'id')->all();
    }

    /**
     * The supplier's "created" entry, as the Audited trait would record it, with its categories.
     *
     * @param  AuditDefinition<Supplier>  $definition
     * @param  list<string>  $categoryNames
     * @return array{definition: AuditDefinition<*>, event: string, subject_id: int, changes: array<string, array{0: mixed, 1: mixed}|null>, context: array<string, int|null>, label: string}
     */
    private function supplierEntry(AuditDefinition $definition, int $supplierId, PlannedSupplier $planned, array $categoryNames): array
    {
        sort($categoryNames, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'definition' => $definition,
            'event' => 'created',
            'subject_id' => $supplierId,
            'changes' => [
                ...$this->auditLog->startingValues($definition, $planned->attributes),
                ...($categoryNames === [] ? [] : ['categories' => [null, $categoryNames]]),
            ],
            'context' => ['supplier_id' => $supplierId],
            'label' => (string) $planned->attributes['name'],
        ];
    }

    /**
     * @param  AuditDefinition<Contact>  $definition
     * @param  array<string, mixed>  $contact
     * @return array{definition: AuditDefinition<*>, event: string, subject_id: int, changes: array<string, array{0: mixed, 1: mixed}|null>, context: array<string, int|null>}
     */
    private function contactEntry(AuditDefinition $definition, int $contactId, int $supplierId, array $contact): array
    {
        return [
            'definition' => $definition,
            'event' => 'created',
            'subject_id' => $contactId,
            'changes' => $this->auditLog->startingValues($definition, $contact),
            'context' => ['supplier_id' => $supplierId],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows  all with the same columns
     */
    private function insertInChunks(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /**
     * Through the model, as there are only a few.
     *
     * @param  list<string>  $names
     * @return array<string, int> lowercased name => id
     */
    private function createCategories(array $names): array
    {
        $ids = [];

        foreach ($names as $name) {
            $ids[mb_strtolower($name)] = Category::create(['name' => $name])->id;
        }

        return $ids;
    }

    /**
     * @param  array<string, int>  $newCategoryIds
     * @return list<int>
     */
    private function categoryIds(PlannedSupplier $planned, array $newCategoryIds): array
    {
        return [
            ...$planned->categoryIds,
            ...array_map(fn (string $name) => $newCategoryIds[mb_strtolower($name)], $planned->newCategories),
        ];
    }
}
