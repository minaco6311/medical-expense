<?php

namespace App\Console\Commands;

use App\Services\Receipts\ReceiptPurger;
use Illuminate\Console\Command;

/** 削除に失敗した領収書画像（receipt_deletions）を再試行して消す。 */
class PurgePendingReceipts extends Command
{
    protected $signature = 'receipts:purge-pending {--limit= : 1 回に試す最大件数（古い順）}';

    protected $description = '削除待ちの領収書画像を再試行して削除する';

    public function handle(ReceiptPurger $purger): int
    {
        $limit = $this->option('limit');
        $result = $purger->purgePending(is_numeric($limit) && (int) $limit > 0 ? (int) $limit : null);

        $this->info("削除 {$result['deleted']} 件 / 失敗 {$result['failed']} 件");

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
