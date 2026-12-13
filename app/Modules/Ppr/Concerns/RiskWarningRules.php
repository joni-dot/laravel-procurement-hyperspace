<?php

namespace App\Modules\Ppr\Concerns;

use App\Concerns\AcceptsWholeNumbers;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The same limits apply to the company defaults and to each project's own warnings.
 */
trait RiskWarningRules
{
    use AcceptsWholeNumbers;

    private const int MAX_RISK_DAYS = 365;

    /**
     * @return array<string, array<int, ValidationRule|string>>
     */
    protected function riskWarningRules(): array
    {
        $range = 'between:-'.self::MAX_RISK_DAYS.','.self::MAX_RISK_DAYS;

        return [
            // Red is the more serious warning, so it must start closer to the deadline than amber.
            'risk_red_days' => ['required', 'integer', $range],
            'risk_amber_days' => ['required', 'integer', $range, 'gt:risk_red_days'],
        ];
    }

    /**
     * Named as the form labels them, "Amber below" and "Red below".
     *
     * @return array<string, string>
     */
    protected function riskWarningMessages(): array
    {
        return [
            ...$this->wholeNumberMessages('risk_red_days', __('Red below'), -self::MAX_RISK_DAYS, self::MAX_RISK_DAYS),
            ...$this->wholeNumberMessages('risk_amber_days', __('Amber below'), -self::MAX_RISK_DAYS, self::MAX_RISK_DAYS),
            'risk_amber_days.gt' => __('Amber below must be more days than Red below, so amber warns first.'),
        ];
    }

    /**
     * Call from prepareForValidation().
     */
    protected function acceptRiskWarningDays(): void
    {
        $this->acceptWholeNumbers('risk_red_days', 'risk_amber_days');
    }
}
