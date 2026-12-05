<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Excel 出力の履歴。書き込みは MedicalTaxExportController が所有者ロック内で forceCreate する。
 *
 * @property int $owner_id
 * @property int $target_year
 * @property string $mode
 * @property int $row_count
 * @property \Illuminate\Support\Carbon $exported_at
 */
class ExcelExport extends Model
{
    protected $guarded = ['id', 'owner_id'];

    protected function casts(): array
    {
        return ['owner_id' => 'integer', 'target_year' => 'integer', 'row_count' => 'integer', 'exported_at' => 'datetime'];
    }
}
