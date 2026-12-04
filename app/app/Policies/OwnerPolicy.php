<?php

namespace App\Policies;

use App\Models\Contracts\Ownable;
use App\Models\User;

/**
 * owner_id を持つ業務モデル共通のポリシー。各モデルのポリシーはこれを継承する。
 */
abstract class OwnerPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Ownable $model): bool
    {
        return $model->isOwnedBy($user);
    }

    public function update(User $user, Ownable $model): bool
    {
        return $model->isOwnedBy($user);
    }

    public function delete(User $user, Ownable $model): bool
    {
        return $model->isOwnedBy($user);
    }
}
