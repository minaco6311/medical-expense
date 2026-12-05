<?php

// Run inside the app container. All inputs are synthetic and stored on a temporary local disk.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Receipt;
use App\Services\Receipts\Ocr\OcrEngine;
use App\Services\Receipts\Ocr\OcrFailed;
use App\Services\Receipts\Ocr\ReceiptTextParser;
use App\Support\NameNormalizer;
use Illuminate\Support\Facades\Storage;

$font = '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc';
$layouts = [
    ['標本北町歯科医院', '標本 アキ', '診療・治療', 'treatment', '領収額合計', '支払日'],
    ['架空青葉眼科医院', '見本 ハナ', '診療・治療', 'treatment', '領収金額', '領収日'],
    ['試験みどり皮膚科クリニック', '試験 ヒロ', '診療・治療', 'treatment', 'お支払金額', '会計日'],
    ['架空朝日内科診療所', '実験 ナオ', '診療・治療', 'treatment', '今回お支払額', '発行日'],
    ['標本さくら薬局', '合成 ミナ', '調剤・医薬品', 'medicine', '合計金額', '支払日'],
    ['見本中央病院', '架空 ユウ', '診療・治療', 'treatment', '支払額', '領収日'],
    ['見本あおぞら診療所', '標本 マキ', '介護保険サービス', 'care', '領収金額', '会計日'],
    ['試験白樺医院', '合成 レン', 'その他の医療費', 'other', '領収金額', '領収日'],
];
$names = ['患者氏名', '氏名', 'お名前', '患者名'];

Storage::fake('ocr-benchmark');
config(['receipts.disk' => 'ocr-benchmark']);
$engine = app(OcrEngine::class);
$parser = app(ReceiptTextParser::class);
$results = array_fill_keys(['provider', 'patient', 'date', 'amount', 'category'], ['correct' => 0, 'wrong' => 0, 'missing' => 0]);
$all = 0;
$anyWrong = 0;
$anyMissing = 0;
$times = [];
$key = 'receipts/1/'.str_repeat('0', 40).'.png';
$imageCount = 24;
try {
    for ($i = 0; $i < $imageCount; $i++) {
        [$provider, $patient, $content, $category, $amountLabel, $dateLabel] = $layouts[$i % count($layouts)];
        $date = ['令和8年12月4日', 'R8.12.4', '2026年12月4日', '2026/12/4'][$i % 4];
        $amount = [870, 1250, 3860, 2100, 990, 5430][$i % 6] + 10 * intdiv($i, 6);
        $variant = intdiv($i, count($layouts));
        $grid = ($i % 3 !== 2);
        $width = $grid ? 1250 : 720;
        $height = $grid ? 750 : 900;
        $page = imagecreatetruecolor($width, $height);
        $ink = imagecolorallocate($page, 18, 20, 24);
        imagefill($page, 0, 0, imagecolorallocate($page, 252, 253, 249));
        $print = fn (int $size, int $x, int $y, string $value) => imagettftext($page, $size, 0, $x, $y, $ink, $font, $value);
        $print(38, 48, 87, '領収書');
        $print(22, $width - 325, 81, '領収書番号 103882');
        $rows = [
            [$names[$i % 4], $patient.' 様'],
            [$dateLabel, $date],
            ['保険点数', '290 点'],
            ['診療内容', $content],
            [$amountLabel, number_format($amount).' 円'],
        ];
        if ($i % 4 === 0) {
            array_splice($rows, 2, 0, [['診療日', '2026/11/28']]);
        }
        foreach ($rows as $row => [$label, $value]) {
            $y = 173 + $row * 68;
            if ($grid) {
                $line = imagecolorallocate($page, 105, 110, 116);
                imagerectangle($page, 44, $y - 44, $width - 44, $y + 24, $line);
                imageline($page, 421, $y - 44, 421, $y + 24, $line);
            }
            $print($grid ? 28 : 22, 62, $y, $label);
            $print($grid ? 31 : 24, $grid ? 470 : 285, $y, $value);
        }
        if ($i % 5 === 1) {
            $print(20, 53, $height - 148, '医療法人社団 見本会');
        }
        $print(31, 53, $height - 90, $provider);
        $print(20, 53, $height - 47, '電話 000-000-0000');

        if ($variant > 0) {
            $overlay = imagecreatetruecolor($width, $height);
            for ($x = 0; $x < $width; $x++) {
                $shade = max(0, (int) (($variant === 1 ? 47 : 125) * (1 - $x / ($width * 0.72))));
                imageline($overlay, $x, 0, $x, $height, imagecolorallocate($overlay, 255 - $shade, 255 - $shade, 255 - $shade));
            }
            imagecopymerge($page, $overlay, 0, 0, 0, 0, $width, $height, $variant === 1 ? 25 : 47);
            $photo = imagecreatetruecolor($width + 230, $height + 190);
            imagefill($photo, 0, 0, imagecolorallocate($photo, 124, 136, 141));
            imagecopy($photo, $page, 110, 75, 0, 0, $width, $height);
            $page = imagerotate($photo, $variant === 1 ? 2.3 : -4.2, imagecolorallocate($photo, 124, 136, 141));
            if ($i % 2 === 0) {
                $page = imagescale($page, (int) (imagesx($page) * 0.72), -1, IMG_BICUBIC);
            }
        }

        ob_start();
        imagepng($page);
        Storage::disk('ocr-benchmark')->put($key, ob_get_clean());
        $receipt = new Receipt;
        $receipt->forceFill(['owner_id' => 1, 'storage_key' => $key]);
        $start = hrtime(true);
        try {
            $candidates = $parser->parse($engine->recognize($receipt));
        } catch (OcrFailed) {
            $candidates = [];
        }
        $times[] = (hrtime(true) - $start) / 1e9;
        $expected = ['provider' => $provider, 'patient' => $patient, 'date' => '2026-12-04', 'amount' => $amount, 'category' => $category];
        $states = [];
        foreach ($expected as $field => $wanted) {
            $actual = $candidates[$field][0] ?? null;
            $states[$field] = match (true) {
                $actual === null => 'missing',
                NameNormalizer::normalize((string) $actual) === NameNormalizer::normalize((string) $wanted) => 'correct',
                default => 'wrong',
            };
            $results[$field][$states[$field]]++;
        }
        $required = array_diff_key($states, ['category' => true]);
        $all += (int) (count(array_unique($required)) === 1 && $required['date'] === 'correct');
        $anyWrong += (int) in_array('wrong', $required, true);
        $anyMissing += (int) in_array('missing', $required, true);
        printf("%02d %s %.2fs\n", $i + 1, implode(' ', $states), end($times));
    }
} finally {
    Storage::disk('ocr-benchmark')->delete($key);
}
sort($times);
echo json_encode([
    'count' => $imageCount, 'fields' => $results, 'all_required_correct' => $all,
    'any_required_wrong' => $anyWrong, 'any_required_missing' => $anyMissing,
    'mean_seconds' => round(array_sum($times) / count($times), 2),
    'p95_seconds' => round($times[(int) ceil(count($times) * 0.95) - 1], 2),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
