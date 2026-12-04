<?php

namespace App\Enums;

enum TransitDirection: string
{
    case OneWay = 'one_way';
    case RoundTrip = 'round_trip';

    public function label(): string
    {
        return match ($this) {
            self::OneWay => '片道',
            self::RoundTrip => '往復',
        };
    }

    /** @return array<string, string> value => 表示名 */
    public static function options(): array
    {
        return array_column(array_map(fn (self $c) => [$c->value, $c->label()], self::cases()), 1, 0);
    }
}
