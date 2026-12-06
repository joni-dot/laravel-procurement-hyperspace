<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Srm\Database\Factories\SupplierSpendFactory;
use App\Modules\Srm\Enums\Currency;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $supplier_id
 * @property int $year
 * @property string $amount
 * @property Currency $currency_code
 */
#[Fillable(['year', 'amount', 'currency_code'])]
#[UseFactory(SupplierSpendFactory::class)]
class SupplierSpend extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<SupplierSpendFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'currency_code' => Currency::class,
        ];
    }

    /**
     * Spend is only for buyers and admins: SupplierAuditKind keeps these entries from everyone else.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.spend', __('Spend'))
            ->number('year', __('Year'))
            ->money('amount', __('Amount'))
            ->enum('currency_code', __('Currency'), Currency::class)
            ->ignore(['supplier_id'])
            ->label(fn (self $spend) => (string) $spend->year)
            ->context(fn (self $spend) => ['supplier_id' => $spend->supplier_id]);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
