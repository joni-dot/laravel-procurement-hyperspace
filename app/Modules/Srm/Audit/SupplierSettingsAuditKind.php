<?php

namespace App\Modules\Srm\Audit;

use App\Audit\AuditDefinition;
use App\Audit\AuditEntry;
use App\Audit\AuditKind;
use App\Models\User;
use App\Modules\Srm\Models\Category;
use App\Modules\Srm\Models\CertificateType;
use App\Modules\Srm\Models\ContractType;
use App\Modules\Srm\Models\RatingCriterion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The supplier module's configuration (Administration): categories, certificate and contract types, rating
 * criteria and the supplier settings. Only admins change them, so only admins see these entries.
 */
final class SupplierSettingsAuditKind implements AuditKind
{
    /**
     * The supplier settings page. The reminder email may be a person's address, so it is private.
     *
     * @return AuditDefinition<*>
     */
    public static function settings(): AuditDefinition
    {
        return AuditDefinition::standalone('srm.settings', __('Supplier settings'))
            ->private('reminder_email', __('Reminder email'));
    }

    public function definitions(): array
    {
        return [
            Category::auditDefinition(),
            CertificateType::auditDefinition(),
            ContractType::auditDefinition(),
            RatingCriterion::auditDefinition(),
            self::settings(),
        ];
    }

    public function onlyVisibleTo(Builder $query, User $user): void
    {
        if (! $user->isAdmin()) {
            $query->whereRaw('false');
        }
    }

    public function urls(Collection $entries): array
    {
        return $entries->mapWithKeys(fn (AuditEntry $entry) => [$entry->id => $this->urlOf($entry)])->all();
    }

    /**
     * The Administration page where the record is kept: these pages are lists, not one record each.
     */
    private function urlOf(AuditEntry $entry): ?string
    {
        $route = match ($entry->subject_type) {
            'srm.category' => 'admin.categories.index',
            'srm.certificate_type' => 'admin.certificate-types.index',
            'srm.contract_type' => 'admin.contract-types.index',
            'srm.rating_criterion' => 'admin.rating-criteria.index',
            'srm.settings' => 'admin.settings.edit',
            default => null,
        };

        return $route === null ? null : route($route, absolute: false);
    }
}
