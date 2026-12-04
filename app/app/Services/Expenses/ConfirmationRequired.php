<?php

namespace App\Services\Expenses;

use RuntimeException;

/**
 * 利用者の明示的な確認（チェック）がまだ無い操作。保存処理はまだ何も書き込んでいない。
 */
final class ConfirmationRequired extends RuntimeException
{
    /** @param array<string, string> $messages 確認キー => 画面に出す説明 */
    public function __construct(public readonly array $messages)
    {
        parent::__construct('確認が必要な操作です: '.implode(', ', array_keys($messages)));
    }
}
