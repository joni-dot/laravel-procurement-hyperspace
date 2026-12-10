<?php

namespace App\Modules\Srm\Http\Controllers\Suppliers;

use App\Forms\FormVersion;
use App\Http\Controllers\Controller;
use App\Http\ListFilters;
use App\Models\User;
use App\Modules\Srm\Actions\Suppliers\SaveSupplier;
use App\Modules\Srm\Comments\CommentFeed;
use App\Modules\Srm\Compliance\SupplierRisk;
use App\Modules\Srm\Enums\Currency;
use App\Modules\Srm\Enums\DeliveryTerm;
use App\Modules\Srm\Enums\RiskLevel;
use App\Modules\Srm\Enums\SupplierStatus;
use App\Modules\Srm\Http\Requests\Suppliers\SupplierRequest;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\Comment;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\RatingCriterion;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Models\SupplierSpend;
use App\Modules\Srm\Suppliers\SupplierDetails;
use App\Modules\Srm\Suppliers\SupplierEditForm;
use App\Pages\PageSections;
use App\Tables\ColumnSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\Intl\Countries;

class SupplierController extends Controller
{
    private const int SUPPLIERS_PER_PAGE = 25;

    public const string TABLE_KEY = 'srm.suppliers';

    /** The two tables on the supplier page. */
    public const string CONTRACTS_TABLE_KEY = 'srm.contracts';

    public const string CERTIFICATES_TABLE_KEY = 'srm.certificates';

    /** The columns the list can be ordered by. Risk and categories are worked out after the query, so not these. */
    private const array SORTABLE_COLUMNS = [
        'name' => 'suppliers.name',
        'supplier_number' => 'suppliers.supplier_number',
        // The cell shows "city, country"; the country is sorted by its code, the nearest the database has to its name.
        'location' => "concat_ws(', ', nullif(suppliers.city, ''), suppliers.country_code)",
        'latest_rating_score' => 'suppliers.latest_rating_score',
        'status' => 'suppliers.status',
    ];

    public function index(Request $request, SupplierRisk $supplierRisk, ColumnSettings $columnSettings): Response
    {
        $sort = ListFilters::sort($request, self::SORTABLE_COLUMNS, 'name');
        $canViewContracts = $request->user()->can('viewDetails', Contract::class);

        $filters = [
            'search' => ListFilters::search($request),
            'status' => ListFilters::choice($request, 'status', SupplierStatus::class),
            'risk' => ListFilters::choice($request, 'risk', RiskLevel::class),
            'category' => $request->integer('category') ?: null,
            'archived' => $request->boolean('archived'),
            'missing_certificates' => $request->boolean('missing_certificates'),
            'certificates_expiring' => $request->boolean('certificates_expiring'),
            'rating_overdue' => $request->boolean('rating_overdue'),
            'contracts_action_soon' => $canViewContracts && $request->boolean('contracts_action_soon'),
            'sort' => $sort->toArray(),
        ];

        // A closure, so that saving a column choice (which asks only for hiddenColumns) doesn't run the list query.
        $suppliers = function () use ($filters, $sort, $supplierRisk) {
            $suppliers = Supplier::query()
                ->select(['id', 'name', 'supplier_number', 'status', 'country_code', 'city', 'latest_rating_score', 'risk_override'])
                ->with('categories:id,name')
                ->when(
                    $filters['archived'],
                    fn ($query) => $query->whereNotNull('archived_at'),
                    fn ($query) => $query->whereNull('archived_at'),
                )
                ->when($filters['search'] !== '', fn ($query) => $query->search($filters['search']))
                ->when($filters['status'], fn ($query, $status) => $query->where('status', $status))
                ->when($filters['risk'], fn ($query, $level) => $query->withRiskLevel($level))
                ->when($filters['category'], fn ($query, $categoryId) => $query->whereRelation('categories', 'categories.id', $categoryId))
                ->when($filters['missing_certificates'], fn ($query) => $query->missingRequiredCertificates())
                ->when($filters['certificates_expiring'], fn ($query) => $query->withExpiringCertificateNotReplaced())
                ->when($filters['rating_overdue'], fn ($query) => $query->ratingOverdue())
                ->when($filters['contracts_action_soon'], fn ($query) => $query->whereHas('contracts', fn ($contracts) => $contracts->needingActionSoon()))
                ->tap(fn ($query) => $sort->applyTo($query, 'suppliers.id'))
                ->paginate(self::SUPPLIERS_PER_PAGE)
                ->withQueryString();

            $risks = $supplierRisk->assess($suppliers->getCollection());

            $suppliers->through(fn (Supplier $supplier) => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'supplier_number' => $supplier->supplier_number,
                'status' => $supplier->status,
                'country' => Countries::getName($supplier->country_code, app()->getLocale()),
                'city' => $supplier->city,
                'categories' => $supplier->categories->pluck('name'),
                'missing_certificates' => $risks[$supplier->id]['missing_certificates'],
                'latest_rating_score' => $supplier->latest_rating_score,
                'risk_level' => $risks[$supplier->id]['level'],
            ]);

            return $suppliers;
        };

