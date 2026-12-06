<?php

namespace App\Audit;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

/**
 * Every kind of audit entry, registered by Core and the modules while they boot. An entry is shown only when
 * its subject type belongs to a registered kind and that kind's rule lets the person see it, so entries of a
 * module that is gone, or of records a person may not see, never show.
 */
final class AuditKinds
{
    /** @var list<AuditKind> */
    private array $kinds = [];

    public function register(AuditKind $kind): void
    {
        $this->kinds[] = $kind;
    }

    /**
     * Each subject type's kind, checked to be registered only once.
     *
     * @return array<string, AuditKind>
     */
    public function bySubjectType(): array
    {
        $byType = [];

        foreach ($this->kinds as $kind) {
            foreach ($kind->definitions() as $definition) {
                if (isset($byType[$definition->subjectType])) {
                    throw new InvalidArgumentException("Audit subject type [{$definition->subjectType}] is registered twice.");
                }

                $byType[$definition->subjectType] = $kind;
            }
        }

        return $byType;
    }

    /**
     * Every registered definition, by subject type.
     *
     * @return array<string, AuditDefinition<*>>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->kinds as $kind) {
            foreach ($kind->definitions() as $definition) {
                $definitions[$definition->subjectType] = $definition;
            }
        }

        return $definitions;
    }

    public function kindOf(string $subjectType): ?AuditKind
    {
        return $this->bySubjectType()[$subjectType] ?? null;
    }

    /**
     * Keeps the entries of registered kinds that the person may see: one OR per kind, so it stays one query
     * however many modules there are.
     *
     * When no kind hides anything from the person (a company admin), the query is left alone: a condition on
     * subject_type, however loose, makes PostgreSQL read and sort the whole log instead of walking its newest
     * entries by index, and the log only grows. Entries of kinds nobody registers are then left out when they
     * are described (AuditTrail::describe()), so they still never show.
     *
     * @param  Builder<AuditEntry>  $query
     */
    public function onlyVisibleTo(Builder $query, User $user): void
    {
        if ($this->kinds !== [] && ! $this->anyHidesFrom($user)) {
            return;
        }

        $query->where(function (Builder $visible) use ($user): void {
            // No kinds means nothing is visible, never everything.
            $visible->whereRaw('false');

            foreach ($this->kinds as $kind) {
                $types = array_map(fn (AuditDefinition $definition) => $definition->subjectType, $kind->definitions());

                $visible->orWhere(function (Builder $ofKind) use ($kind, $types, $user): void {
                    $ofKind->whereIn('audit_entries.subject_type', $types);
                    $kind->onlyVisibleTo($ofKind, $user);
                });
            }
        });
    }

    /**
     * Whether any kind's rule adds a condition for this person: tried on an empty query, so the rule itself is
     * the only place that decides.
     */
    private function anyHidesFrom(User $user): bool
    {
        foreach ($this->kinds as $kind) {
            $probe = AuditEntry::query();
            $kind->onlyVisibleTo($probe, $user);

            if ($probe->getQuery()->wheres !== []) {
                return true;
            }
        }

        return false;
    }
}
