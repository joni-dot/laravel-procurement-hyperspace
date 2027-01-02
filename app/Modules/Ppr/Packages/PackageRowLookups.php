<?php

namespace App\Modules\Ppr\Packages;

use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;

/**
 * What the rules of PackageApiFields look up in the project, read once for a request that changes many packages.
 * Without it each package would cost a query for its category and one for its reference.
 */
final readonly class PackageRowLookups
{
    /**
     * @param  list<int>  $categoryIds  the project's categories
     * @param  array<array-key, int>  $packageIdsByReference  the package that has it, per reference sent that is taken
     */
    private function __construct(
        public array $categoryIds,
        private array $packageIdsByReference,
    ) {}

    /**
     * @param  array<mixed>  $references  as sent, not checked yet
     */
    public static function for(Project $project, array $references): self
    {
        // Anything else is refused by the rules before a lookup.
        $references = array_filter($references, fn (mixed $reference) => is_string($reference) && mb_strlen($reference) <= PackageApiFields::MAX_REFERENCE_LENGTH);

        return new self(
            array_values($project->categories()->pluck('id')->all()),
            $references === [] ? [] : $project->packages()->whereIn('external_reference', $references)->pluck('id', 'external_reference')->all(),
        );
    }

    public function isTakenByAnother(string $reference, ?Package $package): bool
    {
        $takenBy = $this->packageIdsByReference[$reference] ?? null;

        return $takenBy !== null && $takenBy !== $package?->id;
    }
}
