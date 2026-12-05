<?php

namespace App\Services\Backup;

use App\Models\User;
use App\Services\Auth\DemoAccounts;

/**
 * バックアップを結び付ける「安定した本人識別子」。数値の users.id は環境ごとに変わるため信頼しない。
 * Google ログインは安定 subject（google_sub）、合成（デモ）認証は固定のローカル ID を使う。
 * manifest に入れるのはこの識別子そのものではなく、固定接頭辞付きの SHA-256 だけ。
 */
final class BackupIdentity
{
    public static function of(User $user): string
    {
        $sub = $user->google_sub;
        if (is_string($sub) && $sub !== '') {
            return 'google:'.$sub;
        }

        foreach (DemoAccounts::ACCOUNTS as $key => $account) {
            if (hash_equals($account['email'], (string) $user->email)) {
                return 'local-demo:'.$key;
            }
        }

        throw BackupException::unsupportedAccount();
    }

    public static function digest(User $user): string
    {
        return hash('sha256', 'medical-expense-backup-subject|'.self::of($user));
    }

    /** The server signature binds the owner and the content hashes to each other. */
    public static function signManifest(array $manifest): string
    {
        $key = config('app.key');
        if (! is_string($key) || $key === '') {
            throw BackupException::failed();
        }

        unset($manifest['signature']);

        return hash_hmac('sha256', 'medical-expense-backup-v1|'.json_encode(
            $manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ), $key);
    }
}
