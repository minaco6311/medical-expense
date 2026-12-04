<?php

namespace App\Models;

use App\Enums\MedicalProviderType;
use App\Models\Concerns\BelongsToOwner;
use App\Models\Concerns\MasterRecord;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;

/**
 * 医療機関・薬局・交通機関など支払先。owner_id + id は後続の記録テーブルの複合 FK 参照先。
 *
 * @property int $id
 * @property int $owner_id
 * @property string $uuid
 * @property string $name
 * @property string|null $excel_name
 * @property string $normalized_name
 * @property MedicalProviderType $type
 * @property \Illuminate\Support\Carbon|null $archived_at
 */
class MedicalProvider extends Model implements Ownable
{
    use BelongsToOwner;
    use MasterRecord;

    protected $fillable = [
        'name',
        'excel_name',
        'type',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'type' => MedicalProviderType::class,
            'archived_at' => 'datetime',
        ];
    }
}
