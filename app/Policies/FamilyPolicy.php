<?php

namespace App\Policies;

use App\Models\User;

final class FamilyPolicy
{
    public function view(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'editor', 'viewer'], true);
    }

    public function edit(User $user): bool
    {
        return $user->is_active && in_array($user->role, ['admin', 'editor'], true);
    }

    public function administer(User $user): bool
    {
        return $user->is_active && $user->role === 'admin';
    }
}
