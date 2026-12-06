<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Srm\Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $supplier_id
 * @property string $name
 * @property string|null $job_title
 * @property string|null $email
 * @property string|null $phone
 * @property bool $is_primary
 */
#[Fillable(['name', 'job_title', 'email', 'phone', 'is_primary'])]
#[UseFactory(ContactFactory::class)]
class Contact extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<ContactFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
    }

    /**
     * A contact is a person, so nothing about them is kept in the log, not even their name: entries show the
     * name the contact has now, and none once the contact is deleted.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.contact', __('Contact'))
            ->private('name', __('Name'))
            ->private('job_title', __('Job title'))
            ->private('email', __('Email'))
            ->private('phone', __('Phone'))
            ->boolean('is_primary', __('Primary contact'))
            ->ignore(['supplier_id'])
            ->liveLabels(fn (array $ids) => self::query()->whereKey($ids)->pluck('name', 'id')->all())
            ->context(fn (self $contact) => ['supplier_id' => $contact->supplier_id]);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
