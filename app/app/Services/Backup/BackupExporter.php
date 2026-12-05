<?php

namespace App\Services\Backup;

use App\Models\User;
use App\Services\Expenses\ExpenseRecorder;
use App\Services\Receipts\ReceiptStorage;
use Illuminate\Support\Facades\DB;
use Throwable;
use ZipArchive;

/**
 * 暗号化バックアップ（ZIP / AES-256）の作成。
 *
 * - 所有者行をロックしたトランザクション内で、データと画像を同じ時点のものとして読む。
 * - 画像は SHA-256 が DB の記録と一致するものだけを入れる（一致しなければ作成を止める）。
 * - パスワードは ZipArchive に渡すだけで、保存・ログ出力・セッションへの格納はしない。
 * - 出力先は BackupTemp の 0700 ディレクトリ。呼び出し側が使い終わったら必ず remove() する。
 */
final class BackupExporter
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        private readonly ExpenseRecorder $recorder,
        private readonly ReceiptStorage $storage,
    ) {}

    /** @return array{temp: BackupTemp, path: string, filename: string} */
    public function export(User $owner, string $password): array
    {
        $subject = BackupIdentity::digest($owner); // 対応しないアカウントはここで止める

        $temp = BackupTemp::create();
        try {
            [$payload, $files, $imagePaths, $imageBytes] = DB::transaction(function () use ($owner, $temp): array {
                $this->recorder->lockOwner($owner);

                return $this->collect($owner, $temp);
            });

            BackupPayload::validate($payload);
            $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
            $data = json_encode($payload, $jsonFlags);
            if (strlen($data) > (int) config('backup.max_data_bytes')) {
                throw BackupException::tooLarge();
            }
            $manifest = [
                'format' => BackupArchive::FORMAT,
                'version' => BackupArchive::VERSION,
                'app' => (string) config('app.name'),
                'created_at' => now()->utc()->format('Y-m-d H:i:s'),
                'subject' => $subject,
                'counts' => array_map('count', $payload),
                'data' => ['entry' => BackupArchive::DATA, 'size' => strlen($data), 'sha256' => hash('sha256', $data)],
                'files' => $files,
            ];
            $manifest['signature'] = BackupIdentity::signManifest($manifest);
            $manifestJson = json_encode($manifest, $jsonFlags);
            $maxBytes = (int) config('backup.max_archive_bytes');
            if (strlen($manifestJson) > (int) config('backup.max_manifest_bytes')
                || $imageBytes + strlen($data) + strlen($manifestJson) > (int) config('backup.max_total_bytes')
                || $imageBytes + strlen($data) + strlen($manifestJson) > $maxBytes) {
                throw BackupException::tooLarge();
            }

            $path = $temp->path('zip');
            $this->write($path, $password, [BackupArchive::MANIFEST => $manifestJson, BackupArchive::DATA => $data], $imagePaths);
            if (filesize($path) > $maxBytes) {
                throw BackupException::tooLarge();
            }
        } catch (Throwable $e) {
            $temp->remove();

            throw $e instanceof BackupException ? $e : BackupException::failed();
        }

        return [
            'temp' => $temp,
            'path' => $path,
            'filename' => 'medical-expense-backup-'.now()->format('Ymd-His').'.zip',
        ];
    }

    private function collect(User $owner, BackupTemp $temp): array
    {
        $payload = BackupSnapshot::capture($owner);
        if (max(array_map('count', $payload)) > (int) config('backup.max_records')
            || 2 + 2 * count($payload['receipts']) > (int) config('backup.max_entries')) {
            throw BackupException::tooLarge();
        }
        $paths = $files = [];
        $totalBytes = 0;

        foreach ($payload['receipts'] as $i => $receipt) {
            $n = $i + 1;
            $row = DB::table('receipts')->where('owner_id', $owner->getKey())->where('uuid', $receipt['uuid'])->first();
            if ($row === null || ! ReceiptStorage::keyBelongsTo((string) $row->storage_key, $owner->getKey())
                || ! ReceiptStorage::keyBelongsTo((string) $row->preview_key, $owner->getKey())) {
                throw BackupException::imageProblem();
            }

            $full = $this->read((string) $row->storage_key);
            $preview = $this->read((string) $row->preview_key);
            if (strlen($full) !== $receipt['size'] || ! hash_equals($receipt['hash'], hash('sha256', $full))
                || ! isset(self::EXTENSIONS[$receipt['mime']])) {
                throw BackupException::imageProblem();
            }

            $fullEntry = sprintf('images/full/%06d.%s', $n, self::EXTENSIONS[$receipt['mime']]);
            $previewEntry = sprintf('images/preview/%06d.jpg', $n);
            foreach ([$fullEntry => $full, $previewEntry => $preview] as $entry => $bytes) {
                $size = strlen($bytes);
                $totalBytes += $size;
                if ($totalBytes > min((int) config('backup.max_archive_bytes'), (int) config('backup.max_total_bytes'))) {
                    throw BackupException::tooLarge();
                }
                $file = $temp->path('img');
                if (@file_put_contents($file, $bytes) !== $size) {
                    throw BackupException::failed();
                }
                $files[] = ['entry' => $entry, 'size' => $size, 'sha256' => hash('sha256', $bytes)];
                $paths[$entry] = $file;
            }

            $payload['receipts'][$i] += [
                'preview_size' => strlen($preview),
                'preview_hash' => hash('sha256', $preview),
                'full_entry' => $fullEntry,
                'preview_entry' => $previewEntry,
            ];
        }

        return [$payload, $files, $paths, $totalBytes];
    }

    private function read(string $key): string
    {
        try {
            $stream = $this->storage->disk()->readStream($key);
            if (! is_resource($stream)) {
                throw BackupException::imageProblem();
            }
            try {
                $cap = (int) config('receipts.max_bytes');
                $bytes = stream_get_contents($stream, $cap + 1);
            } finally {
                fclose($stream);
            }
        } catch (Throwable) {
            $bytes = null;
        }

        return is_string($bytes) && $bytes !== '' && strlen($bytes) <= $cap ? $bytes : throw BackupException::imageProblem();
    }

    private function write(string $path, string $password, array $entries, array $imagePaths): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw BackupException::failed();
        }

        $ok = $zip->setPassword($password);
        foreach ($entries as $name => $bytes) {
            $ok = $ok
                && $zip->addFromString($name, $bytes)
                && $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)
                && $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        foreach ($imagePaths as $name => $file) {
            $ok = $ok
                && $zip->addFile($file, $name)
                && $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password)
                && $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }

        if (! $ok || ! $zip->close() || ! is_file($path)) {
            @$zip->close();

            throw BackupException::failed();
        }
    }
}
