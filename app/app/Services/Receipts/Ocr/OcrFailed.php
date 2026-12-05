<?php

namespace App\Services\Receipts\Ocr;

use RuntimeException;

/**
 * OCR を実行できなかった理由。$reason は DB の failure_code にそのまま入る（画像や本文は含めない）。
 *   timeout     … 制限時間を超えた
 *   unavailable … コマンドが無い・起動できない
 *   storage     … 保存済み画像を読み出せない
 *   invalid     … 想定外の画像・キー
 *   failed      … コマンドが異常終了した
 */
final class OcrFailed extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('OCR failed: '.$reason);
    }
}
