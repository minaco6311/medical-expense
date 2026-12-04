<?php

namespace App\Enums;

/** 医療費控除の区分。categories(JSON) にはこの value の配列を保存する（重複不可）。 */
enum ExpenseCategory: string
{
    case Treatment = 'treatment';
    case Medicine = 'medicine';
    case Care = 'care';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Treatment => '診療・治療',
            self::Medicine => '医薬品購入',
            self::Care => '介護保険サービス',
            self::Other => 'その他の医療費',
        };
    }

    /** @return array<string, string> value => 表示名（定義順） */
    public static function options(): array
    {
        return array_column(array_map(fn (self $c) => [$c->value, $c->label()], self::cases()), 1, 0);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
