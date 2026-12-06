<?php

namespace App\Modules\Srm\Actions\Suppliers;

use App\Audit\AuditLog;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;

/**
 * Saves a supplier filled from the form or the API, with its categories. A category sync changes no supplier
 * column, so the categories are handed to the audit log to record with the save, in one entry, and the supplier
 * counts as changed (updated_at), so systems syncing with updated_since see it.
 */
class SaveSupplier
{
    public function __construct(private readonly AuditLog $auditLog) {}

    /**
     * @param  Collection<int, Category>|null  $categories  the chosen categories, as the request's check that they
     *                                                      exist read them (id and name); null leaves them as they are
     */
    public function handle(Supplier $supplier, ?Collection $categories): Supplier
    {
        DB::transaction(function () use ($supplier, $categories): void {
            if ($categories === null) {
                $supplier->save();

                return;
            }

            $current = $this->currentCategories($supplier);
            $names = [array_values($current->all()), array_values($categories->pluck('name')->all())];

            if ($supplier->exists && $current->keys()->sort()->values()->all() !== collect($categories->modelKeys())->sort()->values()->all()) {
                $supplier->updated_at = $supplier->freshTimestamp();
            }

            $this->auditLog->withListChanges($supplier, ['categories' => $names], function () use ($supplier, $current, $categories): void {
                $supplier->save();
                $this->replaceCategories($supplier, $current, $categories);
            });
        });

        return $supplier;
    }

    /**
     * A saved supplier is locked first: two saves at once (two workers of one system) wait for each other, so the
     * second reads the first's categories, adds none twice and records the right "before" list.
     *
     * @return BaseCollection<int, string> names by id
     */
    private function currentCategories(Supplier $supplier): BaseCollection
    {
        if (! $supplier->exists) {
            return collect();
        }

        Supplier::query()->whereKey($supplier->getKey())->lockForUpdate()->value('id');

        return $supplier->categories()->pluck('categories.name', 'categories.id');
    }

    /**
     * Like sync(), which inserts one row per added category: here the added ones go in one insert.
     *
     * @param  BaseCollection<int, string>  $current  names by id
     * @param  Collection<int, Category>  $chosen
     */
    private function replaceCategories(Supplier $supplier, BaseCollection $current, Collection $chosen): void
    {
        $removed = array_values(array_diff($current->keys()->all(), $chosen->modelKeys()));
        $added = array_values(array_diff($chosen->modelKeys(), $current->keys()->all()));

        // detach() with no ids would take every category away.
        if ($removed !== []) {
            $supplier->categories()->detach($removed);
        }

        if ($added !== []) {
            $supplier->categories()->attach($added);
        }
    }
}
