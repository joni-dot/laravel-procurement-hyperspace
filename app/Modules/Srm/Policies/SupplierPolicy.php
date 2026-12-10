<?php

namespace App\Modules\Srm\Policies;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Srm\Models\Supplier;

/**
 * Everyone can look at suppliers. Admins and buyers can change them.
 * Archived suppliers are read-only until they are restored.
 */
class SupplierPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Supplier $supplier): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $this->canEditSuppliers($user);
    }

    public function update(User $user, Supplier $supplier): bool
    {
        return $this->canEditSuppliers($user) && ! $supplier->isArchived();
    }

    /**
     * Opening and saving the edit form. An archived supplier passes, so its form can say what happened (a supplier
     * archived after the form was opened) instead of a bare refusal; saving it is still refused (SupplierRequest).
     */
    public function useEditForm(User $user, Supplier $supplier): bool
    {
        return $this->canEditSuppliers($user) && $this->view($user, $supplier);
    }

    public function archive(User $user, Supplier $supplier): bool
    {
        return $this->update($user, $supplier);
    }

    public function restore(User $user, Supplier $supplier): bool
    {
        return $this->canEditSuppliers($user) && $supplier->isArchived();
    }

    private function canEditSuppliers(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Buyer], true);
    }
}
