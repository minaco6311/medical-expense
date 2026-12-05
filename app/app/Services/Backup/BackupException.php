<?php

namespace App\Services\Backup;

use RuntimeException;

/**
 * バックアップ／復元の失敗。メッセージは利用者にそのまま表示できる固定文だけにする
 * （パスワード・ファイルの中身・パス・内部例外の文言は入れない）。
 */
final class BackupException extends RuntimeException
{
    public static function unreadable(): self
    {
        return new self('バックアップファイルを開けませんでした。ファイルが壊れているか、パスワードが違う可能性があります。');
    }

    public static function invalid(): self
    {
        return new self('バックアップファイルの形式または内容が正しくありません。復元できません。');
    }

    public static function tampered(): self
    {
        return new self('バックアップファイルの内容が一致しません（改ざんまたは破損の可能性があります）。復元できません。');
    }

    public static function notEncrypted(): self
    {
        return new self('暗号化されていないバックアップは復元できません。このアプリで作成した暗号化バックアップを選んでください。');
    }

    public static function newerVersion(): self
    {
        return new self('このバックアップは新しい版のアプリで作成されたため復元できません。');
    }

    public static function expired(): self
    {
        return new self('確認の有効期限が切れたか、確認済みの内容が見つかりません。最初からやり直してください。');
    }

    public static function changed(): self
    {
        return new self('確認後にデータが変更されました。もう一度内容を確認してください。');
    }

    public static function conflicts(): self
    {
        return new self('既存のデータと内容が異なる項目（競合）があるため復元しません。競合の一覧を確認してください。');
    }

    public static function failed(): self
    {
        return new self('復元に失敗しました。データは変更していません。');
    }

    /** @param list<int> $years */
    public static function filedYears(array $years): self
    {
        return new self('申告済みの年度（'.implode('年・', $years).'年）に記録や補填が追加されます。申告内容に影響しないか確認し、確認欄にチェックしてください。');
    }

    public static function imageProblem(): self
    {
        return new self('領収書の画像を読み出せない、または記録と一致しないため、バックアップを作成できません。');
    }

    public static function tooLarge(): self
    {
        return new self('バックアップファイルが大きすぎるため扱えません。');
    }

    public static function foreignOwner(): self
    {
        return new self('このバックアップは別のアカウントのものです。作成したアカウントでログインして復元してください。');
    }

    public static function unsupportedAccount(): self
    {
        return new self('このアカウントはバックアップに対応していません（Google アカウントでログインしてください）。');
    }
}
