<?php

namespace App\Services\Auth;

use App\Models\User;
use InvalidArgumentException;

/**
 * 開発・テスト専用の固定合成アカウント（実在の人物・医療情報ではない）。
 */
final class DemoAccounts
{
    public const ACCOUNTS = [
        'a' => ['name' => '合成ユーザーA', 'email' => 'demo-a@example.test'],
        'b' => ['name' => '合成ユーザーB', 'email' => 'demo-b@example.test'],
    ];

    public static function enabled(): bool
    {
        return app()->environment(['local', 'testing'])
            && config('auth.demo.enabled') === true;
    }

    public static function user(string $key): User
    {
        $account = self::ACCOUNTS[$key] ?? throw new InvalidArgumentException('Unknown demo account.');

        return User::query()->firstOrCreate(
            ['email' => $account['email']],
            ['name' => $account['name']],
        );
    }
}
