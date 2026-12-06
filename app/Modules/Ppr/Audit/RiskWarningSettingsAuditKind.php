<?php

namespace App\Modules\Ppr\Audit;

use App\Audit\AuditDefinition;
use App\Audit\AuditEntry;
use App\Audit\AuditKind;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The company's risk warnings for new projects (Administration → Risk warnings), which only admins change, so
 * only admins see the changes.
 */
final class RiskWarningSettingsAuditKind implements AuditKind
{
    /**
     * Recorded by the settings form (SettingsController), which knows the values before and after.
     *
     * @return AuditDefinition<Model>
     */
    public static function riskWarnings(): AuditDefinition
    {
        return AuditDefinition::standalone('ppr.settings', __('Risk warnings'))
            ->number('risk_amber_days', __('Amber below (days of spare time)'))
            ->number('risk_red_days', __('Red below (days of spare time)'));
    }

    public function definitions(): array
    {
        return [self::riskWarnings()];
    }

    public function onlyVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->whereRaw('false');
        }
    }

    public function urls(Collection $entries): array
    {
        // The risk warnings page edits the current numbers; an old entry has no page of its own.
        return $entries->mapWithKeys(fn (AuditEntry $entry) => [$entry->id => null])->all();
    }
}
