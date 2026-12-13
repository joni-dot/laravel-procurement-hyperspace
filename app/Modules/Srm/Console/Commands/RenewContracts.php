<?php

namespace App\Modules\Srm\Console\Commands;

use App\Companies\EveryActiveCompany;
use App\Models\Company;
use App\Modules\Srm\Actions\Contracts\SaveContract;
use App\Modules\Srm\Enums\ContractStatus;
use App\Modules\Srm\Models\Contract;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Goes through the companies one at a time; a contract can only be read and saved inside its own company.
 */
class RenewContracts extends Command
{
    protected $signature = 'app:renew-contracts';

    protected $description = 'Move the end date of auto-renewing contracts that were not cancelled';

    private int $failedCount = 0;

    public function handle(EveryActiveCompany $everyActiveCompany, SaveContract $saveContract): int
    {
        $this->failedCount = 0;
        $succeeded = $everyActiveCompany->run(fn (Company $company) => $this->renewFor($company, $saveContract));

        return $succeeded && $this->failedCount === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function renewFor(Company $company, SaveContract $saveContract): void
    {
        $today = today();
        $renewedCount = 0;

        $this->dueForRenewal($today)
            ->select('id')
            ->lazyById()
            ->each(function (Contract $contract) use ($saveContract, $today, &$renewedCount) {
                if ($this->tryToRenew($contract->id, $saveContract, $today)) {
                    $renewedCount++;
                }
            });

        if ($renewedCount > 0) {
            $this->components->info("Renewed {$renewedCount} contract(s) of {$company->name}.");
        }
    }

    /**
     * One contract that can't be saved must not stop the rest of the company's renewals until the next
     * run: its own transaction is rolled back, the error is reported (by ids only, ErrorReportPrivacy),
     * and the next contract gets its turn.
     */
    private function tryToRenew(int $contractId, SaveContract $saveContract, CarbonInterface $today): bool
    {
        try {
            return $this->renewIfStillDue($contractId, $saveContract, $today);
        } catch (Throwable $exception) {
            report($exception);
            $this->failedCount++;

            return false;
        }
    }

    /**
     * Someone may have ended, changed or deleted the contract since the list was read, so it is read
     * again under a lock, and a save from the edit form waits for the renewal or is waited for.
     */
    private function renewIfStillDue(int $contractId, SaveContract $saveContract, CarbonInterface $today): bool
    {
        return DB::transaction(function () use ($contractId, $saveContract, $today): bool {
            $contract = $this->dueForRenewal($today)->whereKey($contractId)->lockForUpdate()->first();

            if ($contract === null) {
                return false;
            }

            $saveContract->handle(
                $contract,
                ['ends_on' => $this->nextEndDate($contract, $today)],
                array_values(array_map(intval(...), $contract->reminders()->pluck('days_before')->all())),
            );

            return true;
        });
    }

    /**
     * @return Builder<Contract>
     */
    private function dueForRenewal(CarbonInterface $today): Builder
    {
        return Contract::query()
            ->where('status', ContractStatus::Active)
            ->where('auto_renews', true)
            ->where('ends_on', '<', $today);
    }

    /**
     * A contract may have ended more than one term ago, for example after downtime.
     */
    private function nextEndDate(Contract $contract, CarbonInterface $today): string
    {
        $endsOn = $contract->ends_on;

        while ($endsOn->isBefore($today)) {
            $endsOn = $endsOn->addMonthsNoOverflow((int) $contract->renewal_term_months);
        }

        return $endsOn->toDateString();
    }
}
