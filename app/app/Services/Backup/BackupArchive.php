<?php

namespace App\Services\Backup;

use ZipArchive;

/**
 * 暗号化バックアップ ZIP の読み取り専用リーダー。
 *
 * - エントリは「定義済みの名前」だけ。ディスクへは一切展開せず（extractTo は使わない）、メモリ上に読むだけ。
 * - 開く時点で、全エントリの名前・重複・暗号化方式（AES-256 のみ）・件数・宣言サイズ・圧縮率を検査する。
 * - 読むときは宣言サイズではなく「実際に読んだバイト数」で上限を数え、宣言サイズ・SHA-256 と照合する。
 * - 例外のメッセージは固定文のみ（パスワード・内容・パスを含めない）。
 */
final class BackupArchive
{
    public const FORMAT = 'medical-expense-backup';

    public const VERSION = 1;

    public const MANIFEST = 'manifest.json';

    public const DATA = 'data.json';

    private const NAME_PATTERN = '#\A(?:manifest\.json|data\.json|images/full/\d{6}\.(?:jpg|png|webp)|images/preview/\d{6}\.jpg)\z#';

    private const CHUNK = 65536;

    /** @var array<string, array{index: int, size: int}> */
    private array $entries = [];

    /** @var array<string, mixed>|null */
    private ?array $manifest = null;

    private int $totalRead = 0;

    private function __construct(private readonly ZipArchive $zip) {}

    public static function open(string $path, string $password): self
    {
        $size = @filesize($path);
        if ($size === false || $size < 1) {
            throw BackupException::unreadable();
        }
        if ($size > (int) config('backup.max_archive_bytes')) {
            throw BackupException::tooLarge();
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw BackupException::unreadable();
        }

        $archive = new self($zip);

        try {
            $archive->inspectEntries();
            $zip->setPassword($password);
            $archive->loadManifest();
        } catch (\Throwable $e) {
            $zip->close();

            throw $e instanceof BackupException ? $e : BackupException::unreadable();
        }

        return $archive;
    }

    public function close(): void
    {
        @$this->zip->close();
    }

    /** @return array<string, mixed> */
    public function manifest(): array
    {
        return $this->manifest ?? throw BackupException::invalid();
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $info = $this->manifest()['data'];
        $raw = $this->readVerified(self::DATA, (int) $info['size'], (string) $info['sha256'], (int) config('backup.max_data_bytes'));

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw BackupException::invalid();
        }

