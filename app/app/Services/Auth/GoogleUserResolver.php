<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Google の安定 subject でユーザーを特定する。メールアドレスでの自動紐付けは行わない。
 */
final class GoogleUserResolver
{
    public function resolve(GoogleIdentity $identity): User
    {
        try {
            return DB::transaction(function () use ($identity): User {
                $user = User::query()->where('google_sub', $identity->subject)->lockForUpdate()->first();
                $emailOwner = User::query()->where('email', $identity->email)->first();

                if ($emailOwner !== null && ($user === null || ! $emailOwner->is($user))) {
                    throw GoogleAuthException::accountConflict();
                }

                $user ??= new User(['name' => $identity->name]);

                $user->forceFill([
                    'email' => $identity->email,
                    'google_sub' => $identity->subject,
                    'email_verified_at' => $user->email_verified_at ?? now(),
                ])->save();

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw GoogleAuthException::accountConflict();
        }
    }
}
