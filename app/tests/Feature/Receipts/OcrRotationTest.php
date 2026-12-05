<?php

namespace Tests\Feature\Receipts;

use App\Services\Receipts\Ocr\OcrEngine;
use App\Services\Receipts\Ocr\ReceiptTextParser;
use App\Support\NameNormalizer;

final class OcrRotationTest extends ReceiptTestCase
{
    public function test_real_ocr_recovers_a_sideways_synthetic_receipt(): void
    {
        $fixture = dirname(__DIR__, 2).'/browser/fixtures/synthetic-receipt.png';
        $sideways = imagerotate(imagecreatefrompng($fixture), -90, 0);
        ob_start();
        imagepng($sideways);
        $bytes = ob_get_clean();

        $expense = $this->createExpense(['status' => 'draft']);
        $receipt = $this->service()->attachUpload($this->alice, $expense, $this->upload($bytes, 'synthetic-sideways.png'));
        $recognized = app(OcrEngine::class)->recognize($receipt);
        $candidates = app(ReceiptTextParser::class)->parse($recognized);

        $this->assertContains('標本中央病院', $candidates['provider']);
        $this->assertContains(NameNormalizer::normalize('テスト ハナコ'), array_map(NameNormalizer::normalize(...), $candidates['patient']));
        $this->assertContains('2024-02-29', $candidates['date']);
        $this->assertSame([3600], $candidates['amount']);
    }

    public function test_actual_zero_payment_is_not_confused_with_claims_or_negative_amounts(): void
    {
        $result = app(ReceiptTextParser::class)->parse("請求額：12,000円\nお支払額：-5,000円\nお支払額：0円\n釣銭：300円");

        $this->assertSame([0], $result['amount']);
    }
}
