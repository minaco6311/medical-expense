<?php

namespace App\Enums;

enum MedicalProviderType: string
{
    case Hospital = 'hospital';
    case Dental = 'dental';
    case Pharmacy = 'pharmacy';
    case Care = 'care';
    case Transit = 'transit';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Hospital => '病院・診療所',
            self::Dental => '歯科',
            self::Pharmacy => '薬局',
            self::Care => '介護',
            self::Transit => '交通機関',
            self::Other => 'その他',
        };
    }

    /** @return array<string, string> value => 表示名 */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
