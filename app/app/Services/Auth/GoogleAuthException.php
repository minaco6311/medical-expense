<?php

namespace App\Services\Auth;

use RuntimeException;

/**
 * 利用者に表示してよい日本語メッセージと、ログ用の理由コードのみを保持する。
 * Google の応答本文・トークン・メールアドレスは含めない。
 */
final class GoogleAuthException extends RuntimeException
{
    private function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self('not_configured', 'Googleログインは現在利用できません。管理者にお問い合わせください。');
    }

    public static function invalidState(): self
    {
        return new self('invalid_state', 'ログイン要求が無効か、有効期限が切れています。もう一度お試しください。');
    }

    public static function cancelled(): self
    {
        return new self('cancelled', 'Googleでのログインが完了しませんでした。もう一度お試しください。');
    }

    public static function upstream(): self
    {
        return new self('upstream', 'Googleとの通信に失敗しました。時間をおいて再度お試しください。');
    }

    public static function invalidProfile(): self
    {
        return new self('invalid_profile', 'Googleアカウントの情報を確認できませんでした。');
    }

    public static function unverifiedEmail(): self
    {
        return new self('unverified_email', 'メールアドレスが確認済みのGoogleアカウントでログインしてください。');
    }

    public static function notAllowed(): self
    {
        return new self('not_allowed', 'このGoogleアカウントは利用を許可されていません。');
    }

    public static function accountConflict(): self
    {
        return new self('account_conflict', 'このメールアドレスは別のアカウントに紐付いているため、ログインできません。');
    }
}
