<?php

namespace App\Services\Backup;

use Throwable;

/**
 * バックアップ処理専用の一時ディレクトリ（0700）。ファイル名は常にサーバー生成で、利用者のファイル名は使わない。
 * 終了時は必ず remove()。異常終了で残ったものは sweep() が古い順に片付ける。
 */
final class BackupTemp
{
    private const PATTERN = '/\Amedical-backup-[0-9a-f]{32}\z/';

    private function __construct(public readonly string $dir) {}

    public static function create(): self
    {
        self::sweep();

        $root = self::root();
        $dir = $root.DIRECTORY_SEPARATOR.'medical-backup-'.bin2hex(random_bytes(16));
        if (! @mkdir($dir, 0700) && ! is_dir($dir)) {
            throw BackupException::unreadable();
        }
        @chmod($dir, 0700);

        return new self($dir);
    }

    /** ディレクトリ内の新しいファイルのパス（名前はサーバー生成）。 */
    public function path(string $suffix = 'zip'): string
    {
        return $this->dir.DIRECTORY_SEPARATOR.bin2hex(random_bytes(12)).'.'.$suffix;
    }

    public function remove(): void
    {
        self::removeDir($this->dir);
    }

    /** 1 時間以上前の古い作業ディレクトリを削除する。 */
    public static function sweep(int $olderThanSeconds = 3600): void
    {
        try {
            $root = self::root();
            foreach (@scandir($root) ?: [] as $name) {
                if (preg_match(self::PATTERN, $name) !== 1) {
                    continue;
                }
                $path = $root.DIRECTORY_SEPARATOR.$name;
                $mtime = @filemtime($path);
                if (is_dir($path) && ! is_link($path) && $mtime !== false && $mtime < time() - $olderThanSeconds) {
                    self::removeDir($path);
                }
            }
        } catch (Throwable) {
            // 片付けの失敗で本処理を止めない。
        }
    }

    private static function root(): string
    {
        $root = config('backup.temp_root');

        return rtrim(is_string($root) && $root !== '' ? $root : sys_get_temp_dir(), DIRECTORY_SEPARATOR);
    }

    private static function removeDir(string $dir): void
    {
        if (is_link($dir) || ! is_dir($dir)) {
            return;
        }
        foreach (@scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_dir($path) && ! is_link($path)) {
                self::removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
