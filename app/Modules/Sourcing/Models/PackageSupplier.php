<?php

namespace App\Modules\Sourcing\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Ppr\Models\Package;
use App\Modules\Sourcing\Database\Factories\PackageSupplierFactory;
use App\Modules\Sourcing\Enums\QuoteStatus;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A supplier on a project package: asked for a quote, with an offer, declined, or chosen.
 *
 * @property int $id
 * @property int $package_id
 * @property int $supplier_id
 * @property QuoteStatus $status
 * @property string|null $note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Package $package
 * @property-read Supplier $supplier
 */
#[UseFactory(PackageSupplierFactory::class)]
class PackageSupplier extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<PackageSupplierFactory> */
    use HasFactory;

    protected $fillable = ['status', 'note'];

    /**
     * Named after the supplier, with the name it had then. The note is free text, so the log says only that it
     * changed. Load the package and supplier before saving, or the save reads them.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'sourcing.package_supplier', __('Supplier on the package'))
            ->reference('supplier_id', __('Supplier'), fn (array $ids) => Supplier::query()->whereKey($ids)->pluck('name', 'id')->all())
            ->enum('status', __('Status'), QuoteStatus::class)
            ->private('note', __('Note'))
            ->ignore(['package_id'])
            ->event('deleted', __('Removed'))
            ->label(fn (self $packageSupplier) => $packageSupplier->supplier->name)
            ->context(fn (self $packageSupplier) => [
                'project_id' => $packageSupplier->package->project_id,
                'package_id' => $packageSupplier->package_id,
                'supplier_id' => $packageSupplier->supplier_id,
            ]);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => QuoteStatus::class,
        ];
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
