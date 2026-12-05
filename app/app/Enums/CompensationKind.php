<?php

namespace App\Enums;

enum CompensationKind: string
{
    case Actual = 'actual';
    case Estimated = 'estimated';

    public function label(): string
    {
        return match ($this) {
            self::Actual => '実額',
            self::Estimated => '見込額',
        };
    }

    /** @return array<string, string> value => 表示名 */
    public static function options(): array
    {
        return array_column(array_map(fn (self $c) => [$c->value, $c->label()], self::cases()), 1, 0);
    }
}
