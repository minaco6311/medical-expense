<?php

namespace App\Services\Receipts;

use RuntimeException;

/** 領収書画像として受け付けられない。メッセージは利用者にそのまま見せる日本語。 */
final class InvalidReceiptImage extends RuntimeException {}
