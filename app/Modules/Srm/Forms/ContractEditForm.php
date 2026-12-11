<?php

namespace App\Modules\Srm\Forms;

use App\Modules\Srm\Models\Contract;

/**
 * What the contract edit form shows, read the same way for the page and for the check that refuses a save from
 * an outdated form (App\Forms\FormVersion). Its reminders are saved with it, so their days count too; names of
 * people are left out, as a renamed owner changes nothing the form saves.
 */
final class ContractEditForm
{
    private const array FIELDS = [
        'title', 'contract_number', 'contract_type_id', 'status', 'owner_user_id', 'auto_renews',
        'renewal_term_months', 'notice_period_days', 'value', 'currency_code', 'value_period', 'notes',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function values(Contract $contract): array
    {
        return [
            ...$contract->only(self::FIELDS),
            'starts_on' => $contract->starts_on?->toDateString(),
            'ends_on' => $contract->ends_on?->toDateString(),
            'reminder_days' => $contract->reminders()->orderByDesc('days_before')->pluck('days_before')->all(),
        ];
    }

    public static function outdatedMessage(): string
    {
        return __('This contract has changed since this form was opened. Reload the page to see the latest version, then make your changes again.');
    }
}
