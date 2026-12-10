<?php

namespace App\Actions\Companies;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Membership;
use Illuminate\Support\Facades\DB;

/**
 * Creates a company and invites its first admin. Both happen or neither does, so there is never a
 * company that nobody can be invited to run.
 */
class CreateCompany
{
    public function __construct(private readonly InviteMember $inviteMember) {}

    /**
     * Returns the first admin's invitation; its company is the new company.
     */
    public function handle(string $name, string $slug, string $adminName, string $adminEmail): Membership
    {
        return DB::transaction(function () use ($name, $slug, $adminName, $adminEmail): Membership {
            $company = Company::query()->create(['name' => $name, 'slug' => $slug]);

            // The service invites the first admin: no person is recorded as the inviter, so the platform admin is
            // never named to the company (InvitationController).
            return $this->inviteMember->handle($company, $adminName, $adminEmail, Role::Admin);
        });
    }
}
