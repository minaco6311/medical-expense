<?php

namespace App\Models\Contracts;

use App\Models\User;

/**
 * owner_id 列でユーザーに所有される業務モデルが実装する。
 * 実装は App\Models\Concerns\BelongsToOwner を use する。
 */
interface Ownable
{
    public function isOwnedBy(?User $user): bool;
}
