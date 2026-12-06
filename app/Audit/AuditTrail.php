<?php

namespace App\Audit;

use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Models\Membership;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Turns audit entries into what the history pages show (resources/js/types/audit.ts): who, when, what happened
 * to which record, and each changed field in words. A page of entries takes a fixed number of queries: one for
 * people's names, one for API clients' names, one per reference field and one per subject type with live names,
 * however many entries.
 *
 * People are named as the company knows them (Membership::nameOnRecordsSql()), API clients by their name (revoked
 * ones too); the platform and the system are never named.
 *
 * @phpstan-type Change array{field: string, type: 'text'|'date'|'datetime'|'private', old: string|null, new: string|null}
 * @phpstan-type DescribedEntry array{id: int, at: string, actor: array{type: string, name: string|null}, event: string, subject: array{type: string, name: string|null, url: string|null}, changes: list<Change>}
 */
final class AuditTrail
{
    public const int PER_PAGE = 50;

    private const string CURSOR_COLUMN = 'audit_entries.id';

    public function __construct(
        private readonly AuditKinds $kinds,
        private readonly CurrentCompany $currentCompany,
    ) {}

    /**
     * A page of entries, newest first, with links to the newer and older pages (AuditLogPagination). Histories
     * only grow, so they are never counted: a cursor on the entry id keeps every page as quick as the first.
     *
     * @param  Builder<AuditEntry>  $entries  already narrowed with visibleTo() and to the history or filters
     * @return array{data: list<DescribedEntry>, prev_page_url: string|null, next_page_url: string|null}
     */
    public function page(Builder $entries, Request $request): array
    {
        /** @var CursorPaginator<int, AuditEntry> $page */
        $page = $entries
            ->orderByDesc(self::CURSOR_COLUMN)
            ->cursorPaginate(self::PER_PAGE, ['audit_entries.*'], 'cursor', $this->cursor($request))
            ->withQueryString();

        /** @var Collection<int, AuditEntry> $items */
        $items = $page->getCollection();

        return [
            'data' => $this->describe($items),
            'prev_page_url' => $page->previousPageUrl(),
            'next_page_url' => $page->nextPageUrl(),
        ];
    }

    /**
     * The page the reader asked for: a cursor of this list only, pointing at an entry id. Anything else starts
     * from the newest entry, rather than reaching the database as a broken query.
     */
    private function cursor(Request $request): ?Cursor
    {
        $value = $request->query('cursor');
        $cursor = Cursor::fromEncoded(is_string($value) ? $value : '');

        try {
            $id = $cursor?->parameter(self::CURSOR_COLUMN);
        } catch (UnexpectedValueException) {
            $id = null;
        }

        // An entry id, whatever type the decoded address gave it; anything else would break the query.
        $valid = $id !== null && preg_match('/^[0-9]{1,18}$/D', (string) $id) === 1;

        if (! $valid) {
            // Without a cursor the paginator reads the address itself, so the one there is taken out.
            $request->query->remove('cursor');
        }

        return $valid ? $cursor : null;
    }

    /**
     * Entries of a subject type no module registers (a module that is gone) are left out here: the query
     * leaves them in when every kind shows the reader everything (AuditKinds::onlyVisibleTo()).
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @return list<DescribedEntry>
     */
    public function describe(Collection $entries): array
    {
        $kinds = $this->kinds->bySubjectType();
        $entries = $entries->filter(fn (AuditEntry $entry) => isset($kinds[$entry->subject_type]))->values();

        if ($entries->isEmpty()) {
            return [];
        }

        $definitions = $this->kinds->definitions();
        $names = $this->peopleNames($entries, $definitions);
        $apiClientNames = $this->apiClientNames($entries);
        $references = $this->referenceNames($entries, $definitions);
        $liveLabels = $this->liveLabels($entries, $definitions);
        $urls = $this->urls($entries, $kinds);

        return array_values(array_map(function (AuditEntry $entry) use ($definitions, $names, $apiClientNames, $references, $liveLabels, $urls): array {
            $definition = $definitions[$entry->subject_type];

            return [
                'id' => $entry->id,
                'at' => $entry->created_at->toIso8601String(),
                'actor' => [
                    'type' => $entry->actor_type,
                    'name' => match ($entry->actor_type) {
                        AuditActor::USER => $names[$entry->actor_user_id] ?? null,
                        AuditActor::API_CLIENT => $apiClientNames[$entry->actor_api_client_id] ?? null,
                        default => null,
                    },
                ],
                'event' => $definition->eventLabel($entry->event) ?? $this->eventLabel($entry->event),
                'subject' => [
                    'type' => $definition->noun,
                    'name' => array_key_exists($entry->subject_type, $liveLabels)
                        ? ($liveLabels[$entry->subject_type][$entry->subject_id] ?? null)
                        : $entry->subject_label,
                    'url' => $urls[$entry->id] ?? null,
                ],
                'changes' => $this->changes($entry, $definition, $names, $references),
            ];
        }, $entries->all()));
    }

