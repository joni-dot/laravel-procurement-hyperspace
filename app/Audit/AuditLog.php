<?php

namespace App\Audit;

use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes the audit log (README "Audit log"). Models with the Audited trait are recorded when they save; code
 * that changes records without a model save (a pivot sync, a bulk insert or update) records them itself with
 * record() or recordMany().
 *
 * An entry is written on the same database connection as the change, so inside the change's transaction a
 * change can't happen without its entry. Entries go into the current company and are never changed afterwards
 * (the table refuses it).
 *
 * The actor is the signed-in person, or the system when nobody is (timed jobs). Platform actions on a company
 * run inside actingAs(AuditActor::platform(...)), API requests inside actingAs(AuditActor::apiClient(...)). Bound per request and per job (scoped), and every override is
 * undone when its callback ends, so nothing carries over to the next request.
 */
final class AuditLog
{
    private ?AuditActor $actor = null;

    private int $paused = 0;

    /** @var array<int, array<string, array{0: list<string>|null, 1: list<string>|null}>> list changes waiting for a model's entry, by object id */
    private array $listChanges = [];

    public function __construct(private readonly CurrentCompany $currentCompany) {}

    /**
     * Records what a saved model's event changed. Called by the Audited trait.
     *
     * @param  'created'|'updated'|'deleted'  $event
     */
    public function recordModel(string $event, Model&HasAuditDefinition $model): void
    {
        if ($this->paused > 0) {
            return;
        }

        $definition = $model::auditDefinition();
        $changes = match ($event) {
            'created' => $this->initialValues($definition, $model),
            'updated' => $this->changedValues($definition, $model),
            'deleted' => [],
        };

        if ($event !== 'deleted') {
            $changes = [...$changes, ...$this->takeListChanges($model)];
        }

        // A state column filled again (a package flagged anew with the same reason) is an event even when no
        // recorded field changed.
        if ($event === 'updated' && $changes === [] && $this->stateEvent($definition, $model) === 'updated') {
            return;
        }

        $record = fn () => $this->record(
            $definition,
            $event === 'updated' ? $this->stateEvent($definition, $model) : $event,
            $this->subjectIdOf($model),
            $changes,
            $definition->contextOf($model),
            $definition->labelOf($model),
        );

        $this->inCompanyOf($model, $record);
    }

    /**
     * Records one change that no model save records, such as a supplier's categories after a sync.
     *
     * @param  AuditDefinition<*>  $definition
     * @param  array<string, array{0: mixed, 1: mixed}|null>  $changes  field => [old, new]; null for a private field
     * @param  array<string, int|null>  $context  history columns, such as ['supplier_id' => 5]
     */
    public function record(AuditDefinition $definition, string $event, ?int $subjectId, array $changes = [], array $context = [], ?string $label = null): void
    {
        $this->recordMany([[
            'definition' => $definition,
            'event' => $event,
            'subject_id' => $subjectId,
            'changes' => $changes,
            'context' => $context,
            'label' => $label,
        ]]);
    }

