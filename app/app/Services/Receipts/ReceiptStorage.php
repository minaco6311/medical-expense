<?php

namespace App\Services\Receipts;

use App\Models\Receipt;
use App\Models\ReceiptDeletion;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * private ディスク（local / S3）上の領収書画像。URL は発行せず、読み出しは Laravel 経由のストリームのみ。
 * キーはサーバーが生成するランダム値だけで、receipts/{owner_id}/{40 桁の 16 進}[-preview].{jpg|png|webp}。
 * 所有者 ID をキーに含めるので、削除時に「このキーはこの所有者のもの」と検証できる。
 */
final class ReceiptStorage
{
    private const KEY_PATTERN = '#\Areceipts/(\d+)/[0-9a-f]{40}(?:-preview)?\.(?:jpg|png|webp)\z#';

    public function disk(): Filesystem
    {
        return Storage::disk((string) config('receipts.disk'));
    }

    /**
     * 全寸版と縮小版を書き込む（DB を変更する前に呼ぶ）。片方でも失敗したら書いた分を片付けて例外にする。
     *
     * @return array{storage_key: string, preview_key: string}
     */
    public function store(int $ownerId, ProcessedImage $image): array
    {
        $base = 'receipts/'.$ownerId.'/'.bin2hex(random_bytes(20));
        $keys = ['storage_key' => $base.'.'.$image->extension, 'preview_key' => $base.'-preview.jpg'];

        try {
            if (! $this->disk()->put($keys['storage_key'], $image->fullBytes)
                || ! $this->disk()->put($keys['preview_key'], $image->previewBytes)) {
                throw new ReceiptStorageFailure;
            }
        } catch (Throwable) {
            foreach ($keys as $key) {
                try {
                    $this->delete($key);
                } catch (Throwable) {
                    try {
                        ReceiptDeletion::schedule($ownerId, $key);
                    } catch (Throwable) {
                        Log::warning('Receipt cleanup could not be scheduled.');
                    }
                }
            }

            throw new ReceiptStorageFailure('領収書の画像を保存できませんでした。再度お試しください。');
        }

        return $keys;
    }

    public function delete(string $key): void
    {
        if (! $this->disk()->delete($key)) {
            throw new ReceiptStorageFailure('領収書の画像を削除できませんでした。');
        }
    }

    /** キーが所有者のものとして生成された形式か。 */
    public static function keyBelongsTo(string $key, int $ownerId): bool
    {
        return preg_match(self::KEY_PATTERN, $key, $m) === 1 && (int) $m[1] === $ownerId;
    }

    /**
     * 全寸版の画像データ（OCR など、サーバー内の処理用）。キーが所有者のものでなければ読まない。
     *
     * @throws ReceiptStorageFailure
     */
    public function contents(Receipt $receipt): string
    {
        if (! self::keyBelongsTo($receipt->storage_key, $receipt->owner_id)) {
            throw new ReceiptStorageFailure('領収書の画像を読み出せませんでした。');
        }

        try {
            $bytes = $this->disk()->get($receipt->storage_key);
        } catch (Throwable) {
            $bytes = null;
        }
        if (! is_string($bytes) || $bytes === '') {
            throw new ReceiptStorageFailure('領収書の画像を読み出せませんでした。');
        }

        return $bytes;
    }

    /** 画像のストリーム応答。外部 URL は使わず、キャッシュ・MIME 推測を許さない。 */
    public function response(Receipt $receipt, bool $preview): StreamedResponse
    {
        $key = $preview ? $receipt->preview_key : $receipt->storage_key;

        if (! self::keyBelongsTo($key, $receipt->owner_id)) {
            abort(404);
        }

        $stream = null;
        try {
            $stream = $this->disk()->readStream($key);
            $size = $preview ? $this->disk()->size($key) : $receipt->size;
        } catch (Throwable) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            abort(404);
        }
        if (! is_resource($stream)) {
            abort(404);
        }

        $mime = $preview ? 'image/jpeg' : $receipt->mime;
        $extension = $preview ? 'jpg' : pathinfo($key, PATHINFO_EXTENSION);

        return response()->stream(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) $size,
            'Content-Disposition' => 'inline; filename="receipt.'.$extension.'"',
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; sandbox",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
