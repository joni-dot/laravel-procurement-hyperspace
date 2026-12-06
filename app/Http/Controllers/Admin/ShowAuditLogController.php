<?php

namespace App\Http\Controllers\Admin;

use App\Audit\AuditActor;
use App\Audit\AuditDefinition;
use App\Audit\AuditEntry;
use App\Audit\AuditKinds;
use App\Audit\AuditTrail;
use App\Companies\CurrentCompany;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration → Audit log: every change in the company that the admin may see, newest first (README
 * "Audit log"), by person, kind of record and date.
 *
 * The log only grows, so it is never counted: it pages with a cursor on the entry id (Newer/Older), and every
 * filter keeps to an index that starts with (company_id, ..., id DESC). Every filter value comes from the address,
 * so each is checked against what it may be and otherwise counts as no filter.
 */
class ShowAuditLogController extends Controller
{
    public function __construct(
        private readonly AuditKinds $kinds,
        private readonly AuditTrail $trail,
        private readonly CurrentCompany $currentCompany,
    ) {}

    public function __invoke(Request $request): Response
    {
        /** @var User $admin */
        $admin = $request->user();
        $people = $this->people();
        $types = $this->recordTypes();

        $person = $this->person($request, $people);
        $type = $this->text($request, 'type');
        $type = $types->contains('value', $type) ? $type : null;
        $timeZone = $this->timeZone($request);
        $from = $this->date($request, 'from');
        $to = $this->date($request, 'to');

        return Inertia::render('admin/audit-log/Index', [
            'entries' => fn () => $this->entries($request, $admin, $person, $type, $from, $to, $timeZone),
            'filters' => [
                'person' => $person,
                'type' => $type,
                'from' => $from,
                'to' => $to,
            ],
            'people' => $people,
            'types' => $types,
        ]);
    }

    /**
     * @return array{data: list<array<string, mixed>>, prev_page_url: string|null, next_page_url: string|null}
     */
    private function entries(Request $request, User $admin, ?int $person, ?string $type, ?string $from, ?string $to, DateTimeZone $timeZone): array
    {
        return $this->trail->page(AuditEntry::query()
            ->visibleTo($admin)
            ->when($person !== null, fn (Builder $query) => $query
                ->where('audit_entries.actor_user_id', $person)
                // The platform keeps the platform admin's id with its entries; the company never sees them as theirs.
                ->where('audit_entries.actor_type', AuditActor::USER))
            ->when($type !== null, fn (Builder $query) => $query->where('audit_entries.subject_type', $type))
            ->when($from !== null, fn (Builder $query) => $query->where('audit_entries.created_at', '>=', $this->startOfDay((string) $from, $timeZone)))
            // The day after's midnight, found in the reader's zone: a day with a clock change is 23 or 25 hours long.
            ->when($to !== null, fn (Builder $query) => $query->where('audit_entries.created_at', '<', $this->startOfDay((string) $to, $timeZone, nextDay: true))),
            $request,
        );
    }

    /**
     * Everyone who has been a member (joined, whether still active or not), named as the company knows them: the
     * people whose changes the log can show. Invitations nobody accepted never changed anything.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    private function people(): Collection
    {
        return DB::table('memberships')
            ->join('users', 'users.id', '=', 'memberships.user_id')
            // Memberships have no row-level security: match the company by hand.
            ->where('memberships.company_id', $this->currentCompany->id() ?? 0)
            ->whereNotNull('memberships.joined_at')
            ->selectRaw('users.id, '.Membership::nameOnRecordsSql().' as name')
            ->orderBy('name')
            ->orderBy('users.id')
            ->get()
            ->map(fn (object $person) => ['id' => (int) $person->id, 'name' => (string) $person->name]);
    }

    /**
     * The kinds of record the log can hold, by the name people read.
     *
     * @return Collection<int, array{value: string, label: string}>
     */
    private function recordTypes(): Collection
    {
        return collect($this->kinds->definitions())
            ->map(fn (AuditDefinition $definition) => ['value' => $definition->subjectType, 'label' => $definition->noun])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @param  Collection<int, array{id: int, name: string}>  $people
     */
    private function person(Request $request, Collection $people): ?int
    {
        $id = $this->text($request, 'person');

        return ctype_digit($id) && $people->contains('id', (int) $id) ? (int) $id : null;
    }

    /**
     * A day as "2026-12-06", or null for anything else.
     */
    private function date(Request $request, string $key): ?string
    {
        $value = $this->text($request, $key);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /**
     * The reader's time zone, which the page sends, so a day starts at their midnight. UTC for anything else.
     */
    private function timeZone(Request $request): DateTimeZone
    {
        $name = $this->text($request, 'tz');

        return new DateTimeZone(in_array($name, DateTimeZone::listIdentifiers(), true) ? $name : 'UTC');
    }

    /**
     * The midnight that starts the day (or the day after it) in the reader's time zone, as UTC.
     */
    private function startOfDay(string $date, DateTimeZone $timeZone, bool $nextDay = false): CarbonImmutable
    {
        $day = CarbonImmutable::parse($date, $timeZone);

        return ($nextDay ? $day->addDay() : $day)->startOfDay()->utc();
    }

    private function text(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : '';
    }
}
