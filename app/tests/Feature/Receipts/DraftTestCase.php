<?php

namespace Tests\Feature\Receipts;

use App\Models\ReceiptDraft;
use App\Services\Receipts\Drafts\ReceiptDraftService;
use Illuminate\Http\UploadedFile;

/**
 * 下書き・OCR テストの共通基盤。画像・本文はすべて合成。
 *
 * OCR の実行ファイルは既定では本物（専用 Docker）。失敗・timeout などを確実に再現するテストは、
 * fakeOcr() で ImageMagick / Tesseract を小さなシェルスクリプトに差し替える（prlimit は使わない設定）。
 */
abstract class DraftTestCase extends ReceiptTestCase
{
    protected function files(): array
    {
        return $this->disk()->allFiles('receipts');
    }

    /** 実画像の合成領収書（標本中央病院 / テスト ハナコ / 令和6年2月29日 / 点数1200 総医療費12000 お支払額3600 預り金5000 お釣り1400）。 */
    protected function fixtureBytes(): string
    {
        $path = base_path('tests/browser/fixtures/synthetic-receipt.png');
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    protected function drafts(): ReceiptDraftService
    {
        return app(ReceiptDraftService::class);
    }

    protected function operationId(): string
    {
        return ReceiptDraftService::newOperationId();
    }

    /** OCR 後の本文に相当するテキスト（fakeOcr 用）。 */
    protected const SAMPLE_TEXT = "合成領収書\n医療機関：標本中央病院\n氏名：テスト ハナコ\n支払日：令和6年2月29日\n点数：1200 点\n総医療費：12000 円\nお支払額：3600 円\n預り金：5000 円\nお釣り：1400 円\n";

    /**
     * ImageMagick / Tesseract を差し替える。$tesseractBody は sh のスクリプト本体（標準出力が OCR 本文）。
     * 一時ディレクトリは専用の空フォルダにして、終了後に何も残らないことを確かめられるようにする。
     */
    protected function fakeOcr(?string $tesseractBody = null, array $config = []): string
    {
        $bin = $this->root.'/bin';
        $tmp = $this->root.'/ocr-tmp';
        @mkdir($bin, 0700, true);
        @mkdir($tmp, 0700, true);

        file_put_contents($bin.'/convert', "#!/bin/sh\nfor a; do last=\"\$a\"; done\nprintf 'x' > \"\${last#png:}\"\n");
        file_put_contents($bin.'/tesseract', "#!/bin/sh\n".($tesseractBody ?? $this->printText(self::SAMPLE_TEXT)));
        chmod($bin.'/convert', 0700);
        chmod($bin.'/tesseract', 0700);

        config([
            'receipts.ocr.prlimit' => '',
            'receipts.ocr.high_accuracy_models' => null,
            'receipts.ocr.convert' => $bin.'/convert',
            'receipts.ocr.tesseract' => $bin.'/tesseract',
            'receipts.ocr.temp_root' => $tmp,
            ...collect($config)->mapWithKeys(fn ($v, $k) => ['receipts.ocr.'.$k => $v])->all(),
        ]);

        return $tmp;
    }

    /** sh スクリプトで $text をそのまま標準出力へ出す。 */
    protected function printText(string $text): string
    {
        return "cat <<'__OCR_TEXT__'\n".$text."\n__OCR_TEXT__\n";
    }

    /** @return list<string> OCR の一時ディレクトリに残っているもの。 */
    protected function leftovers(string $tmp): array
    {
        return array_values(array_diff(scandir($tmp) ?: [], ['.', '..']));
    }

    protected function png(int $w = 80, int $h = 40): UploadedFile
    {
        return $this->upload($this->image('png', $w, $h), 'receipt.png');
    }

    /** 画像ごとに内容が違う PNG（ハッシュが重ならない）。 */
    protected function distinctPng(int $seed): UploadedFile
    {
        return $this->upload($this->image('png', 80 + $seed, 40 + $seed), 'receipt-'.$seed.'.png');
    }

    /**
     * 1 枚だけ登録して OCR 済みの下書きを返す（fakeOcr 済みであること）。
     */
    protected function oneDraft(?string $operation = null, ?UploadedFile $file = null, $owner = null): ReceiptDraft
    {
        $owner ??= $this->alice;
        $results = $this->drafts()->registerBatch($owner, $operation ?? $this->operationId(), [$file ?? $this->png()]);
        $this->assertNull($results[0]['error']);

        return $this->drafts()->process($owner, $results[0]['draft']);
    }
}
