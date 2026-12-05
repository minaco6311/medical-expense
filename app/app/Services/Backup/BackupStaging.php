<?php

namespace App\Services\Backup;

use App\Models\User;
use App\Services\Receipts\ReceiptStorage;
use Illuminate\Contracts\Session\Session;
use Throwable;

/**
 * プレビュー済みの「暗号化されたままの」バックアップを、確認操作までの間だけ private ストレージに置く。
 * - 置くのはアップロードされた ZIP そのもの（AES-256 で暗号化済み）。パスワードは保存しない（確認時に再入力）。
 * - キーはサーバー生成（backups/staging/{owner_id}/{32 桁の 16 進}.zip）。利用者のファイル名・パスは使わない。
 * - 取り出し時はセッションに記録した SHA-256 と照合する。期限切れ・残骸は sweep() が削除する。
 */
final class BackupStaging
{
    public const SESSION_KEY = 'backup.restore';

    private const TOKEN = '/\A[0-9a-f]{32}\z/';

    public function __construct(private readonly ReceiptStorage $storage) {}

    /** @return array{token: string, sha256: string, expires_at: int} */
    public function put(User $owner, string $localPath): array
    {
        $this->sweep($owner);

        $token = bin2hex(random_bytes(16));
        $hash = hash_file('sha256', $localPath);
        $stream = @fopen($localPath, 'rb');
        if ($hash === false || ! is_resource($stream)) {
            throw BackupException::failed();
        }

        try {
            $ok = $this->storage->disk()->put($this->key($owner, $token), $stream);
        } catch (Throwable) {
            $ok = false;
        } finally {
            fclose($stream);
        }
        if (! $ok) {
            throw BackupException::failed();
        }

        return ['token' => $token, 'sha256' => $hash, 'expires_at' => time() + (int) config('backup.preview_ttl')];
    }

    /** 保存済みの ZIP を一時ディレクトリへ複製して、そのパスを返す（SHA-256 が一致しなければ失敗）。 */
    public function fetch(User $owner, string $token, string $sha256, BackupTemp $temp): string
    {
        $remote = null;
        $local = null;

        try {
            $remote = $this->storage->disk()->readStream($this->key($owner, $token));
            $path = $temp->path('zip');
            $local = fopen($path, 'wb');
            if (! is_resource($remote) || ! is_resource($local)) {
                throw BackupException::expired();
            }

            $context = hash_init('sha256');
            $total = 0;
            while (! feof($remote)) {
                $chunk = fread($remote, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($remote))) {
                    throw BackupException::expired();
                }
                $total += strlen($chunk);
                if ($total > (int) config('backup.max_archive_bytes')) {
                    throw BackupException::tooLarge();
                }
                hash_update($context, $chunk);
                if (fwrite($local, $chunk) !== strlen($chunk)) {
                    throw BackupException::failed();
                }
            }
        } catch (BackupException $e) {
            throw $e;
        } catch (Throwable) {
            throw BackupException::expired();
        } finally {
            foreach ([$remote, $local] as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
        }

        if (! hash_equals($sha256, hash_final($context))) {
            throw BackupException::tampered();
        }

        return $path;
    }

    public function forget(User $owner, string $token): void
    {
        try {
            $this->storage->disk()->delete($this->key($owner, $token));
        } catch (Throwable) {
            // 期限切れの sweep が後で片付ける。
        }
    }

    public function discardPending(User $owner, Session $session): void
    {
        $pending = $session->pull(self::SESSION_KEY);
        if (is_array($pending) && is_string($pending['token'] ?? null)) {
            $this->forget($owner, $pending['token']);
        }
    }

    /** 期限（有効期間の 2 倍）を過ぎた、この所有者の保管ファイルを削除する。 */
    public function sweep(User $owner): void
    {
        try {
            $disk = $this->storage->disk();
            foreach ($disk->files('backups/staging/'.$owner->getKey()) as $file) {
                if (preg_match('#\Abackups/staging/'.$owner->getKey().'/[0-9a-f]{32}\.zip\z#', $file) === 1
                    && $disk->lastModified($file) < time() - 2 * (int) config('backup.preview_ttl')) {
                    $disk->delete($file);
                }
            }
        } catch (Throwable) {
            // 片付けの失敗で本処理を止めない。
        }
    }

    private function key(User $owner, string $token): string
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            throw BackupException::expired();
        }

        return 'backups/staging/'.$owner->getKey().'/'.$token.'.zip';
    }
}
