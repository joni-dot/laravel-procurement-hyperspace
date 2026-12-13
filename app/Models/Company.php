<?php

namespace App\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\ActiveMembers;
use App\Enums\Role;
use App\Rules\CompanySlug as CompanySlugRule;
use Carbon\CarbonImmutable;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * A customer of the service. Its data is kept apart from every other company's.
 *
 * @property int $id
 * @property string $name
 * @property string $slug the company's part of the address: /{slug}/...
 * @property CarbonImmutable|null $suspended_at
 * @property bool $is_demo filled with made-up data for demos and trials
 * @property CarbonImmutable|null $onboarding_hidden_at when an admin hid the getting-started checklist
 * @property CarbonImmutable|null $onboarding_completed_at when every step of the checklist was first found done
 */
class Company extends Model implements HasAuditDefinition
{
    use Audited;

    /** @use HasFactory<CompanyFactory> */
    use HasFactory;

    /** What an address may look like: lowercase letters, digits and inner dashes, at most 40 characters. */
    public const string SLUG_PATTERN = '[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?';

    /**
     * The {company} part of a route: an address that isn't reserved. Pages outside companies, such as
     * /settings/notifications, then never match a company route, whatever order the routes are
     * registered in.
     */
    public static function routePattern(): string
    {
        $reserved = array_filter(CompanySlugRule::RESERVED, fn (string $word) => preg_match('/^'.self::SLUG_PATTERN.'$/D', $word) === 1);

        // Not followed by another address character, so "settings" is refused but "settings-team" isn't.
        return '(?!(?:'.implode('|', array_map(fn (string $word) => preg_quote($word, '#'), $reserved)).')(?![a-z0-9-]))'.self::SLUG_PATTERN;
    }

    protected $fillable = ['name', 'slug'];

    protected static function booted(): void
    {
        // An address that ever belonged to another company is never reused, so old links can't
        // lead into the wrong company.
        static::saving(function (self $company): void {
            if ($company->isDirty('slug') && self::slugBelongsToAnotherCompany($company->slug, $company)) {
                throw new LogicException("The address {$company->slug} belongs or belonged to another company.");
            }
        });

        static::saved(function (self $company): void {
            if ($company->wasChanged('slug') || $company->wasRecentlyCreated) {
                CompanySlug::query()->insertOrIgnore([
                    'slug' => $company->slug,
                    'company_id' => $company->id,
                    'created_at' => now(),
                ]);
            }
        });
    }

    /**
     * Whether the address is, or was, used by a company other than the given one (any company when
     * none is given). A company may go back to one of its own old addresses.
     */
    public static function slugBelongsToAnotherCompany(string $slug, ?self $company = null): bool
    {
        return CompanySlug::query()
            ->whereKey($slug)
            ->when($company?->exists, fn ($query) => $query->where('company_id', '!=', $company?->id))
            ->exists();
    }

    /**
     * The company's own entries in its audit log: when it was created, renamed, given a new address, suspended
     * and reopened (mostly by the platform, which the log names only as "Platform"). Recorded inside the company
     * itself, though the platform pages open none (AuditLog).
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'core.company', __('Company'))
            ->text('name', __('Name'))
            ->text('slug', __('Address'))
            ->dateTime('suspended_at', __('Suspended'))
            ->stateColumn('suspended_at', 'suspended', 'reopened')
            ->event('suspended', __('Suspended'))
            ->event('reopened', __('Reopened'))
            // A demo company is marked once, as it is created; the getting-started checklist's dates are
            // bookkeeping of a page, not changes to the company.
            ->ignore(['is_demo', 'onboarding_hidden_at', 'onboarding_completed_at'])
            ->label(fn (self $company) => $company->name);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'suspended_at' => 'datetime',
            'is_demo' => 'boolean',
            'onboarding_hidden_at' => 'datetime',
            'onboarding_completed_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * The newest invitation to be an admin that hasn't been accepted or withdrawn.
     *
     * @return HasOne<Membership, $this>
     */
    public function pendingAdminInvitation(): HasOne
    {
        return $this->hasOne(Membership::class)->ofMany(
            ['invitation_sent_at' => 'max', 'id' => 'max'],
            fn ($memberships) => $memberships->pendingInvitation()->where('role', Role::Admin),
        );
    }

    /**
     * The company's first admin membership, accepted or not. A demo company's made-up data names this
     * person, so it may invite only them again (InviteFirstAdminRequest).
     *
     * @return HasOne<Membership, $this>
     */
    public function firstAdminMembership(): HasOne
    {
        return $this->hasOne(Membership::class)->ofMany(
            ['id' => 'min'],
            fn ($memberships) => $memberships->where('role', Role::Admin),
        );
    }

    /**
     * Whether someone can run the company: an admin whose membership and account are both active.
     */
    public function hasActiveAdmin(): bool
    {
        return ActiveMembers::only($this->memberships()->getQuery())->where('role', Role::Admin)->exists();
    }

    /**
     * Whether anyone can work in the company now, apart from the given person.
     */
    public function hasActiveMembers(?User $apartFrom = null): bool
    {
        return ActiveMembers::only($this->memberships()->getQuery(), $apartFrom)->exists();
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Finds a company by its current address or one it had before.
     */
    public static function findBySlug(string $slug): ?self
    {
        return self::query()->where('slug', $slug)->first()
            ?? CompanySlug::query()->with('company')->find($slug)?->company;
    }
}
