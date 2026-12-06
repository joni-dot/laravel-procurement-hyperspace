<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Models\User;
use App\Modules\Srm\Database\Factories\ContractFactory;
use App\Modules\Srm\Enums\ContractHealth;
use App\Modules\Srm\Enums\ContractStatus;
use App\Modules\Srm\Enums\ContractValuePeriod;
use App\Modules\Srm\Enums\Currency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $supplier_id
 * @property int|null $owner_user_id
 * @property string $title
 * @property string|null $contract_number
 * @property int $contract_type_id
 * @property ContractStatus $status
 * @property CarbonImmutable|null $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property bool $auto_renews
 * @property int|null $renewal_term_months
 * @property int|null $notice_period_days
 * @property string|null $value
 * @property Currency|null $currency_code
 * @property ContractValuePeriod|null $value_period
 * @property string|null $notes
 * @property CarbonImmutable|null $action_by Calculated by the database; read-only.
 */
#[Fillable([
    'owner_user_id', 'title', 'contract_number', 'contract_type_id', 'status', 'starts_on', 'ends_on',
    'auto_renews', 'renewal_term_months', 'notice_period_days',
    'value', 'currency_code', 'value_period', 'notes',
])]
#[UseFactory(ContractFactory::class)]
class Contract extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ContractStatus::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'action_by' => 'date',
            'auto_renews' => 'boolean',
            'value' => 'decimal:2',
            'currency_code' => Currency::class,
            'value_period' => ContractValuePeriod::class,
        ];
    }

    /**
     * Every entry about a contract carries its contract_id, so only people who may see contract details see
     * them. Notes are free text; the last day to act is worked out from the dates. Reminders are recorded by
     * SaveContract as the days chosen.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.contract', __('Contract'))
            ->text('title', __('Title'))
            ->text('contract_number', __('Contract number'))
            ->reference('contract_type_id', __('Type'), fn (array $ids) => ContractType::query()->whereKey($ids)->pluck('name', 'id')->all())
            ->enum('status', __('Status'), ContractStatus::class)
            ->member('owner_user_id', __('Contract owner'))
            ->date('starts_on', __('Start date'))
            ->date('ends_on', __('End date'))
            ->boolean('auto_renews', __('Renews automatically unless cancelled'))
            ->number('renewal_term_months', __('Renews for (months)'))
            ->number('notice_period_days', __('Notice period (days)'))
            ->money('value', __('Value'))
            ->enum('currency_code', __('Currency'), Currency::class)
            ->enum('value_period', __('Period'), ContractValuePeriod::class)
            ->private('notes', __('Notes'))
            ->list('reminders', __('Reminders (days before)'))
            ->ignore(['supplier_id', 'action_by'])
            ->label(fn (self $contract) => $contract->title)
            ->context(fn (self $contract) => ['supplier_id' => $contract->supplier_id, 'contract_id' => $contract->id]);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<ContractType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ContractType::class, 'contract_type_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /**
     * @return HasMany<ContractReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(ContractReminder::class);
    }

    /**
     * @return HasMany<Document, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /**
     * @return HasMany<Comment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function health(): ContractHealth
    {
        return match (true) {
            $this->status === ContractStatus::Draft => ContractHealth::Draft,
            $this->status === ContractStatus::Terminated => ContractHealth::Terminated,
            $this->action_by === null => ContractHealth::Active,
            $this->action_by->isBefore(today()) => $this->auto_renews ? ContractHealth::Active : ContractHealth::Expired,
            $this->action_by->isBefore(today()->addDays(ContractHealth::ACTION_SOON_DAYS)) => ContractHealth::ActionSoon,
            default => ContractHealth::Active,
        };
    }

    /**
     * Active contracts someone must act on within the coming days. Agrees with health().
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function needingActionSoon(Builder $query): void
    {
        $query
            ->where('status', ContractStatus::Active)
            ->where('action_by', '>=', today())
            ->where('action_by', '<', today()->addDays(ContractHealth::ACTION_SOON_DAYS));
    }
}
