<?php

namespace App\Enums;

enum ExpenseKind: string
{
    case Medical = 'medical';
    case Transit = 'transit';

    public function label(): string
    {
        return match ($this) {
            self::Medical => '医療費',
            self::Transit => '交通費',
        };
    }

    /** @return array<string, string> value => 表示名 */
    public static function options(): array
    {
        return array_column(array_map(fn (self $c) => [$c->value, $c->label()], self::cases()), 1, 0);
    }
}
