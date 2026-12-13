<?php

namespace App\Http\Requests\Admin;

use App\Companies\CurrentCompany;
use App\Concerns\LowercasesInput;
use App\Concerns\ProfileValidationRules;
use App\Enums\Role;
use App\Models\Membership;
use App\Rules\FullEmailAddress;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InviteMemberRequest extends FormRequest
{
    use LowercasesInput, ProfileValidationRules;

    /**
     * Whether the address has an account is never checked: inviting someone with an account and
     * someone without must look the same to the inviter.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => ['bail', 'required', 'string', 'email', 'max:255', new FullEmailAddress, $this->notAlreadyAMember(...), $this->notAlreadyInvited(...)],
            'role' => ['required', Rule::enum(Role::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'email' => __('email address'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->lowercaseInput('email');
    }

    /**
     * Someone who has joined (even if deactivated since) is already on the company's list, so saying
     * so reveals nothing new; a deactivated one comes back by being reactivated there. Members are
     * found by their account's address only: the address the list keeps for a former member may
     * belong to someone else by now.
     */
    private function notAlreadyAMember(string $attribute, mixed $email, Closure $fail): void
    {
        $member = Membership::query()
            ->where('company_id', app(CurrentCompany::class)->id())
            ->whereNotNull('joined_at')
            ->whereHas('user', fn ($users) => $users->where('email', $email))
            ->first(['id', 'deactivated_at']);

        if ($member?->deactivated_at !== null) {
            $fail(__('This person was deactivated. Reactivate them from the list instead of inviting them.'));
        } elseif ($member !== null) {
            $fail(__('This person is already a member of this company.'));
        }
    }

    /**
     * A pending invitation (expired or not) is on the list under the address the inviter typed, and
     * its row sends a new link. Inviting it again would quietly rename the row to whatever was typed
     * now. Only that typed address counts, never the address the invited account has now: that would
     * tell the inviter which account is behind the invitation.
     */
    private function notAlreadyInvited(string $attribute, mixed $email, Closure $fail): void
    {
        $invited = Membership::query()
            ->where('company_id', app(CurrentCompany::class)->id())
            ->pendingInvitation()
            ->where('known_email', $email)
            ->exists();

        if ($invited) {
            $fail(__('This address already has an invitation. Use Resend invitation in its row.'));
        }
    }
}
