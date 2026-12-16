<?php

namespace App\Policies;

use App\Models\CreatorWithdrawalRequest;
use App\Models\User;

class CreatorWithdrawalRequestPolicy
{
    /**
     * Determine whether the user can view all creator withdrawal requests.
     */
    public function viewAny(User $user): bool
    {
        return (bool) $user->is_active && $user->role === 'admin';
    }

    /**
     * Determine whether the user can view a withdrawal request detail.
     */
    public function view(User $user, CreatorWithdrawalRequest $withdrawal): bool
    {
        if (! $user->is_active) {
            return false;
        }

        return $user->role === 'admin' || (int) $withdrawal->user_id === (int) $user->id;
    }

    /**
     * Determine whether the admin can decrypt and reveal the full bank account number.
     * Note: Project RBAC currently grants this capability to active 'admin' accounts;
     * when fine-grained admin permissions are introduced, enforce the dedicated permission here.
     */
    public function revealBankAccount(User $user, CreatorWithdrawalRequest $withdrawal): bool
    {
        return (bool) $user->is_active && $user->role === 'admin';
    }

    /**
     * Determine whether the user can access the private QR snapshot for a withdrawal request.
     */
    public function viewQr(User $user, CreatorWithdrawalRequest $withdrawal): bool
    {
        if (! $user->is_active) {
            return false;
        }

        return $user->role === 'admin' || (int) $withdrawal->user_id === (int) $user->id;
    }

    /**
     * Determine whether the user can process/approve/reject/fail admin withdrawal actions.
     * Enforces separation of duties: an admin can never manage their own withdrawal request.
     */
    public function manage(User $user, CreatorWithdrawalRequest $withdrawal): bool
    {
        return (bool) $user->is_active
            && $user->role === 'admin'
            && (int) $withdrawal->user_id !== (int) $user->id;
    }
}
