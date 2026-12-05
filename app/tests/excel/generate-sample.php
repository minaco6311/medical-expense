<?php

use App\Services\Exports\MedicalTaxWorkbook;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

echo $app->make(MedicalTaxWorkbook::class)->render([
    [
        'family' => '合成花子', 'provider' => '検証中央病院',
        'categories' => ['treatment', 'medicine'], 'date' => '2024/02/29',
        'amount' => 3000, 'applied' => 3000,
    ],
    [
        'family' => '合成太郎', 'provider' => '検証薬局',
        'categories' => ['medicine'], 'date' => null,
        'amount' => 4000, 'applied' => 0,
    ],
]);
