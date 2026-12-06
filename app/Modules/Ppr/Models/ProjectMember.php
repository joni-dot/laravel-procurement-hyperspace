<?php

namespace App\Modules\Ppr\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\AuditEntry;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Companies\CurrentCompany;
use App\Models\Membership;
use App\Models\User;
use App\Modules\Ppr\Database\Factories\ProjectMemberFactory;
use App\Modules\Ppr\Enums\ProjectRole;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A person's membership in one project, with their role there.
 *
 * @property int $id
 * @property int $project_id
 * @property int $user_id
 * @property ProjectRole $role
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[UseFactory(ProjectMemberFactory::class)]
class ProjectMember extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<ProjectMemberFactory> */
    use BelongsToCompany, HasFactory;

    public const string AUDIT_TYPE = 'ppr.project_member';

    protected $fillable = ['role'];

    /**
     * A person's name is personal data, so no name is kept with the entries: the person field holds their user
     * id, and the entries are named when they are shown, as the company knows the person (liveNames()).
     * RemoveProjectMember records the removal with the person and role, since a deleted row's entry has no values.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, self::AUDIT_TYPE, __('Project member'))
            ->member('user_id', __('Person'))
            ->enum('role', __('Role'), ProjectRole::class)
            ->event('deleted', __('Removed'))
            ->ignore(['project_id'])
            ->liveLabels(fn (array $ids) => self::liveNames($ids))
            ->context(fn (self $member) => ['project_id' => $member->project_id]);
    }

    /**
     * The person of each project member, by member id, in one query: from the member row while it exists, else
     * from the entry that recorded who it was (the member was removed).
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private static function liveNames(array $ids): array
    {
        $recordedPeople = AuditEntry::query()
            ->toBase()
            ->where('subject_type', self::AUDIT_TYPE)
            ->whereIn('subject_id', $ids)
            ->whereRaw("changes->'user_id' is not null")
            ->selectRaw("subject_id as id, coalesce(changes->'user_id'->>1, changes->'user_id'->>0)::bigint as user_id");

        $people = self::query()->toBase()->whereIn('id', $ids)->select(['id', 'user_id'])->unionAll($recordedPeople);

        return DB::query()
            ->fromSub($people, 'people')
            ->join('users', 'users.id', '=', 'people.user_id')
            // Memberships have no row-level security: match the company by hand.
            ->leftJoin('memberships', fn (JoinClause $join) => $join
                ->on('memberships.user_id', '=', 'users.id')
                ->where('memberships.company_id', app(CurrentCompany::class)->id() ?? 0))
            ->selectRaw('distinct on (people.id) people.id, '.Membership::nameOnRecordsSql().' as name')
            ->orderBy('people.id')
            ->pluck('name', 'id')
            ->map(fn (mixed $name) => (string) $name)
            ->all();
    }

    protected function casts(): array
    {
        return [
            'role' => ProjectRole::class,
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
