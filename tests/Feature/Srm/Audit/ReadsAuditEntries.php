<?php

namespace Tests\Feature\Srm\Audit;

use App\Audit\AuditEntry;
use App\Audit\AuditLog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads the audit log directly in tests, which may look past visibleTo().
 */
trait ReadsAuditEntries
{
    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function withoutAudit(callable $callback): mixed
    {
        return app(AuditLog::class)->withoutRecording($callback(...));
    }

    /**
     * @return Collection<int, AuditEntry>
     */
    private function entriesOf(string $subjectType): Collection
    {
        return AuditEntry::query()->where('subject_type', $subjectType)->orderBy('id')->get();
    }

    private function assertNotKept(string $secret): void
    {
        $this->assertSame(0, DB::table('audit_entries')
            ->where(fn ($query) => $query
                ->whereRaw('changes::text ilike ?', ["%{$secret}%"])
                ->orWhere('subject_label', 'ilike', "%{$secret}%"))
            ->count(), "The audit log keeps [{$secret}].");
    }
}
