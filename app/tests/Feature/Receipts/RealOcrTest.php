<?php

namespace Tests\Feature\Receipts;

use App\Enums\DraftState;
use App\Models\Receipt;
use App\Services\Receipts\Ocr\OcrEngine;
use App\Support\NameNormalizer;
use Symfony\Component\Process\Process;

/**
 * 実際の ImageMagick・Tesseract（jpn+eng、回転検出はosd）・prlimit での OCR。
 * 専用 Docker の外（コマンドや言語データが無い環境）ではスキップする。
 * 画像は GD と NotoSansCJK-Regular.ttc で作った合成領収書（tests/browser/fixtures/synthetic-receipt.png）。
 */
class RealOcrTest extends DraftTestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['prlimit', 'convert', 'tesseract'] as $tool) {
            $path = (string) config('receipts.ocr.'.$tool);
            if (! is_file($path) || ! is_executable($path)) {
                $this->markTestSkipped("OCR 用の {$tool} が無い環境です（専用 Docker で実行してください）。");
            }
        }

        $languages = new Process([(string) config('receipts.ocr.tesseract'), '--list-langs']);
        $languages->run();
        foreach (['jpn', 'eng', 'osd'] as $language) {
            if (! preg_match('/^'.$language.'$/m', $languages->getOutput())) {
                $this->markTestSkipped("Tesseract の言語データ {$language} がありません。");
            }
        }

        $this->tmp = $this->root.'/ocr-tmp';
        mkdir($this->tmp, 0700, true);
        config(['receipts.ocr.temp_root' => $this->tmp]);
    }

    /** 実画像を登録し、実 OCR を通した下書きを返す。 */
    private function realDraft()
    {
        $result = $this->drafts()->registerBatch($this->alice, $this->operationId(), [
            $this->upload($this->fixtureBytes(), 'synthetic-receipt.png'),
        ])[0];
        $this->assertNull($result['error']);

        return $this->drafts()->process($this->alice, $result['draft']);
    }

    public function test_real_ocr_extracts_the_four_candidates_and_excludes_non_payment_amounts(): void
    {
        $draft = $this->realDraft();

        $this->assertSame(DraftState::Completed, $draft->state, '失敗コード: '.($draft->failure_code ?? 'なし'));
        $c = $draft->candidates;

        $normalize = fn (array $names): array => array_map(fn (string $n) => NameNormalizer::normalize($n), $names);
        $this->assertContains(NameNormalizer::normalize('標本中央病院'), $normalize($c['provider']));
        $this->assertContains(NameNormalizer::normalize('テスト ハナコ'), $normalize($c['patient']));
        $this->assertContains('2024-02-29', $c['date'], '令和6年2月29日（うるう日）');
        $this->assertContains(3600, $c['amount']);

        foreach ([1200, 12000, 5000, 1400] as $excluded) {
            $this->assertNotContains($excluded, $c['amount'], "{$excluded} は点数・総医療費・預り金・お釣りで、支払額ではない");
        }

        $this->assertSame([], array_values(array_diff(scandir($this->tmp) ?: [], ['.', '..'])), '一時ファイルは削除される');
        $this->assertSame(1, Receipt::query()->count());
    }

    public function test_real_ocr_text_comes_from_the_stored_image_and_survives_resubmission(): void
    {
        $operation = $this->operationId();
        $file = fn () => $this->upload($this->fixtureBytes(), 'synthetic-receipt.png');

        $first = $this->drafts()->registerBatch($this->alice, $operation, [$file()])[0]['draft'];
        $this->drafts()->process($this->alice, $first);
        $again = $this->drafts()->registerBatch($this->alice, $operation, [$file()])[0]['draft'];

        $this->assertSame($first->id, $again->id);
        $this->assertSame(DraftState::Completed, $again->state);

        $text = app(OcrEngine::class)->recognize(Receipt::query()->sole());
        $this->assertStringContainsString('3600', preg_replace('/\s+/u', '', $text) ?? '');
    }

    public function test_real_ocr_retry_and_blank_image_failure(): void
    {
        $draft = $this->realDraft();
        $this->assertSame(DraftState::Completed, $this->drafts()->retry($this->alice, $draft)->state, 'OCR の再試行');

        // 文字のない真っ白な画像は低品質として失敗表示になる（手入力へ）。
        $blank = imagecreatetruecolor(400, 200);
        imagefill($blank, 0, 0, (int) imagecolorallocate($blank, 255, 255, 255));
        $result = $this->drafts()->registerBatch($this->alice, $this->operationId(), [$this->upload($this->encodeGd($blank, 'png'), 'blank.png')])[0];

        $failed = $this->drafts()->process($this->alice, $result['draft']);
        $this->assertSame(DraftState::Failed, $failed->state);
        $this->assertContains($failed->failure_code, ['no_text', 'no_candidates']);
    }
}