    /**
     * @param  AuditDefinition<*>|null  $definition
     * @param  array<int, string>  $names
     * @param  array<string, array<string, array<int, string>>>  $references  subject type => field => id => name
     * @return list<Change>
     */
    private function changes(AuditEntry $entry, ?AuditDefinition $definition, array $names, array $references): array
    {
        $changes = [];

        foreach ($this->inFieldOrder($entry->changes ?? [], $definition) as $name => $values) {
            $field = $definition?->field($name);

            if ($values === null || $field?->isPrivate()) {
                $changes[] = ['field' => $field->label ?? $name, 'type' => 'private', 'old' => null, 'new' => null];

                continue;
            }

            $type = match ($field?->type) {
                AuditFieldType::Date => 'date',
                AuditFieldType::DateTime => 'datetime',
                default => 'text',
            };

            $changes[] = [
                'field' => $field->label ?? $name,
                'type' => $type,
                'old' => $this->words($field, $values[0], $names, $references[$entry->subject_type][$name] ?? []),
                'new' => $this->words($field, $values[1], $names, $references[$entry->subject_type][$name] ?? []),
            ];
        }

        return $changes;
    }

    /**
     * The changes in the order the definition lists its fields (the database keeps them in an order of its own),
     * then any field it no longer lists.
     *
     * @param  array<string, array{0: mixed, 1: mixed}|null>  $changes
     * @param  AuditDefinition<*>|null  $definition
     * @return array<string, array{0: mixed, 1: mixed}|null>
     */
    private function inFieldOrder(array $changes, ?AuditDefinition $definition): array
    {
        $order = array_flip(array_keys($definition?->fields() ?? []));
        uksort($changes, fn (string $a, string $b) => [$order[$a] ?? PHP_INT_MAX, $a] <=> [$order[$b] ?? PHP_INT_MAX, $b]);

        return $changes;
    }

