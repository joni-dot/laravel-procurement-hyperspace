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
    public function __construct(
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
            $packages = $this->lockOpenPackages->handle($project, $packageIds);
            $this->lockChosenCategories($project, $rows);
            $dates = LockedMilestoneDates::of($project->id, $packageIds);
            $changed = [];
            $refused = [];

            foreach ($rows as $index => ['id' => $id, 'fields' => $fields, 'milestones' => $milestones]) {
                $package = $packages[$id];
                $fieldsChanged = TakenReference::refuse(
                    fn () => $this->changeOpenPackage->handle($package, $fields, isLocked: true),
                    "packages.{$index}.external_reference",
                );

                try {
                    $datesChanged = $this->changeOpenPackageMilestones->handle($package, $milestones, "packages.{$index}.milestones", $dates);
                } catch (ValidationException $exception) {
                    // The other packages are still looked at, so the system hears about every date at once.
                    $refused += $exception->errors();

                    continue;
                }

                if ($fieldsChanged || $datesChanged) {
                    $changed[] = $id;
                }
            }

            return $refused === [] ? $changed : throw ValidationException::withMessages($refused);
        });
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
