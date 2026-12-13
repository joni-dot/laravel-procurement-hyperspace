<?php

namespace App\Modules\Ppr\Http\Controllers\Projects;

use App\Database\Like;
use App\Http\Controllers\Controller;
use App\Http\ListFilters;
use App\Models\User;
use App\Modules\Ppr\Actions\Projects\CreateProject;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Http\Presenters\ProjectAttentionOverview;
use App\Modules\Ppr\Http\Presenters\ProjectHeader;
use App\Modules\Ppr\Http\Requests\Projects\StoreProjectRequest;
use App\Modules\Ppr\Http\Requests\Projects\UpdateProjectRequest;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectMember;
use App\Modules\Ppr\Numbering\PackageNumberFormat;
use App\Tables\ColumnSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class ProjectController extends Controller
{
    private const int PROJECTS_PER_PAGE = 25;

    public const string TABLE_KEY = 'ppr.projects';

    /**
     * The columns the list can be ordered by. "Your role" orders by the role's stored value, which sorts in the
     * same order as the English labels. A project an admin has no role in reads '' (see index()), so its plain
     * "Admin" comes before "Admin (Buyer)", as in the column, and descending is the exact reverse.
     */
    private const array SORTABLE_COLUMNS = [
        'code' => 'projects.code',
        'name' => 'projects.name',
        'my_role' => 'my_role',
        'members_count' => 'members_count',
    ];

    public function index(Request $request, ColumnSettings $columnSettings): Response
    {
        $user = $request->user();
        $search = ListFilters::search($request);
        $sort = ListFilters::sort($request, self::SORTABLE_COLUMNS, 'name');
        $isAdmin = $user->isAdmin();

        // A closure, so that saving a column choice (which asks only for hiddenColumns) doesn't run the list query.
        $projects = fn () => Project::query()
            ->visibleTo($user)
            ->select(['id', 'name', 'code'])
            // An aggregate always gives one row, so no role reads '' rather than null (which would sort last both ways).
            ->addSelect(['my_role' => ProjectMember::query()
                ->selectRaw("coalesce(max(role), '')")
                ->whereColumn('project_id', 'projects.id')
                ->where('user_id', $user->id)])
            ->withCount('members')
            ->when($search !== '', fn ($query) => $query->whereAny(['name', 'code'], 'ilike', Like::containing($search)))
            ->tap(fn ($query) => $sort->applyTo($query, 'projects.id'))
            ->paginate(self::PROJECTS_PER_PAGE)
            ->withQueryString()
            ->through(fn (Project $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'membersCount' => $project->members_count,
                'myRole' => $this->roleLabel(ProjectRole::tryFrom((string) $project->getAttribute('my_role')), $isAdmin),
            ]);

        $canCreate = $user->can('create', Project::class);

        return Inertia::render('ppr/projects/Index', [
            'projects' => $projects,
            'filters' => ['search' => $search, 'sort' => $sort->toArray()],
            'hiddenColumns' => $columnSettings->hiddenColumns($user, self::TABLE_KEY),
            'can' => ['create' => $canCreate],
            // Only loaded when the "New project" dialog opens, and only for people who may create projects.
            ...($canCreate ? ['managerOptions' => Inertia::optional(fn () => $this->managerOptions())] : []),
        ]);
    }

    /**
     * A company admin can do everything in every project whatever their project role, so the list
     * says "Admin" first and names the project role, if any, in brackets.
     */
    private function roleLabel(?ProjectRole $projectRole, bool $isAdmin): ?string
    {
        if (! $isAdmin) {
            return $projectRole?->label();
        }

        return $projectRole === null
            ? __('Admin')
            : __('Admin (:role)', ['role' => $projectRole->label()]);
    }

    public function store(StoreProjectRequest $request, CreateProject $createProject): RedirectResponse
    {
        $project = $createProject->handle(
            name: $request->validated('name'),
            code: $request->validated('code'),
            description: $request->validated('description'),
            manager: User::findOrFail($request->integer('manager_id')),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Project created.')]);

        return to_route('projects.show', $project);
    }

    public function show(Request $request, Project $project): Response
    {
        $membersByRole = $project->members()
            ->selectRaw('role, count(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');

        return Inertia::render('ppr/projects/Show', [
            'project' => ProjectHeader::for($project, $request->user()),
            'description' => $project->description,
            'team' => array_map(fn (ProjectRole $role) => [
                'role' => $role->label(),
                'count' => (int) ($membersByRole[$role->value] ?? 0),
            ], ProjectRole::cases()),
            'risk' => [
                'amberDays' => $project->risk_amber_days,
                'redDays' => $project->risk_red_days,
            ],
            'exampleNumbers' => $this->exampleNumbers($project),
            // Deferred: it reads every package, so the tab opens first and the numbers follow.
            'attention' => Inertia::defer(fn () => ProjectAttentionOverview::for($project)),
        ]);
    }

    public function edit(Request $request, Project $project): Response
    {
        return Inertia::render('ppr/projects/Edit', [
            'project' => ProjectHeader::for($project, $request->user()),
            'details' => [
                'name' => $project->name,
                'code' => $project->code,
                'description' => $project->description,
                'riskAmberDays' => $project->risk_amber_days,
                'riskRedDays' => $project->risk_red_days,
            ],
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        $project->fill($request->safe()->only(['name', 'code', 'description']));
        $project->risk_amber_days = $request->integer('risk_amber_days');
        $project->risk_red_days = $request->integer('risk_red_days');
        $project->save();

        if ($project->wasChanged(['risk_amber_days', 'risk_red_days'])) {
            CheckProjectRisks::dispatch($project->id, $request->user()->id);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Project saved.')]);

        return back();
    }

    /**
     * @return Collection<int, array{id: int, name: string, email: string}>
     */
    private function managerOptions(): Collection
    {
        return User::query()
            ->activeInCurrentCompany()
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]);
    }

    /**
     * What the next package and its first sub-package will be numbered, using the first category's code.
     *
     * @return array{package: string, subPackage: string}
     */
    private function exampleNumbers(Project $project): array
    {
        $categoryCode = $project->categories()->orderBy('code')->value('code') ?? PackageNumberFormat::EXAMPLE_CATEGORY_CODE;
        $format = $project->numberFormat();

        return [
            'package' => $format->format($project->nextRunningNumber(), $categoryCode),
            'subPackage' => $format->format($project->nextRunningNumber(), $categoryCode, 1),
        ];
    }
}
