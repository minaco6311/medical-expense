<?php

namespace App\Services\Receipts;

/** 検証・再エンコード済みの画像（全寸版と縮小版）。メタデータは含まない。 */
final readonly class ProcessedImage
{
    public function __construct(
        public string $mime,
        public string $extension,
        public string $fullBytes,
        public string $previewBytes,
        public int $width,
        public int $height,
    ) {}

    public function size(): int
    {
        return strlen($this->fullBytes);
    }

    public function hash(): string
    {
        return hash('sha256', $this->fullBytes);
    }
}
