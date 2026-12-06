<?php

namespace App\Modules\Srm\Audit;

use App\Audit\AuditDefinition;
use App\Audit\AuditEntry;
use App\Audit\AuditKind;
use App\Models\User;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contact;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Document;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierRating;
use App\Modules\Srm\Models\SupplierSpend;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Changes to suppliers and what belongs to them, and supplier imports. Everyone may see suppliers, so everyone
 * sees these entries, with the supplier page's own limits: entries about a contract (its comments, documents
 * and the contract itself, all with a contract_id) only for those who may see contract details, spend only for
 * those who may see spend, and imports only for those who may import.
 */
final class SupplierAuditKind implements AuditKind
{
    public const string IMPORT = 'srm.import';

    /**
     * One entry per import, as a whole; each supplier it adds has a "created" entry of its own.
     *
     * @return AuditDefinition<*>
     */
    public static function import(): AuditDefinition
    {
        return AuditDefinition::standalone(self::IMPORT, __('Supplier import'))
            ->number('suppliers', __('Suppliers added'))
            ->number('contacts', __('Contacts added'))
            ->list('new_categories', __('New categories'))
            ->event('imported', __('Imported'));
    }

    public function definitions(): array
    {
        return [
            Supplier::auditDefinition(),
            Contact::auditDefinition(),
            Certificate::auditDefinition(),
            Contract::auditDefinition(),
            Document::auditDefinition(),
            Comment::auditDefinition(),
            SupplierRating::auditDefinition(),
            SupplierSpend::auditDefinition(),
            self::import(),
        ];
    }

    /**
     * The person's role in this company as it is now, so the rule needs no join.
     */
    public function onlyVisibleTo(Builder $query, User $user): void
    {
        if (! $user->can('viewDetails', Contract::class)) {
            $query->whereNull('audit_entries.contract_id');
        }

        if (! $user->can('viewAny', SupplierSpend::class)) {
            $query->where('audit_entries.subject_type', '!=', SupplierSpend::auditDefinition()->subjectType);
        }

        if (! $user->can('create', Supplier::class)) {
            $query->where('audit_entries.subject_type', '!=', self::IMPORT);
        }
    }

    /**
     * The contract's page for entries about a contract, the supplier's page for the rest. A deleted contract
     * has no page, so its deletion leads to the supplier.
     */
    /**
     * The contract's page for an entry about a contract or something on it while the contract exists, else the
     * supplier's page: a deleted contract's old entries can't be changed to say so, so which contracts still
     * exist is looked up once for the whole page.
     */
    public function urls(Collection $entries): array
    {
        $contractIds = $entries->map(fn (AuditEntry $entry) => $entry->getAttribute('contract_id'))->filter()->unique()->values()->all();
        $existingContracts = $contractIds === [] ? [] : array_flip(Contract::query()->whereKey($contractIds)->pluck('id')->all());

        return $entries->mapWithKeys(function (AuditEntry $entry) use ($existingContracts): array {
            $supplierId = $entry->getAttribute('supplier_id');
            $contractId = $entry->getAttribute('contract_id');

            $url = match (true) {
                $supplierId === null => null,
                $contractId !== null && isset($existingContracts[$contractId]) => route('suppliers.contracts.show', [$supplierId, $contractId], absolute: false),
                default => route('suppliers.show', $supplierId, absolute: false),
            };

            return [$entry->id => $url];
        })->all();
    }
}
