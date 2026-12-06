<?php

namespace App\Audit;

use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * What the audit log records about one kind of record, and how its entries read: the stable subject type
 * (such as "srm.supplier"), the noun people read, the fields it records, and the columns that place an entry
 * on history pages (such as supplier_id).
 *
 * Only the fields listed here are recorded; a new column stays out of the log until someone adds it, which
 * AuditCoverageTest makes a deliberate choice (field() or ignore()). Personal data and free text are added
 * with private(): the log then says that it changed, never what it said.
 *
 * Labels are built with __() where the definition is made, so build definitions when they are needed, not
 * once at boot.
 *
 * @template TModel of Model
 */
final class AuditDefinition
{
    /** @var array<string, AuditField> by name */
    private array $fields = [];

    /** @var list<string> */
    private array $ignored = [];

    /** @var array<string, array{0: string, 1: string}> column => [event when it is filled, event when it is emptied] */
    private array $stateColumns = [];

    /** @var array<string, string> event => label */
    private array $eventLabels = [];

    /** Closure(TModel): array<string, int|null>, kept untyped so contextOf() can take any model. */
    private ?Closure $context = null;

    /** Closure(TModel): ?string, kept untyped so labelOf() can take any model. */
    private ?Closure $label = null;

    /** @var (Closure(list<int>): array<int, string>)|null */
    private ?Closure $liveLabels = null;

    /**
     * @param  class-string<TModel>|null  $model
     */
    private function __construct(
        public readonly string $subjectType,
        public readonly string $noun,
        public readonly ?string $model,
    ) {}

    /**
     * A definition for a model that uses the Audited trait.
     *
     * @template TNew of Model
     *
     * @param  class-string<TNew>  $model
     * @return self<TNew>
     */
    public static function forModel(string $model, string $subjectType, string $noun): self
    {
        return new self($subjectType, $noun, $model);
    }

    /**
     * A definition for entries that no single model saves, such as a supplier import as a whole.
     *
     * @return self<Model>
     */
    public static function standalone(string $subjectType, string $noun): self
    {
        return new self($subjectType, $noun, null);
    }

    /** @return $this */
    public function text(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Text));
    }

    /** @return $this */
    public function number(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Number));
    }

    /** @return $this */
    public function money(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Money));
    }

    /** @return $this */
    public function boolean(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Boolean));
    }

    /** @return $this */
    public function date(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Date));
    }

    /** @return $this */
    public function dateTime(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::DateTime));
    }

    /**
     * @param  class-string<BackedEnum>  $enum  an enum with a label() method
     * @return $this
     */
    public function enum(string $column, string $label, string $enum): self
    {
        if (! method_exists($enum, 'label')) {
            throw new InvalidArgumentException("{$enum} needs a label() method to be shown in the audit log.");
        }

        return $this->add(new AuditField($column, $label, AuditFieldType::Enum, enum: $enum));
    }

    /**
     * A user id, shown as the name the company knows the person by.
     *
     * @return $this
     */
    public function member(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Member));
    }

    /**
     * Another record's id, shown by name.
     *
     * @param  Closure(list<int>): array<int, string>  $names  names by id, in one query (inside the current company)
     * @return $this
     */
    public function reference(string $column, string $label, Closure $names): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Reference, names: $names));
    }

    /**
     * A list of names kept as they were when the change was made, such as a supplier's categories. Recorded
     * by the code that changes it (AuditLog::record()), since a model save doesn't see it.
     *
     * @return $this
     */
    public function list(string $name, string $label): self
    {
        return $this->add(new AuditField($name, $label, AuditFieldType::List));
    }

    /**
     * Personal data or free text, such as a contact's email or a comment: the log records that it changed,
     * never the values.
     *
     * @return $this
     */
    public function private(string $column, string $label): self
    {
        return $this->add(new AuditField($column, $label, AuditFieldType::Private));
    }

    /**
     * Columns that are deliberately not recorded, such as a cached score that is worked out from other records.
     *
     * @param  list<string>  $columns
     * @return $this
     */
    public function ignore(array $columns): self
    {
        $this->ignored = [...$this->ignored, ...$columns];

        return $this;
    }

    /**
     * A column whose filling and emptying is an event of its own, such as archived_at: "archived" and "restored"
     * instead of "updated". The column must also be a recorded field or ignored.
     *
     * @return $this
     */
    public function stateColumn(string $column, string $filledEvent, string $emptiedEvent): self
    {
        $this->stateColumns[$column] = [$filledEvent, $emptiedEvent];

        return $this;
    }

    /**
     * The label of an event of this subject type, for events other than created, updated, deleted, archived
     * and restored (AuditTrail knows those).
     *
     * @return $this
     */
    public function event(string $event, string $label): self
    {
        $this->eventLabels[$event] = $label;

        return $this;
    }

    /**
     * The history columns of a saved record, such as ['supplier_id' => ..., 'contract_id' => ...]. Every key
     * must be a column of audit_entries that the module added.
     *
     * @param  Closure(TModel): array<string, int|null>  $context
     * @return $this
     */
    public function context(Closure $context): self
    {
        $this->context = $context;

        return $this;
    }

    /**
     * The name kept with each entry, such as a supplier's name, so the history still reads after the record is
     * deleted. Leave it out for records whose name is personal data (contacts): use liveLabels() instead.
     *
     * @param  Closure(TModel): ?string  $label
     * @return $this
     */
    public function label(Closure $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * Names read when the history is shown, for records whose name must not be kept (a contact's name). A
     * deleted record then has no name.
     *
     * @param  Closure(list<int>): array<int, string>  $names  names by id, in one query (inside the current company)
     * @return $this
     */
    public function liveLabels(Closure $names): self
    {
        $this->liveLabels = $names;

        return $this;
    }

    /**
     * @return array<string, AuditField>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    public function field(string $name): ?AuditField
    {
        return $this->fields[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function ignored(): array
    {
        return $this->ignored;
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function stateColumns(): array
    {
        return $this->stateColumns;
    }

    public function eventLabel(string $event): ?string
    {
        return $this->eventLabels[$event] ?? null;
    }

    /**
     * The history columns of one of this definition's models.
     *
     * @return array<string, int|null>
     */
    public function contextOf(Model $model): array
    {
        $context = [];

        foreach ($this->context === null ? [] : ($this->context)($model) as $column => $id) {
            // A model filled from a form holds its ids as the text the browser sent, such as "5".
            $id = is_string($id) && ctype_digit($id) ? (int) $id : $id;

            if (! is_string($column) || ! (is_int($id) || $id === null)) {
                throw new InvalidArgumentException("The audit context of [{$this->subjectType}] must map column names to ids.");
            }

            $context[$column] = $id;
        }

        return $context;
    }

    /**
     * The name kept with an entry of one of this definition's models.
     */
    public function labelOf(Model $model): ?string
    {
        $label = $this->label === null ? null : ($this->label)($model);

        return is_string($label) ? $label : null;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string>|null null when the names are kept with the entries
     */
    public function liveLabelsOf(array $ids): ?array
    {
        return $this->liveLabels === null ? null : ($this->liveLabels)($ids);
    }

    /** @return $this */
    private function add(AuditField $field): self
    {
        if (isset($this->fields[$field->name])) {
            throw new InvalidArgumentException("The audit field [{$field->name}] of [{$this->subjectType}] is listed twice.");
        }

        $this->fields[$field->name] = $field;

        return $this;
    }
}