        return Inertia::render('srm/suppliers/Index', [
            'suppliers' => $suppliers,
            'filters' => $filters,
            'statuses' => SupplierStatus::options(),
            'riskLevels' => RiskLevel::options(),
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'hiddenColumns' => $columnSettings->hiddenColumns($request->user(), self::TABLE_KEY),
            'can' => [
                'create' => $request->user()->can('create', Supplier::class),
                'viewContracts' => $canViewContracts,
            ],
        ]);
    }

    public function show(Request $request, Supplier $supplier, SupplierDetails $supplierDetails, CommentFeed $commentFeed, ColumnSettings $columnSettings): Response
    {
        $canViewContracts = $request->user()->can('viewDetails', Contract::class);
        $canViewSpend = $request->user()->can('viewAny', SupplierSpend::class);

        // Closures, so that "show older comments" reloads only the comments.
        return Inertia::render('srm/suppliers/Show', [
            'supplier' => fn () => $supplierDetails->for($supplier, $request->user()),
            'comments' => fn () => $commentFeed->forSupplier($supplier, $request->user(), CommentFeed::requestedLimit($request)),
            'ratingCriteria' => fn () => RatingCriterion::query()->inUse()->orderBy('name')->get(['id', 'name']),
            'riskLevels' => RiskLevel::options(),
            'currencies' => Currency::options(),
            'certificateTypes' => fn () => CertificateType::query()->orderBy('name')->get(['id', 'name']),
            'hiddenColumns' => fn () => $columnSettings->hiddenColumnsFor($request->user(), [self::CONTRACTS_TABLE_KEY, self::CERTIFICATES_TABLE_KEY]),
            'can' => [
                'update' => $request->user()->can('update', $supplier),
                'archive' => $request->user()->can('archive', $supplier),
                'restore' => $request->user()->can('restore', $supplier),
                'comment' => $request->user()->can('create', [Comment::class, $supplier]),
                'viewContracts' => $canViewContracts,
                'viewSpend' => $canViewSpend,
            ],
            // Other modules' sections, such as the project packages the supplier is on.
            ...app(PageSections::class)->props('srm.supplier', $request->user(), ['supplier' => $supplier]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('srm/suppliers/Create', $this->formOptions());
    }

    public function store(SupplierRequest $request, SaveSupplier $saveSupplier): RedirectResponse
    {
        $supplier = $saveSupplier->handle(new Supplier($request->supplierAttributes()), $request->categories());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier created.')]);

        return to_route('suppliers.show', $supplier);
    }

    public function edit(Request $request, Supplier $supplier): Response|RedirectResponse
    {
        // The form's Reload after the supplier was archived meanwhile: its page says so and offers Restore. The
        // refused save itself comes back here first and stays on the form, so what was typed isn't lost.
        if ($supplier->isArchived() && ! $this->showsRefusedSave($request)) {
            Inertia::flash('toast', ['type' => 'info', 'message' => __('This supplier is archived. Restore it to make changes.')]);

            return to_route('suppliers.show', $supplier);
        }

        $values = SupplierEditForm::values($supplier);

        return Inertia::render('srm/suppliers/Edit', [
            ...$this->formOptions(),
            'supplier' => ['id' => $supplier->id, ...$values],
            'formVersion' => FormVersion::of($values),
        ]);
    }

    public function update(SupplierRequest $request, Supplier $supplier, SaveSupplier $saveSupplier): RedirectResponse
    {
        DB::transaction(function () use ($request, $supplier, $saveSupplier): void {
            $current = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();
            SupplierEditForm::ensureNotArchived($current);
            FormVersion::ensureCurrent($request->formVersion(), SupplierEditForm::values($current), SupplierEditForm::outdatedMessage());

            $saveSupplier->handle($supplier->fill($request->supplierAttributes()), $request->categories());
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Supplier updated.')]);

        return to_route('suppliers.show', $supplier);
    }

    /** A save refused because the form is outdated (SupplierEditForm), whose message the form shows once. */
    private function showsRefusedSave(Request $request): bool
    {
        $errors = $request->session()->get('errors');

        return $errors instanceof ViewErrorBag && $errors->getBag('default')->has(FormVersion::FIELD);
    }

    /**
     * The choices shown in the supplier form's drop-downs.
     *
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'statuses' => SupplierStatus::options(),
            'responsibleUsers' => User::query()
                ->activeBuyersAndAdmins()
                ->orderBy('name')
                ->get(['id', 'name']),
            'countries' => collect(Countries::getNames(app()->getLocale()))
                ->map(fn (string $name, string $code) => ['value' => $code, 'label' => $name])
                ->values(),
            'currencies' => Currency::options(),
            'deliveryTerms' => DeliveryTerm::options(),
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
        ];
    }
}
