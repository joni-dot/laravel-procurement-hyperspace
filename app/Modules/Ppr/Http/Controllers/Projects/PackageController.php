<?php

namespace App\Modules\Ppr\Http\Controllers\Projects;

use App\Forms\FormVersion;
use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\User;
use App\Modules\Ppr\Actions\Packages\CreatePackage;
use App\Modules\Ppr\Actions\Packages\LockChosenCategory;
use App\Modules\Ppr\Actions\Packages\NotifyNewPackageAssignees;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Enums\ProjectRole;
use App\Modules\Ppr\Enums\PurchaseType;
use App\Modules\Ppr\Forms\PackageEditForm;
use App\Modules\Ppr\Http\Presenters\PackageListRisk;
use App\Modules\Ppr\Http\Presenters\PackageListSchedule;
use App\Modules\Ppr\Http\Presenters\PackageRiskOverview;
use App\Modules\Ppr\Http\Presenters\PackageScheduleOverview;
use App\Modules\Ppr\Http\Presenters\ProjectHeader;
use App\Modules\Ppr\Http\Requests\Packages\StorePackageRequest;
use App\Modules\Ppr\Http\Requests\Packages\UpdatePackageRequest;
use App\Modules\Ppr\Jobs\CheckProjectRisks;
use App\Modules\Ppr\Models\Package;
use App\Modules\Ppr\Models\Project;
use App\Modules\Ppr\Models\ProjectCategory;
use App\Modules\Ppr\Packages\PackageFields;
use App\Modules\Ppr\Policies\PackagePolicy;
use App\Modules\Ppr\Risk\ProjectRisks;
use App\Modules\Ppr\Scheduling\ProjectSchedules;
use App\Pages\PageSections;
use App\Tables\ColumnSettings;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PackageController extends Controller
{
    /** The list's name in the person's saved column choices. */
    public const string TABLE_KEY = 'ppr.packages';

    /**
     * The whole package tree at once: the page filters, orders and folds it without asking the server
     * again. The tree is deferred: it is the slow part with thousands of packages, so the page opens
     * without it and asks for it in a second request right away.
     */
    public function index(Request $request, Project $project, ColumnSettings $columnSettings): Response
    {
        $user = $request->user();
        // Read once, so the rows' risks and due dates and the "today" the list filters with are the same day,
        // even when the request runs across midnight.
        $today = now('UTC')->toDateString();

        return Inertia::render('ppr/projects/packages/Index', [
            'project' => ProjectHeader::for($project, $user),
            'packages' => Inertia::defer(fn () => $this->packageTree($project, $user, $today)),
            // The day the rows' due dates were worked out for, so the "due soon" filter counts from the same day as
            // the dashboard, whatever the browser's clock says. Loaded in the same request as the tree.
            'today' => Inertia::defer(fn () => $today),
            'categories' => $this->categories($project),
            'categoryRequired' => $project->number_includes_category,
            'statuses' => PackageStatus::options(),
            'purchaseTypes' => PurchaseType::options(),
            // With the page, not deferred, so the placeholder table shows the person's columns from the start;
            // a closure, so the tree's own reload doesn't read it again.
            'hiddenColumns' => fn () => $columnSettings->hiddenColumns($user, self::TABLE_KEY),
            'can' => ['create' => $user->can('create', [Package::class, $project])],
        ]);
    }

    public function store(StorePackageRequest $request, Project $project, CreatePackage $createPackage, LockChosenCategory $lockChosenCategory): RedirectResponse
    {
        $package = DB::transaction(function () use ($request, $project, $createPackage, $lockChosenCategory): Package {
            // The project first and the category last, in the order every save takes them, so none wait for each other.
            $numberIncludesCategory = Project::query()->lockForUpdate()->findOrFail($project->id)->number_includes_category;
            $parent = $request->filled('parent_id') ? $project->packages()->lockForUpdate()->findOrFail($request->integer('parent_id')) : null;
            $categoryId = $this->chosenCategoryId($request, $parent);

            // The form was checked before the lock, and the project's numbering may have been changed in between.
            if ($numberIncludesCategory && $parent === null && $categoryId === null) {
                throw ValidationException::withMessages(['category_id' => PackageFields::messages()['category_id.required']]);
            }

            return $createPackage->handle(
                project: $project,
                title: $request->validated('title'),
                category: $categoryId === null ? null : $lockChosenCategory->handle($project->id, $categoryId, PackageFields::categoryRemoved()),
                parent: $parent,
            );
        });
        // Its first check only stores its level, so later changes have something to compare with.
        CheckProjectRisks::dispatch($project->id, $request->user()->id, savedPackageIds: [$package->id]);

        // Shown next to the quick add box rather than as a toast, which covered the rows just added.
        Inertia::flash('added', __('Package :number added.', ['number' => $package->number]));

        return back();
    }

    public function show(Request $request, Project $project, Package $package): Response
    {
        $user = $request->user();
        // Read once, so the timeline's today and the risk shown next to it are the same day.
        $today = now('UTC')->toDateString();
        // Asked by two props, read at most once, and not at all when a section reloads alone.
        $belowAFinishedPackage = null;
        $isBelowAFinishedPackage = function () use ($package, &$belowAFinishedPackage): bool {
            return $belowAFinishedPackage ??= $package->isBelowAFinishedPackage();
        };

        // Every prop is a closure, so a section that reloads alone (a supplier search) works out nothing else.
        return Inertia::render('ppr/projects/packages/Show', [
            'project' => fn () => ProjectHeader::for($project, $user),
            'package' => fn () => $this->details($package),
            'ancestors' => fn () => $this->ancestors($project, $package),
            'schedule' => fn () => PackageScheduleOverview::for($project, $package, $today, $isBelowAFinishedPackage()),
            'risk' => fn () => PackageRiskOverview::for($project, $package, $today, $isBelowAFinishedPackage()),
            'subPackages' => fn () => $this->subPackages($package),
            'categories' => fn () => $this->categories($project),
            'can' => fn () => [
                'update' => $user->can('update', $package),
                'create' => $user->can('create', [Package::class, $project]),
            ],
            // Other modules' sections, such as the suppliers asked for a quote.
            ...app(PageSections::class)->props('ppr.package', $user, ['project' => $project, 'package' => $package]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function details(Package $package): array
    {
        // As the company knows them: someone who has left keeps the name they had then.
        $package->load([
            'category:id,code,name',
            'owner' => fn (BelongsTo $owner) => $owner->withNameKnownToCurrentCompany(),
            'buyer' => fn (BelongsTo $buyer) => $buyer->withNameKnownToCurrentCompany(),
        ]);

        return [
            'id' => $package->id,
            'parentId' => $package->parent_id,
            'number' => $package->number,
            'title' => $package->title,
            'category' => $package->category?->only(['id', 'code', 'name']),
            'status' => $package->status,
            'statusLabel' => $package->status->label(),
            'purchaseType' => $package->purchase_type?->label(),
            'ownerName' => $package->owner?->name,
            'buyerName' => $package->buyer?->name,
            'quantity' => $package->quantity,
            'unit' => $package->unit,
            'description' => $package->description,
            'notes' => $package->notes,
        ];
    }

    public function edit(Request $request, Project $project, Package $package): Response
    {
        $canAssignPeople = $request->user()->can('create', [Package::class, $project]);
        $package->load([
            'owner' => fn (BelongsTo $owner) => $owner->withNameKnownToCurrentCompany(),
            'buyer' => fn (BelongsTo $buyer) => $buyer->withNameKnownToCurrentCompany(),
        ]);

        return Inertia::render('ppr/projects/packages/Edit', [
            'project' => ProjectHeader::for($project, $request->user()),
            'package' => [
                'id' => $package->id,
                'number' => $package->number,
                'title' => $package->title,
                'categoryId' => $package->category_id,
                'status' => $package->status,
                'purchaseType' => $package->purchase_type,
                'ownerId' => $package->owner_id,
                'ownerName' => $package->owner?->name,
                'buyerId' => $package->buyer_id,
                'buyerName' => $package->buyer?->name,
                'quantity' => $package->quantity,
                'unit' => $package->unit,
                'description' => $package->description,
                'notes' => $package->notes,
            ],
            'categories' => $this->categories($project),
            'categoryRequired' => $project->number_includes_category && $package->parent_id === null,
            'statuses' => PackageStatus::options(),
            'purchaseTypes' => PurchaseType::options(),
            'formVersion' => FormVersion::of(PackageEditForm::values($package)),
            'canAssignPeople' => $canAssignPeople,
            // People are listed only for those who may choose them.
            'ownerOptions' => $canAssignPeople ? $this->peopleToChoose($project, ProjectRole::owningPackages(), $package->owner_id) : [],
            'buyerOptions' => $canAssignPeople ? $this->peopleToChoose($project, ProjectRole::buyingPackages(), $package->buyer_id) : [],
        ]);
    }

    public function update(UpdatePackageRequest $request, Project $project, Package $package, LockChosenCategory $lockChosenCategory, NotifyNewPackageAssignees $notifyNewAssignees): RedirectResponse
    {
        DB::transaction(function () use ($request, $package, $lockChosenCategory): void {
            $current = Package::query()->whereKey($package->id)->lockForUpdate()->firstOrFail();
            FormVersion::ensureCurrent($request->formVersion(), PackageEditForm::values($current), PackageEditForm::outdatedMessage());

            $package->fill($request->safe()->except(['owner_id', 'buyer_id', 'quantity_meaning', FormVersion::FIELD]));

            if ($package->category_id !== null && $package->isDirty('category_id')) {
                $lockChosenCategory->handle($package->project_id, $package->category_id, PackageFields::categoryRemoved());
            }

            // Left out of the validated data for package owners: they may update their package, but not hand it to someone else.
            if ($request->safe()->has('owner_id')) {
                $package->owner_id = $request->validated('owner_id');
            }

            if ($request->safe()->has('buyer_id')) {
                $package->buyer_id = $request->validated('buyer_id');
            }

            $package->save();
        });
        $notifyNewAssignees->handle($package, $request->user());
        CheckProjectRisks::dispatch($project->id, $request->user()->id, savedPackageIds: [$package->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Package saved.')]);

        return to_route('projects.packages.show', [$project, $package]);
    }

    /**
     * Every package of the project in tree order, read as plain rows because a project can have thousands.
     * Each row is an object, not an array, because Inertia inspects every value inside arrays one by one:
     * with 3,000 packages that alone took 0.1 seconds, and over a second with its development tools on.
     *
     * @return array<int, object>
     */
    private function packageTree(Project $project, User $user, string $today): array
    {
        /** @var PackagePolicy $policy */
        $policy = Gate::getPolicyFor(Package::class);

        // The risk rules' query, with the list's own columns added, so the rows are read once.
        $rows = ProjectRisks::packageRows($project)
            ->leftJoin('project_categories as categories', 'categories.id', '=', 'packages.category_id')
            ->addSelect([
                'packages.number', 'packages.title', 'packages.purchase_type', 'packages.category_id',
                DB::raw('array_length(packages.number_path, 1) - 1 as depth'),
                'categories.code as category_code',
                DB::raw(Membership::nameOnRecordsSql('owner_memberships', 'owners').' as owner_name'),
                DB::raw(Membership::nameOnRecordsSql('buyer_memberships', 'buyers').' as buyer_name'),
            ])
            ->get();
        $schedules = ProjectSchedules::for($project, $rows, $today);
        $columns = PackageListSchedule::for($schedules);
        $risks = ProjectRisks::fromRows($project, $rows, $schedules);

        return $rows
            ->map(fn (object $row) => (object) [
                'id' => $row->id,
                'parentId' => $row->parent_id,
                'depth' => $row->depth,
                'number' => $row->number,
                'title' => $row->title,
                'categoryId' => $row->category_id,
                'categoryCode' => $row->category_code,
                'status' => $row->status,
                'purchaseType' => $row->purchase_type,
                'ownerName' => $row->owner_name,
                'buyerName' => $row->buyer_name,
                // Asked directly instead of through Gate: the same rule, several times faster for thousands of rows.
                'canEdit' => $policy->updateOwnedBy($user, $project, $row->owner_id),
                'risk' => PackageListRisk::for($risks[$row->id], $row->risk_flag_reason, $schedules),
                ...$columns[$row->id],
            ])
            ->all();
    }

    /**
     * A sub-package gets its parent's category unless another one, or none, is chosen.
     */
    private function chosenCategoryId(StorePackageRequest $request, ?Package $parent): ?int
    {
        if ($parent !== null && ! $request->exists('category_id')) {
            return $parent->category_id;
        }

        return $request->filled('category_id') ? $request->integer('category_id') : null;
    }

    /**
     * @return Collection<int, array{id: int, code: string, name: string}>
     */
    private function categories(Project $project): Collection
    {
        return $project->categories()
            ->orderBy('code')
            ->get(['id', 'code', 'name'])
            ->map(fn (ProjectCategory $category) => ['id' => $category->id, 'code' => $category->code, 'name' => $category->name]);
    }

    /**
     * Every package above this one, from the top-level package down, found with one query.
     *
     * @return Collection<int, array{id: int, number: string, title: string}>
     */
    private function ancestors(Project $project, Package $package): Collection
    {
        $paths = array_map(fn (array $path) => '{'.implode(',', $path).'}', $package->ancestorNumberPaths());

        if ($paths === []) {
            return collect();
        }

        $placeholders = implode(', ', array_fill(0, count($paths), '?::integer[]'));

        return $project->packages()
            ->whereRaw("number_path in ({$placeholders})", $paths)
            ->orderBy('number_path')
            ->get(['id', 'number', 'title'])
            ->map(fn (Package $ancestor) => ['id' => $ancestor->id, 'number' => $ancestor->number, 'title' => $ancestor->title]);
    }

    /**
     * @return Collection<int, array{id: int, number: string, title: string, categoryCode: string|null, status: PackageStatus}>
     */
    private function subPackages(Package $package): Collection
    {
        return $package->children()
            ->with('category:id,code')
            ->orderBy('number_path')
            ->get(['id', 'number', 'title', 'category_id', 'status'])
            ->map(fn (Package $child) => [
                'id' => $child->id,
                'number' => $child->number,
                'title' => $child->title,
                'categoryCode' => $child->category?->code,
                'status' => $child->status,
            ]);
    }

    /**
     * Active project members with one of the roles, plus the person chosen now, so the form still shows them
     * after they are deactivated, with the name and address they had when they left.
     *
     * @param  list<ProjectRole>  $roles
     * @return Collection<int, array{id: int, name: string, email: string}>
     */
    private function peopleToChoose(Project $project, array $roles, ?int $currentId): Collection
    {
        return User::query()
            ->join('project_members', 'project_members.user_id', '=', 'users.id')
            ->join('memberships', fn (JoinClause $join) => $join
                ->on('memberships.company_id', '=', 'project_members.company_id')
                ->on('memberships.user_id', '=', 'users.id'))
            ->where('project_members.project_id', $project->id)
            ->whereIn('project_members.role', array_map(fn (ProjectRole $role) => $role->value, $roles))
            ->where(fn ($people) => $people
                ->where(fn ($active) => $active
                    ->whereNull('users.deactivated_at')
                    ->whereNotNull('memberships.joined_at')
                    ->whereNull('memberships.deactivated_at'))
                ->orWhere('users.id', $currentId))
            ->select('users.id')
            ->selectRaw(Membership::nameOnRecordsSql().' as name')
            ->selectRaw(Membership::emailOnRecordsSql().' as email')
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email]);
    }
}
