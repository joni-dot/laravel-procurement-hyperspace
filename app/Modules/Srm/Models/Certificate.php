<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Srm\Database\Factories\CertificateFactory;
use App\Modules\Srm\Enums\CertificateStatus;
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
 * @property int $certificate_type_id
 * @property string|null $reference
 * @property CarbonImmutable|null $issued_on
 * @property CarbonImmutable|null $expires_on
 * @property string|null $file_path
 * @property string|null $file_name
 * @property string|null $file_mime_type
 * @property int|null $file_size
 */
#[Fillable(['certificate_type_id', 'reference', 'issued_on', 'expires_on'])]
#[UseFactory(CertificateFactory::class)]
class Certificate extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_on' => 'date:Y-m-d',
            'expires_on' => 'date:Y-m-d',
        ];
    }

    /**
     * The file is recorded by its name; where it is stored is not the company's business. Its reminders are
     * recorded by SaveCertificate as the days chosen.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.certificate', __('Certificate'))
            ->reference('certificate_type_id', __('Type'), fn (array $ids) => CertificateType::query()->whereKey($ids)->pluck('name', 'id')->all())
            ->text('reference', __('Certificate number'))
            ->date('issued_on', __('Issue date'))
            ->date('expires_on', __('Expiry date'))
            ->text('file_name', __('File'))
            ->list('reminders', __('Reminders (days before)'))
            ->ignore(['supplier_id', 'file_path', 'file_mime_type', 'file_size'])
            ->label(fn (self $certificate) => $certificate->type?->name)
            ->context(fn (self $certificate) => ['supplier_id' => $certificate->supplier_id]);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return BelongsTo<CertificateType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    /**
     * @return HasMany<CertificateReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(CertificateReminder::class);
    }

    public function status(): CertificateStatus
    {
        return CertificateStatus::forExpiryDate($this->expires_on);
    }

    /**
     * The certificates whose status() is this one, for a list filter. Must agree with CertificateStatus::forExpiryDate().
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withStatus(Builder $query, CertificateStatus $status): void
    {
        $today = today();
        $soon = today()->addDays(CertificateStatus::EXPIRING_SOON_DAYS);

        match ($status) {
            CertificateStatus::Expired => $query->where('certificates.expires_on', '<', $today),
            CertificateStatus::ExpiringSoon => $query->where('certificates.expires_on', '>=', $today)->where('certificates.expires_on', '<', $soon),
            CertificateStatus::Valid => $query->where(fn (Builder $query) => $query
                ->whereNull('certificates.expires_on')
                ->orWhere('certificates.expires_on', '>=', $soon)),
        };
    }

    public function hasFile(): bool
    {
        return $this->file_path !== null;
    }

    /**
     * Certificates without an expiry date never expire.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function currentlyValid(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNull('expires_on')
            ->orWhere('expires_on', '>=', today()));
    }

    /**
     * Expired or expiring soon, with nothing of the same type lasting longer.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function expiringWithoutReplacement(Builder $query): void
    {
        $soon = today()->addDays(CertificateStatus::EXPIRING_SOON_DAYS);

        $query
            ->where('certificates.expires_on', '<', $soon)
            // Same supplier means same company, and the company filter would name the outer table here.
            ->whereNotExists(self::query()->withoutGlobalScope('company')
                ->from('certificates as replacement')
                ->whereColumn('replacement.supplier_id', 'certificates.supplier_id')
                ->whereColumn('replacement.certificate_type_id', 'certificates.certificate_type_id')
                ->where(fn (Builder $query) => $query
                    ->whereNull('replacement.expires_on')
                    ->orWhere('replacement.expires_on', '>=', $soon)));
    }
}
