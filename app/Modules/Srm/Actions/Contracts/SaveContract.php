<?php

namespace App\Modules\Srm\Actions\Contracts;

use App\Audit\AuditLog;
use App\Modules\Srm\Actions\Reminders\SyncReminders;
use App\Modules\Srm\Models\Contract;
use Illuminate\Support\Facades\DB;

class SaveContract
{
    public function __construct(
        private readonly SyncReminders $syncReminders,
        private readonly AuditLog $auditLog,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<int>  $reminderDays
     */
    public function handle(Contract $contract, array $attributes, array $reminderDays): Contract
    {
        DB::transaction(function () use ($contract, $attributes, $reminderDays) {
            $contract->fill($attributes);

            // action_by, which reminders count from, is empty exactly when the end date is.
            $reminders = [$this->savedReminderDays($contract), $contract->ends_on === null ? [] : array_map(strval(...), $reminderDays)];

            $this->auditLog->withListChanges($contract, ['reminders' => $reminders], function () use ($contract, $reminderDays) {
                $contract->save();

                // The database calculates action_by, so read it back before scheduling reminders.
                $contract->refresh();

                $this->syncReminders->handle($contract->reminders(), $contract->action_by, $reminderDays);
            });
        });

        return $contract;
    }

    /**
     * The days before the action date its reminders are set for now, for the audit log.
     *
     * @return list<string>
     */
    private function savedReminderDays(Contract $contract): array
    {
        return $contract->exists ? array_values(array_map(strval(...), $contract->reminders()->pluck('days_before')->all())) : [];
    }
}