        return is_array($decoded) ? $decoded : throw BackupException::invalid();
    }

    /** manifest に載っている画像ファイルの中身（サイズと SHA-256 を検証済み）。 */
    public function file(string $entry): string
    {
        $declared = $this->manifest()['files'][$entry] ?? null;
        if (! is_array($declared)) {
            throw BackupException::invalid();
        }

        return $this->readVerified($entry, (int) $declared['size'], (string) $declared['sha256'], (int) config('receipts.max_bytes'));
    }

    // ---- 内部 ------------------------------------------------------------------------------

    private function inspectEntries(): void
    {
        $count = $this->zip->numFiles;
        if ($count < 2 || $count > (int) config('backup.max_entries')) {
            throw $count > 2 ? BackupException::tooLarge() : BackupException::invalid();
        }

        $declaredTotal = 0;
        for ($i = 0; $i < $count; $i++) {
            $stat = $this->zip->statIndex($i, ZipArchive::FL_UNCHANGED);
            if (! is_array($stat) || ! isset($stat['name'], $stat['size'], $stat['comp_size'])) {
                throw BackupException::invalid();
            }

            $name = (string) $stat['name'];
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                throw BackupException::invalid();
            }
            if (isset($this->entries[$name])) {
                throw BackupException::invalid(); // 重複
            }
            if (($stat['encryption_method'] ?? ZipArchive::EM_NONE) !== ZipArchive::EM_AES_256) {
                throw BackupException::notEncrypted();
            }

            $size = (int) $stat['size'];
            $compressed = (int) $stat['comp_size'];
            if ($size < 0 || $compressed < 0 || $size > $this->capFor($name)) {
                throw BackupException::tooLarge();
            }
            if ($size > self::CHUNK && ($compressed === 0 || $size / $compressed > (int) config('backup.max_ratio'))) {
                throw BackupException::tooLarge();
            }

            $declaredTotal += $size;
            if ($declaredTotal > (int) config('backup.max_total_bytes')) {
                throw BackupException::tooLarge();
            }

            $this->entries[$name] = ['index' => $i, 'size' => $size];
        }

        if (! isset($this->entries[self::MANIFEST], $this->entries[self::DATA])) {
            throw BackupException::invalid();
        }
    }

    private function capFor(string $name): int
    {
        return match (true) {
            $name === self::MANIFEST => (int) config('backup.max_manifest_bytes'),
            $name === self::DATA => (int) config('backup.max_data_bytes'),
            default => (int) config('receipts.max_bytes'),
        };
    }

    private function loadManifest(): void
    {
        // 復号に失敗する（パスワード違い・改ざん）のはここ。manifest が読めれば以降の失敗は改ざん・破損として扱う。
        $info = $this->entries[self::MANIFEST];
        $raw = $this->consume(self::MANIFEST, $info['size'], (int) config('backup.max_manifest_bytes'), unreadable: true);

        try {
            $manifest = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw BackupException::unreadable();
        }
        if (! is_array($manifest)) {
            throw BackupException::invalid();
        }

        $this->manifest = $this->validateManifest($manifest);
    }

    /**
     * @param  array<string, mixed>  $m
     * @return array<string, mixed> files は entry => {size, sha256} に正規化
     */
    private function validateManifest(array $m): array
    {
        if (($m['format'] ?? null) !== self::FORMAT || ! is_int($m['version'] ?? null)) {
            throw BackupException::invalid();
        }
        if ($m['version'] > self::VERSION) {
            throw BackupException::newerVersion();
        }
        if ($m['version'] !== self::VERSION) {
            throw BackupException::invalid();
        }

        $keys = array_keys($m);
        sort($keys);
        if ($keys !== ['app', 'counts', 'created_at', 'data', 'files', 'format', 'signature', 'subject', 'version']) {
            throw BackupException::invalid();
        }

        if (! is_string($m['signature']) || ! hash_equals(BackupIdentity::signManifest($m), $m['signature'])) {
            throw BackupException::tampered();
        }

        if (! is_string($m['subject']) || preg_match('/\A[0-9a-f]{64}\z/', $m['subject']) !== 1
            || ! is_string($m['created_at']) || ! is_string($m['app']) || strlen($m['app']) > 100
            || ! is_array($m['counts']) || ! is_array($m['data']) || ! is_array($m['files'])) {
            throw BackupException::invalid();
        }

        $data = $m['data'];
        if (($data['entry'] ?? null) !== self::DATA || ! $this->validSizeHash($data) || (int) $data['size'] !== $this->entries[self::DATA]['size']) {
            throw BackupException::invalid();
        }

        $files = [];
        foreach ($m['files'] as $file) {
            if (! is_array($file) || ! is_string($file['entry'] ?? null) || ! $this->validSizeHash($file)
                || preg_match(self::NAME_PATTERN, $file['entry']) !== 1
                || in_array($file['entry'], [self::MANIFEST, self::DATA], true)
                || isset($files[$file['entry']])
                || ! isset($this->entries[$file['entry']])
                || (int) $file['size'] !== $this->entries[$file['entry']]['size']) {
                throw BackupException::invalid();
            }
            $files[$file['entry']] = ['size' => (int) $file['size'], 'sha256' => $file['sha256']];
        }

        // ZIP にあるエントリは manifest が過不足なく宣言していること（未指定のエントリを許さない）。
        $actual = array_diff(array_keys($this->entries), [self::MANIFEST, self::DATA]);
        $declared = array_keys($files);
        sort($actual);
        sort($declared);
        if ($actual !== $declared) {
            throw BackupException::invalid();
        }

        $m['files'] = $files;

        return $m;
    }

    /** @param array<string, mixed> $row */
    private function validSizeHash(array $row): bool
    {
        return is_int($row['size'] ?? null) && $row['size'] >= 0
            && is_string($row['sha256'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $row['sha256']) === 1;
    }

    private function readVerified(string $name, int $declaredSize, string $sha256, int $cap): string
    {
        $entry = $this->entries[$name] ?? throw BackupException::invalid();
        if ($declaredSize !== $entry['size']) {
            throw BackupException::tampered();
        }

        $bytes = $this->consume($name, $entry['size'], $cap, unreadable: false);

        if (! hash_equals($sha256, hash('sha256', $bytes))) {
            throw BackupException::tampered();
        }

        return $bytes;
    }

    /** 実際に読んだ量で上限を数えながら 1 エントリを読む。宣言サイズと違えば失敗。 */
    private function consume(string $name, int $expectedSize, int $cap, bool $unreadable): string
    {
        $fail = static fn (): BackupException => $unreadable ? BackupException::unreadable() : BackupException::tampered();

        $stream = @$this->zip->getStreamIndex($this->entries[$name]['index']);
        if (! is_resource($stream)) {
            throw $fail();
        }

        // libzip は AES の認証（HMAC）の失敗を、ストリームの警告として知らせる。見逃さないよう検知する。
        $warned = false;
        set_error_handler(static function () use (&$warned): bool {
            $warned = true;

            return true;
        });

        $buffer = '';
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, self::CHUNK);
                if ($chunk === false) {
                    throw $fail();
                }

                $length = strlen($chunk);
                $this->totalRead += $length;
                $buffer .= $chunk;

                if (strlen($buffer) > $expectedSize || strlen($buffer) > $cap
                    || $this->totalRead > (int) config('backup.max_total_bytes')) {
                    throw BackupException::tooLarge();
                }
                if ($length === 0 && ! feof($stream)) {
                    throw $fail();
                }
            }
        } finally {
            fclose($stream);
            restore_error_handler();
        }

        if ($warned || strlen($buffer) !== $expectedSize) {
            throw $fail();
        }

        return $buffer;
    }
}
