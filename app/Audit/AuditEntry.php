<?php

namespace App\Audit;

use App\Companies\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One entry of the audit log. Written only by AuditLog and never changed: the database refuses updates and
 * deletes, and so does the model, so the mistake shows in development. Read entries only through visibleTo().
 *
 * Modules add their own history columns (supplier_id, contract_id, project_id, package_id); read them with
 * getAttribute().
 *
 * @property int $id
 * @property int $company_id
 * @property string $actor_type
 * @property int|null $actor_user_id
 * @property string|null $actor_api_client_id
 * @property string $subject_type
 * @property int|null $subject_id
 * @property string $event
 * @property string|null $subject_label
 * @property array<string, array{0: mixed, 1: mixed}|null>|null $changes
 * @property string|null $request_id
 * @property Carbon $created_at
 */
class AuditEntry extends Model
{
    use BelongsToCompany;

    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'changes' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit entries are never changed.'));
        static::deleting(fn () => throw new LogicException('Audit entries are never deleted.'));
    }

    /**
     * Entries the person may see: of registered kinds, by each kind's rule.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        app(AuditKinds::class)->onlyVisibleTo($query, $user);
    }
}