    /**
     * @param  array<int, string>  $names
     * @param  array<int, string>  $referenceNames
     */
    private function words(?AuditField $field, mixed $value, array $names, array $referenceNames): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($field?->type) {
            AuditFieldType::Boolean => $value ? __('Yes') : __('No'),
            AuditFieldType::Enum => $this->enumLabel($field, $value),
            AuditFieldType::Member => $names[(int) $value] ?? __('Unknown person'),
            AuditFieldType::Reference => $referenceNames[(int) $value] ?? __('Deleted'),
            AuditFieldType::List => is_array($value) ? implode(', ', array_map(strval(...), $value)) : (string) $value,
            AuditFieldType::Number => $this->number($value),
            AuditFieldType::Money => is_numeric($value) ? number_format((float) $value, 2, '.', '') : (string) $value,
            default => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR),
        };
    }

    /**
     * A number without the zeros a decimal column pads it with: "2.000" reads "2", "12.50" reads "12.5".
     */
    private function number(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return is_numeric($text) && str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    private function enumLabel(AuditField $field, mixed $value): string
    {
        /** @var class-string<BackedEnum> $enum */
        $enum = $field->enum;
        $case = is_int($value) || is_string($value) ? $enum::tryFrom($value) : null;

        // An enum value that no longer exists still shows what was stored.
        return $case !== null && method_exists($case, 'label') ? (string) $case->label() : (string) $value;
    }

    private function eventLabel(string $event): string
    {
        return match ($event) {
            'created' => __('Created'),
            'updated' => __('Updated'),
            'deleted' => __('Deleted'),
            'archived' => __('Archived'),
            'restored' => __('Restored'),
            default => $event,
        };
    }

    /**
     * Each entry's page, asked of each kind once for all of its entries on this page.
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @param  array<string, AuditKind>  $kinds
     * @return array<int, string|null>
     */
    private function urls(Collection $entries, array $kinds): array
    {
        $urls = [];

        foreach ($entries->groupBy(fn (AuditEntry $entry) => spl_object_id($kinds[$entry->subject_type])) as $ofKind) {
            $urls += $kinds[$ofKind->first()->subject_type]->urls($ofKind);
        }

        return $urls;
    }

    /**
     * The names of the people acting and of every member field, in one query.
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @param  array<string, AuditDefinition<*>>  $definitions
     * @return array<int, string>
     */
    private function peopleNames(Collection $entries, array $definitions): array
    {
        $ids = [];

        foreach ($entries as $entry) {
            if ($entry->actor_type === AuditActor::USER && $entry->actor_user_id !== null) {
                $ids[] = $entry->actor_user_id;
            }

            foreach ($this->valuesOfType($entry, $definitions, AuditFieldType::Member) as $value) {
                $ids[] = (int) $value;
            }
        }

        if ($ids === []) {
            return [];
        }

        return DB::table('users')
            // Memberships have no row-level security: match the company by hand.
            ->leftJoin('memberships', fn ($join) => $join
                ->on('memberships.user_id', '=', 'users.id')
                ->where('memberships.company_id', $this->currentCompany->id() ?? 0))
            ->whereIn('users.id', array_values(array_unique($ids)))
            ->selectRaw('users.id, '.Membership::nameOnRecordsSql().' as name')
            ->pluck('name', 'id')
            ->map(fn (mixed $name) => (string) $name)
            ->all();
    }

    /**
     * The names of the API clients acting, in one query. Revoked clients are kept, so they are still named.
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @return array<string, string> by client id
     */
    private function apiClientNames(Collection $entries): array
    {
        $ids = $entries
            ->where('actor_type', AuditActor::API_CLIENT)
            ->pluck('actor_api_client_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return [];
        }

        return ApiClient::query()
            // API clients have no row-level security and no company scope: name the company by hand.
            ->where('company_id', $this->currentCompany->id() ?? 0)
            ->whereIn('id', $ids)
            ->pluck('name', 'id')
            ->map(fn (mixed $name) => (string) $name)
            ->all();
    }

    /**
     * The names of every reference field's records: one query per field.
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @param  array<string, AuditDefinition<*>>  $definitions
     * @return array<string, array<string, array<int, string>>> subject type => field => id => name
     */
    private function referenceNames(Collection $entries, array $definitions): array
    {
        $ids = [];

        foreach ($entries as $entry) {
            $definition = $definitions[$entry->subject_type] ?? null;

            foreach ($entry->changes ?? [] as $name => $values) {
                $field = $definition?->field($name);

                if ($field?->type === AuditFieldType::Reference && is_array($values)) {
                    foreach ($values as $value) {
                        if ($value !== null) {
                            $ids[$entry->subject_type][$name][] = (int) $value;
                        }
                    }
                }
            }
        }

        $names = [];

        foreach ($ids as $subjectType => $fields) {
            foreach ($fields as $name => $fieldIds) {
                $resolve = $definitions[$subjectType]->field($name)?->names;
                $names[$subjectType][$name] = $resolve === null ? [] : $resolve(array_values(array_unique($fieldIds)));
            }
        }

        return $names;
    }

    /**
     * The current names of records whose names aren't kept (contacts): one query per subject type.
     *
     * @param  Collection<int, AuditEntry>  $entries
     * @param  array<string, AuditDefinition<*>>  $definitions
     * @return array<string, array<int, string>> subject type => id => name, only for types with live names
     */
    private function liveLabels(Collection $entries, array $definitions): array
    {
        $labels = [];

        foreach ($entries->groupBy('subject_type') as $subjectType => $ofType) {
            $ids = array_values(array_unique(array_map(intval(...), $ofType->pluck('subject_id')->filter()->all())));
            $names = isset($definitions[$subjectType]) ? $definitions[$subjectType]->liveLabelsOf($ids) : null;

            if ($names !== null) {
                $labels[(string) $subjectType] = $names;
            }
        }

        return $labels;
    }

    /**
     * @param  array<string, AuditDefinition<*>>  $definitions
     * @return list<mixed>
     */
    private function valuesOfType(AuditEntry $entry, array $definitions, AuditFieldType $type): array
    {
        $definition = $definitions[$entry->subject_type] ?? null;
        $values = [];

        foreach ($entry->changes ?? [] as $name => $pair) {
            if (is_array($pair) && $definition?->field($name)?->type === $type) {
                foreach ($pair as $value) {
                    if ($value !== null) {
                        $values[] = $value;
                    }
                }
            }
        }

        return $values;
    }
}
