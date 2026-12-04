<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOwner;
use App\Models\Contracts\Ownable;
use Illuminate\Database\Eloquent\Model;

/**
 * ユーザーごとの暦年（owner_id + year で一意）。
 *
 * @property int $id
 * @property int $owner_id
 * @property int $year
 */
class CalendarYear extends Model implements Ownable
{
    use BelongsToOwner;

    protected $fillable = [
        'year',
    ];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'year' => 'integer',
        ];
    }
}
