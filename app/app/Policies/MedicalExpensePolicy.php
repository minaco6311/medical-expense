<?php

namespace App\Policies;

use App\Models\Contracts\Ownable;
use App\Models\User;

class MedicalExpensePolicy extends OwnerPolicy
{
    public function restore(User $user, Ownable $model): bool
    {
        return $model->isOwnedBy($user);
    }

    public function forceDelete(User $user, Ownable $model): bool
    {
        return $model->isOwnedBy($user);
    }
}
