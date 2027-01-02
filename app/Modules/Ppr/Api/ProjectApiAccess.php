<?php

namespace App\Modules\Ppr\Api;

use App\Api\ApiScope;
use App\Api\ApiScopeRecords;
use App\Companies\CurrentCompany;
use App\Models\ApiClient;
use App\Modules\Ppr\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Read projects": an API client reads only the projects an admin picked for it on the API clients page,
 * kept in api_client_projects. Project::readableByApiClient() is the query the API uses.
 */
final class ProjectApiAccess implements ApiScopeRecords
{
    public const string SCOPE = 'projects:read';

    /** Adds and changes packages of the same picked projects: a client never writes to a project it can't read. */
    public const string WRITE_SCOPE = 'projects:write';

    public function scope(): ApiScope
    {
        return new ApiScope(
            self::SCOPE,
            fn () => __('Read projects'),
            fn () => __('The projects picked below, with their packages: numbers, titles, categories, status, milestone dates and risk. With Read suppliers too, also the suppliers asked for a quote on each package and their status. No names of people, notes or the reasons typed for risk flags.'),
            $this,
        );
    }

    public function writeScope(): ApiScope
    {
        return new ApiScope(
            self::WRITE_SCOPE,
            fn () => __('Write projects'),
            fn () => __('Add packages to the picked projects and change them: title, description, category, status, purchase type, quantity, reference in the other system and milestone dates. With Read suppliers too, also add suppliers to packages and change their status. Not owners, buyers, notes, risk flags or planned dates already set, and never close or cancel a package.'),
            // A client answers with the package it changed, and finds packages to change by reading them.
            requires: [self::SCOPE],
        );
    }

    public function key(): string
    {
        return 'projects';
    }

    public function label(): string
    {
        return __('Projects');
    }

    public function options(): array
    {
        return array_values($this->projectsInOrder(Project::query())
            ->map(fn (Project $project) => ['id' => $project->id, 'label' => $this->labelOf($project)])
            ->all());
    }

    public function chosenFor(Collection $clients): array
    {
        $chosen = array_fill_keys($clients->pluck('id')->all(), []);

        if ($chosen === []) {
            return [];
        }

        DB::table('api_client_projects')
            ->whereIn('api_client_id', array_keys($chosen))
            ->orderBy('project_id')
            ->get(['api_client_id', 'project_id'])
            ->each(function (object $row) use (&$chosen): void {
                $chosen[$row->api_client_id][] = (int) $row->project_id;
            });

        return $chosen;
    }

    /**
     * The open company is read here, not kept: this object lives in ApiScopes as long as the app, while the
     * open company is renewed for every request and job.
     */
    public function rules(): array
    {
        return [
            'integer',
            Rule::exists('projects', 'id')->where('company_id', app(CurrentCompany::class)->id() ?? 0),
        ];
    }

    public function labels(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values($this->projectsInOrder(Project::query()->whereIn('id', $ids))
            ->map(fn (Project $project) => $this->labelOf($project))
            ->all());
    }

    public function replace(ApiClient $client, array $ids): void
    {
        DB::table('api_client_projects')
            ->where('api_client_id', $client->id)
            ->whereNotIn('project_id', $ids)
            ->delete();

        DB::table('api_client_projects')->insertOrIgnore(array_map(fn (int $projectId) => [
            'company_id' => $client->company_id,
            'api_client_id' => $client->id,
            'project_id' => $projectId,
        ], $ids));
    }

    /**
     * @param  Builder<Project>  $query
     * @return Collection<int, Project>
     */
    private function projectsInOrder(Builder $query): Collection
    {
        return $query->orderBy('code')->get(['id', 'code', 'name'])->toBase();
    }

    private function labelOf(Project $project): string
    {
        return "{$project->code} {$project->name}";
    }
}
