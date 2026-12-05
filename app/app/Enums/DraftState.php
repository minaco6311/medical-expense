<?php

namespace App\Enums;

/** 領収書下書きの OCR の作業状態（記録そのものの確定/下書きは ExpenseStatus）。 */
enum DraftState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Failed = 'failed';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => '読み取り待ち',
            self::Processing => '読み取り中',
            self::Failed => '読み取れませんでした',
            self::Completed => '読み取り完了',
        };
    }
}
