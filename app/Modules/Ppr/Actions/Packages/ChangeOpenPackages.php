<?php

namespace App\Modules\Ppr\Actions\Packages;

use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Packages\LockedMilestoneDates;
use App\Modules\Ppr\Packages\PackageApiFields;
use App\Modules\Ppr\Packages\TakenReference;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Saves what another system sent for many packages of one project: all of it, or nothing. Everything is locked and
 * read once for all packages, so only the writes grow with the number that change.
 */
class ChangeOpenPackages
{
    /**
     * Two saves that each wait for the other, such as for a reference the other has just taken, are found by the
     * database, which ends one of them. Starting over, it sees what the other saved.
     */
    private const int ATTEMPTS = 3;

    public function __construct(
        private readonly KeepProjectInPlace $keepProjectInPlace,
        private readonly LockOpenPackages $lockOpenPackages,
        private readonly ChangeOpenPackage $changeOpenPackage,
        private readonly ChangeOpenPackageMilestones $changeOpenPackageMilestones,
    ) {}

    /**
     * @param  list<array{id: int, fields: array<string, mixed>, milestones: list<array{milestone_id: int, planned_date?: string|null, forecast_date?: string|null, actual_date?: string|null, lead_days?: int|null}>}>  $rows  each package once, with only the fields sent, checked
     * @return list<int> the ids of the packages that changed
     *
     * @throws ConflictHttpException when one of the packages is finished
     * @throws ValidationException when a row may not be saved, by its place in "packages"
     */
    public function handle(Project $project, array $rows): array
    {
        return $rows === [] ? [] : DB::transaction(function () use ($project, $rows): array {
            $packageIds = array_column($rows, 'id');
            $this->keepProjectInPlace->handle($project->id);
            $packages = $this->lockOpenPackages->handle($project, $packageIds);
            $this->lockChosenCategories($project, $rows);
            $dates = LockedMilestoneDates::of($project->id, $packageIds);
            $changed = [];
            $refused = [];

            foreach ($this->inOrderOfReference($rows) as $index => ['id' => $id, 'fields' => $fields, 'milestones' => $milestones]) {
                $package = $packages[$id];
                $fieldsChanged = TakenReference::refuse(
                    fn () => $this->changeOpenPackage->handle($package, $fields, isLocked: true),
                    "packages.{$index}.external_reference",
                );

                try {
                    $datesChanged = $milestones !== [] && $this->changeOpenPackageMilestones->handle($package, $milestones, "packages.{$index}.milestones", $dates);
                } catch (ValidationException $exception) {
                    // The other packages are still looked at, so the system hears about every date at once.
                    $refused[$index] = $exception->errors();

                    continue;
                }

                if ($fieldsChanged || $datesChanged) {
                    $changed[] = $id;
                }
            }

            ksort($refused);

            return $refused === [] ? $changed : throw ValidationException::withMessages(array_merge(...$refused));
        }, self::ATTEMPTS);
    }

    /**
     * Saving a reference waits for another request that is saving the same one. Both take them in this order,
     * whatever order they were sent in, so the two never wait for each other.
     *
     * @template TRow of array{fields: array<string, mixed>, ...}
     *
     * @param  list<TRow>  $rows
     * @return array<int, TRow> by their place in the request
     */
    private function inOrderOfReference(array $rows): array
    {
        uasort($rows, fn (array $a, array $b) => strcmp($a['fields']['external_reference'] ?? '', $b['fields']['external_reference'] ?? ''));

        return $rows;
    }

    /**
     * LockChosenCategory for many packages at once.
     *
     * @param  list<array{id: int, fields: array<string, mixed>, milestones: list<mixed>}>  $rows
     *
     * @throws ValidationException when a category was removed after the fields were checked
     */
    private function lockChosenCategories(Project $project, array $rows): void
    {
        $chosen = array_filter(array_map(fn (array $row) => $row['fields']['category_id'] ?? null, $rows));

        if ($chosen === []) {
            return;
        }

        $locked = ProjectCategory::query()
            ->where('project_id', $project->id)
            ->whereKey(array_values(array_unique($chosen)))
            ->orderBy('id')
            ->sharedLock()
            ->pluck('id')->all();
        $refused = [];

        foreach (array_diff($chosen, $locked) as $index => $categoryId) {
            $refused["packages.{$index}.category_id"] = PackageApiFields::messages()['category_id.exists'];
        }

        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }
    }
}
