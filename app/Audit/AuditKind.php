<?php

namespace App\Audit;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A group of audit subject types that a module records, registered in AuditKinds, with one rule for who may see
 * them. Core shows the company log and every history page through it, without knowing the module's code.
 */
interface AuditKind
{
    /**
     * The definitions of this kind's subject types. Built on each call, so their labels follow the language.
     *
     * @return list<AuditDefinition<*>>
     */
    public function definitions(): array;

    /**
     * Narrows a query of this kind's entries to those the person may see now, inside the current company: the
     * same people who may see the records on their own pages (contract details only for buyers and admins,
     * projects only for their members). Use only SQL, the entry's columns and the person.
     *
     * @param  Builder<AuditEntry>  $query
     */
    public function onlyVisibleTo(Builder $query, User $user): void;

    /**
     * Where each entry's record can be seen, as a path inside the current company, or null when there is no page
     * (a deleted record, a setting), by entry id. Called once per page with all of this kind's entries there,
     * so a kind that must check what still exists does it in one query. Only for entries the person may see;
     * the page checks access again.
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @return array<int, string|null>
     */
    public function urls(Collection $entries): array;
}