    /**
     * Records many changes with a few queries, for bulk work such as an import. Every entry must name the same
     * context columns (one multi-row insert per chunk).
     *
     * @param  list<array{definition: AuditDefinition<*>, event: string, subject_id: ?int, changes?: array<string, array{0: mixed, 1: mixed}|null>, context?: array<string, int|null>, label?: ?string}>  $entries
     */
    public function recordMany(array $entries): void
    {
        if ($this->paused > 0 || $entries === []) {
            return;
        }

        $companyId = $this->currentCompany->id() ?? throw new LogicException('Audit entries can only be recorded inside a company.');
        $actor = $this->actor();
        $requestId = Context::get('request_id');
        $now = now();

        $rows = array_map(fn (array $entry): array => [
            'company_id' => $companyId,
            'actor_type' => $actor->type,
            'actor_user_id' => $actor->userId,
            'actor_api_client_id' => $actor->apiClientId,
            'subject_type' => $entry['definition']->subjectType,
            'subject_id' => $entry['subject_id'],
            'event' => $entry['event'],
            'subject_label' => isset($entry['label']) ? mb_substr($entry['label'], 0, 255) : null,
            'changes' => $this->changesJson($entry['definition'], $entry['changes'] ?? []),
            'request_id' => is_string($requestId) ? $requestId : null,
            'created_at' => $now,
            ...($entry['context'] ?? []),
        ], $entries);

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('audit_entries')->insert($chunk);
        }
    }

    /**
     * Runs a save and records list fields that a model save doesn't see (a supplier's categories, a contract's
     * reminders) in the same entry as the model's own changes, so one form save reads as one entry. Lists that
     * didn't change are left out; when the save changed nothing else, they get an "updated" entry of their own.
     *
     * @template TResult
     *
     * @param  array<string, array{0: list<string>, 1: list<string>}>  $lists  field => [names before, names after]; [] for none
     * @param  Closure(): TResult  $save  saves this same model object
     * @return TResult
     */
    public function withListChanges(Model&HasAuditDefinition $model, array $lists, Closure $save): mixed
    {
        $key = spl_object_id($model);
        $this->listChanges[$key] = array_map(
            // An empty list reads as "none", like an empty field.
            fn (array $names) => [$this->sortedNames($names[0]) ?: null, $this->sortedNames($names[1]) ?: null],
            array_filter($lists, fn (array $names) => $this->sortedNames($names[0]) !== $this->sortedNames($names[1])),
        );

        try {
            $result = $save();
            $left = $this->takeListChanges($model);
        } finally {
            unset($this->listChanges[$key]);
        }

        if ($left !== [] && $this->paused === 0) {
            $definition = $model::auditDefinition();
            $this->inCompanyOf($model, fn () => $this->record(
                $definition, 'updated', $this->subjectIdOf($model), $left, $definition->contextOf($model), $definition->labelOf($model),
            ));
        }

        return $result;
    }

    /**
     * @return array<string, array{0: list<string>|null, 1: list<string>|null}>
     */
    private function takeListChanges(Model $model): array
    {
        $changes = $this->listChanges[spl_object_id($model)] ?? [];
        unset($this->listChanges[spl_object_id($model)]);

        return $changes;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function sortedNames(array $names): array
    {
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);

        return $names;
    }

    /**
     * Runs the callback with another actor, such as the platform acting on a company.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function actingAs(AuditActor $actor, Closure $callback): mixed
    {
        $previous = $this->actor;
        $this->actor = $actor;

        try {
            return $callback();
        } finally {
            $this->actor = $previous;
        }
    }

    /**
     * Runs the callback without recording, for work that is recorded as a whole instead (a demo company's
     * made-up data) or isn't a company's own change.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function withoutRecording(Closure $callback): mixed
    {
        $this->paused++;

        try {
            return $callback();
        } finally {
            $this->paused--;
        }
    }

    /**
     * Records into the model's own company when it isn't the open one: a membership changes on account pages
     * (accepting an invitation) and on platform pages, which open no company, and a company records its own
     * changes (a new name, suspended by the platform). The company is opened for the insert only.
     *
     * @param  Closure(): void  $record
     */
    private function inCompanyOf(Model $model, Closure $record): void
    {
        $companyId = $model instanceof Company ? $model->id : $model->getAttribute('company_id');

        if (! is_int($companyId) || $this->currentCompany->id() === $companyId) {
            $record();

            return;
        }

        $this->inCompany($model instanceof Company ? $model : Company::query()->findOrFail($companyId), $record);
    }

    /**
     * Runs recording work inside the given company, opening it for the work only when it isn't the open one:
     * for code that records explicitly on platform and account pages, which open no company.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $record
     * @return TResult
     */
    public function inCompany(Company $company, Closure $record): mixed
    {
        return $this->currentCompany->id() === $company->id
            ? $record()
            : $this->currentCompany->runAs($company, fn () => $record());
    }

    /**
     * The record's id, or none for a record whose key isn't a number (an API client's is a UUID): its entries
     * are then found by their subject type and the name kept with them.
     */
    private function subjectIdOf(Model $model): ?int
    {
        $key = $model->getKey();

        return is_int($key) || (is_string($key) && ctype_digit($key)) ? (int) $key : null;
    }

    public function actor(): AuditActor
    {
        if ($this->actor !== null) {
            return $this->actor;
        }

        $user = Auth::user();

        return $user instanceof User ? AuditActor::user($user) : AuditActor::system();
    }

    /**
     * A new record's starting values that have a value.
     *
     * @param  AuditDefinition<*>  $definition
     * @return array<string, array{0: mixed, 1: mixed}|null>
     */
    private function initialValues(AuditDefinition $definition, Model $model): array
    {
        return $this->startingValues($definition, $model->getAttributes());
    }

    /**
     * The "created" changes of a record from its columns, for bulk inserts that record their rows themselves
     * (recordMany()). List fields are left to the caller.
     *
     * @param  AuditDefinition<*>  $definition
     * @param  array<string, mixed>  $attributes  column => value as stored
     * @return array<string, array{0: mixed, 1: mixed}|null>
     */
    public function startingValues(AuditDefinition $definition, array $attributes): array
    {
        $changes = [];

        foreach ($definition->fields() as $name => $field) {
            if ($field->type === AuditFieldType::List) {
                continue;
            }

            $value = $field->storable($attributes[$name] ?? null);

            if ($value !== null) {
                $changes[$name] = $field->isPrivate() ? null : [null, $value];
            }
        }

        return $changes;
    }

    /**
     * The recorded fields this save changed, old and new. Runs in the model's "updated" event, while the
     * original values are still the ones before the save.
     *
     * @param  AuditDefinition<*>  $definition
     * @return array<string, array{0: mixed, 1: mixed}|null>
     */
    private function changedValues(AuditDefinition $definition, Model $model): array
    {
        $changes = [];

        foreach ($definition->fields() as $name => $field) {
            if ($field->type === AuditFieldType::List || ! $model->wasChanged($name)) {
                continue;
            }

            $old = $field->storable($model->getRawOriginal($name));
            $new = $field->storable($model->getAttributes()[$name] ?? null);

            if ($old !== $new) {
                $changes[$name] = $field->isPrivate() ? null : [$old, $new];
            }
        }

        return $changes;
    }

    /**
     * "archived" instead of "updated" when the save filled the definition's state column, and so on.
     *
     * @param  AuditDefinition<*>  $definition
     */
    private function stateEvent(AuditDefinition $definition, Model $model): string
    {
        foreach ($definition->stateColumns() as $column => [$filled, $emptied]) {
            if ($model->wasChanged($column)) {
                return $model->getAttributes()[$column] === null ? $emptied : $filled;
            }
        }

        return 'updated';
    }

    /**
     * The changes as stored: only the definition's own fields, and never a private field's values, whatever the
     * caller passed. Null when nothing changed.
     *
     * @param  AuditDefinition<*>  $definition
     * @param  array<string, array{0: mixed, 1: mixed}|null>  $changes
     */
    private function changesJson(AuditDefinition $definition, array $changes): ?string
    {
        if ($changes === []) {
            return null;
        }

        $kept = [];

        foreach ($changes as $name => $values) {
            $field = $definition->field($name) ?? throw new LogicException("[{$name}] is not an audit field of [{$definition->subjectType}].");
            $kept[$name] = $field->isPrivate() || $values === null ? null : [$field->storable($values[0]), $field->storable($values[1])];
        }

        return json_encode($kept, JSON_THROW_ON_ERROR);
    }
}
