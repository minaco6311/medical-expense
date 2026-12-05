<?php

namespace App\Services\Receipts\Drafts;

use RuntimeException;

/** 一度に登録できる枚数の上限を超えた（何も登録していない）。 */
final class BatchTooLarge extends RuntimeException
{
    public function __construct(public readonly int $max)
    {
        parent::__construct('一度に登録できるのは'.$max.'枚までです。枚数を減らして、もう一度送信してください。');
    }
}
