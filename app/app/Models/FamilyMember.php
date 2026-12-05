<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\MasterRecord;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;

/**
 * 家族（医療を受けた人）。owner_id + id は後続の記録テーブルの複合 FK 参照先。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $uuid
 * @property string $name
 * @property string|null $excel_name
 * @property string $normalized_name
 * @property string $color #rrggbb
 * @property \Illuminate\Support\Carbon|null $archived_at
 */
class FamilyMember extends Model implements Ownable
{
    use BelongsToOwner;
    use MasterRecord;

    public const PALETTE = [
        '#FF72C6' => '蛍光ピンク',
        '#A4F51B' => '蛍光黄緑',
        '#00E5F5' => '蛍光水色',
        '#CB9CFF' => 'ラベンダー',
    ];

    public const DEFAULT_COLOR = '#FF72C6';

    protected $fillable = [
        'name',
        'excel_name',
        'color',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (FamilyMember $member): void {
            $member->color = self::displayColor($member->color) ?? self::DEFAULT_COLOR;
        });
    }

    public static function displayColor(?string $color): ?string
    {
        if ($color === null || ! preg_match('/\A#[0-9a-f]{6}\z/i', $color)) {
            return null;
        }

        $uppercase = strtoupper($color);

        return isset(self::PALETTE[$uppercase]) ? $uppercase : strtolower($color);
    }
}
