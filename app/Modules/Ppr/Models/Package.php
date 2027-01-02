<?php

namespace App\Modules\Ppr\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Models\User;
use App\Modules\Ppr\Casts\IntegerArray;
use App\Modules\Ppr\Database\Factories\PackageFactory;
use App\Modules\Ppr\Enums\PackageStatus;
use App\Modules\Ppr\Enums\PurchaseType;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Something a project buys, such as "Main transformer". A package can be divided into
 * sub-packages, which can be divided again without limit.
 *
 * @property int $id
 * @property int $project_id
 * @property int|null $parent_id
 * @property string $number
 * @property list<int> $number_path
 * @property int $last_sub_number
 * @property int|null $category_id
 * @property string $title
 * @property string|null $description
 * @property int|null $owner_id
 * @property int|null $buyer_id
 * @property PackageStatus $status
 * @property PurchaseType|null $purchase_type
 * @property string|null $quantity
 * @property string|null $unit
 * @property string|null $notes
 * @property string|null $external_reference
 * @property string|null $risk_flag_reason
 * @property int|null $risk_flagged_by_id
 * @property Carbon|null $risk_flagged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(PackageFactory::class)]
class Package extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<PackageFactory> */
    use BelongsToCompany, HasFactory;

    public const string AUDIT_TYPE = 'ppr.package';

    /**
     * The number, its place in the tree, project and parent are set only by CreatePackage. The reference in another
     * system is set only through the API.
     */
    protected $fillable = ['category_id', 'title', 'description', 'status', 'purchase_type', 'quantity', 'unit', 'notes', 'external_reference'];

    protected $attributes = [
        'status' => 'draft',
        'last_sub_number' => 0,
    ];

    protected function casts(): array
    {
        return [
            'number_path' => IntegerArray::class,
            'status' => PackageStatus::class,
            'purchase_type' => PurchaseType::class,
            'quantity' => 'decimal:3',
            'risk_flagged_at' => 'datetime',
        ];
    }

    /**
     * Free text (description, notes, the reason for a risk flag) is private: the log says only that it changed.
     * Flagging and clearing the risk flag are events of their own. Not recorded: the number's place in the tree
     * and the highest sub-number given (bookkeeping of AssignPackageNumber; the number itself is recorded), who
     * flagged it (the entry's actor), and the risk level people were last told about (CheckProjectRisks; risk is
     * worked out live, never stored for display).
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, self::AUDIT_TYPE, __('Package'))
            ->text('number', __('Number'))
            ->text('title', __('Title'))
            ->reference('parent_id', __('Parent package'), fn (array $ids) => self::query()->whereKey($ids)->pluck('number', 'id')->all())
            ->reference('category_id', __('Category'), fn (array $ids) => ProjectCategory::query()
                ->whereKey($ids)
                ->get(['id', 'code', 'name'])
                ->mapWithKeys(fn (ProjectCategory $category) => [$category->id => "{$category->code} {$category->name}"])
                ->all())
            ->enum('status', __('Status'), PackageStatus::class)
            ->enum('purchase_type', __('Purchase type'), PurchaseType::class)
            ->number('quantity', __('Quantity'))
            ->text('unit', __('Unit'))
            ->text('external_reference', __('Reference in another system'))
            ->member('owner_id', __('Package owner'))
            ->member('buyer_id', __('Responsible buyer'))
            ->private('description', __('Description'))
            ->private('notes', __('Notes'))
            ->private('risk_flag_reason', __('Reason for the high-risk flag'))
            ->ignore(['project_id', 'number_path', 'last_sub_number', 'risk_flagged_by_id', 'risk_flagged_at', 'notified_risk_level'])
            ->stateColumn('risk_flagged_at', 'risk_flagged', 'risk_flag_cleared')
            ->event('risk_flagged', __('Flagged as high risk'))
            ->event('risk_flag_cleared', __('Risk flag cleared'))
            ->label(fn (self $package) => "{$package->number} {$package->title}")
            ->context(fn (self $package) => ['project_id' => $package->project_id, 'package_id' => $package->id]);
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return BelongsTo<ProjectCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ProjectCategory::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Who last marked the package as high risk by hand.
     *
     * @return BelongsTo<User, $this>
     */
    public function riskFlaggedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'risk_flagged_by_id');
    }

    /**
     * This package's dates and lead times, one row per project milestone that has any.
     *
     * @return HasMany<PackageMilestone, $this>
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(PackageMilestone::class);
    }

    /**
     * How many levels below a top-level package this one is: 0 for a top-level package.
     */
    public function depth(): int
    {
        return count($this->number_path) - 1;
    }

    /**
     * The number paths of every package above this one, from the top-level package down.
     *
     * @return list<list<int>>
     */
    public function ancestorNumberPaths(): array
    {
        $paths = [];

        for ($length = 1; $length < count($this->number_path); $length++) {
            $paths[] = array_slice($this->number_path, 0, $length);
        }

        return $paths;
    }

    /**
     * Whether a package above this one is closed or cancelled, which makes this one finished too.
     */
    public function isBelowAFinishedPackage(): bool
    {
        return self::idsBelowAFinishedPackage([$this]) !== [];
    }

    /**
     * Which of these packages have a closed or cancelled one above them. One query, however many packages.
     *
     * @param  array<array-key, self>  $packages  of one project
     * @return list<int>
     */
    public static function idsBelowAFinishedPackage(array $packages): array
    {
        // As the database writes number paths, such as "{3,2}".
        $pathsAbove = (new Collection($packages))->mapWithKeys(fn (self $package) => [
            $package->id => array_map(fn (array $path) => '{'.implode(',', $path).'}', $package->ancestorNumberPaths()),
        ]);
        $paths = $pathsAbove->flatten()->unique()->values()->all();

        if ($paths === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($paths), '?::integer[]'));
        $finishedPaths = self::query()
            ->where('project_id', array_first($packages)->project_id)
            ->whereRaw("number_path in ({$placeholders})", $paths)
            ->whereIn('status', PackageStatus::finished())
            ->toBase()
            ->pluck('number_path')->all();

        return array_values($pathsAbove->filter(fn (array $above) => array_intersect($above, $finishedPaths) !== [])->keys()->all());
    }

    /**
     * Limits a query on the packages table to this package and every package below it at any depth.
     * Number paths sort like the tree, so everything under [3, 2] lies between [3, 2] and [3, 3],
     * and the project's number path index finds it.
     */
    public function limitToItsTree(QueryBuilder $query): QueryBuilder
    {
        $path = $this->number_path;
        $nextSiblingPath = [...array_slice($path, 0, -1), $path[count($path) - 1] + 1];

        return $query
            ->where('packages.project_id', $this->project_id)
            ->whereRaw('packages.number_path >= ?::integer[] and packages.number_path < ?::integer[]', [
                '{'.implode(',', $path).'}',
                '{'.implode(',', $nextSiblingPath).'}',
            ]);
    }
}
