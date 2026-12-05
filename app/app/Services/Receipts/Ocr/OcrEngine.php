<?php

namespace App\Services\Receipts\Ocr;

use App\Models\Receipt;
use App\Services\Receipts\ReceiptStorage;
use App\Services\Receipts\ReceiptStorageFailure;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * 保存済みの領収書画像（Storage）を OCR してテキストにする。
 *
 * - 画像は ReceiptStorage から読み、サーバーが作った 0700 の専用一時ディレクトリへ固定名で書く。
 *   パスやコマンドに利用者の入力（ファイル名・本文など）は一切使わない。ディレクトリは必ず削除する。
 * - ImageMagick と Tesseract は Symfony Process の argv 配列（シェルを使わない）で、prlimit の
 *   CPU・メモリ・ファイルサイズ上限と実行時間の制限を付けて動かす。
 * - 前処理: 向き補正 → 縮小（長辺 3000px まで）→ 白背景 → グレースケール → 明暗自動補正 → 傾き補正（-deskew 40%）。
 * - 画像・OCR 本文は logs に出さない。失敗は OcrFailed の理由コードだけで伝える。
 */
class OcrEngine
{
    private const FORMATS = ['jpg' => 'jpeg', 'png' => 'png', 'webp' => 'webp'];

    public function __construct(private readonly ReceiptStorage $storage) {}

    /** @throws OcrFailed */
    public function recognize(Receipt $receipt): string
    {
        $extension = strtolower(pathinfo($receipt->storage_key, PATHINFO_EXTENSION));
        if (! isset(self::FORMATS[$extension])) {
            throw new OcrFailed('invalid');
        }

        try {
            $bytes = $this->storage->contents($receipt);
        } catch (ReceiptStorageFailure) {
            throw new OcrFailed('storage');
        }

        $dir = $this->makeTempDir();
        try {
            $input = $dir.'/input.'.$extension;
            $output = $dir.'/prepared.png';
            if (@file_put_contents($input, $bytes) === false) {
                throw new OcrFailed('failed');
            }
            unset($bytes);

            $this->run($this->convertCommand(self::FORMATS[$extension].':'.$input, 'png:'.$output), $dir, (int) config('receipts.ocr.convert_timeout'), false);
            if (! is_file($output)) {
                throw new OcrFailed('failed');
            }

            $prepared = $this->correctRotation($output, $dir);
            $text = $this->run($this->tesseractCommand($prepared), $dir, (int) config('receipts.ocr.tesseract_timeout'), true);
        } finally {
            $this->removeDir($dir);
        }

        $text = substr($text, 0, (int) config('receipts.ocr.max_output_bytes'));

        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    private function correctRotation(string $prepared, string $dir): string
    {
        try {
            $tesseract = (string) config('receipts.ocr.tesseract');
            $timeout = min(7, (int) config('receipts.ocr.tesseract_timeout'));
            $orientation = $this->run(
                $this->limited($tesseract, [$prepared, 'stdout', '-l', 'osd', '--psm', '0', '--dpi', '300']),
                $dir,
                $timeout,
                true,
            );
            if (preg_match('/^Rotate: (90|180|270)\s*$/m', $orientation, $angle) !== 1) {
                return $prepared;
            }

            $rotated = $dir.'/rotated.png';
            $this->run($this->limited((string) config('receipts.ocr.convert'), [
                '-limit', 'thread', '1', 'png:'.$prepared, '-background', 'white',
                '-rotate', $angle[1], '+repage', 'png:'.$rotated,
            ]), $dir, min(10, (int) config('receipts.ocr.convert_timeout')), false);

            return is_file($rotated) ? $rotated : $prepared;
        } catch (OcrFailed) {
            return $prepared;
        }
    }

    /** @return list<string> */
    private function convertCommand(string $input, string $output): array
    {
        return $this->limited((string) config('receipts.ocr.convert'), [
            '-limit', 'memory', '512MiB',
            '-limit', 'map', '1GiB',
            '-limit', 'disk', '1GiB',
            '-limit', 'thread', '1',
            '-limit', 'time', (string) max(1, (int) config('receipts.ocr.convert_timeout')),
            $input,
            '-auto-orient',
            '-resize', '3000x3000>',
            '-background', 'white', '-alpha', 'remove', '-alpha', 'off',
            '-colorspace', 'Gray',
            '-auto-level',
            '-deskew', '40%',
            '+repage',
            '-depth', '8',
            $output,
        ]);
    }

    /** @return list<string> */
    private function tesseractCommand(string $prepared): array
    {
        $languages = (string) config('receipts.ocr.languages');
        if (preg_match('/\A[a-z_]+(?:\+[a-z_]+)*\z/', $languages) !== 1) {
            throw new OcrFailed('unavailable');
        }

        return $this->limited((string) config('receipts.ocr.tesseract'), [
            $prepared, 'stdout', '-l', $languages, '--psm', (string) (int) config('receipts.ocr.psm'),
        ]);
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private function limited(string $binary, array $arguments): array
    {
        if ($binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            throw new OcrFailed('unavailable');
        }

        $prlimit = (string) config('receipts.ocr.prlimit');
        if ($prlimit === '') {
            return [$binary, ...$arguments];
        }
        if (! is_file($prlimit) || ! is_executable($prlimit)) {
            throw new OcrFailed('unavailable');
        }

        return [
            $prlimit,
            '--cpu='.max(1, (int) config('receipts.ocr.cpu_seconds')),
            '--as='.max(64 * 1024 ** 2, (int) config('receipts.ocr.address_space')),
            '--fsize='.max(1024 ** 2, (int) config('receipts.ocr.file_size')),
            '--core=0',
            '--nofile=256',
            '--',
            $binary,
            ...$arguments,
        ];
    }

    /**
     * @param  list<string>  $command
     *
     * @throws OcrFailed
     */
    private function run(array $command, string $dir, int $timeout, bool $capture): string
    {
        $process = new Process($command, $dir, [
            'TMPDIR' => $dir,
            'MAGICK_TEMPORARY_PATH' => $dir,
            'OMP_THREAD_LIMIT' => '1',
            'APP_KEY' => false,
            'GOOGLE_CLIENT_SECRET' => false,
            'DB_PASSWORD' => false,
            'AWS_ACCESS_KEY_ID' => false,
            'AWS_SECRET_ACCESS_KEY' => false,
            'AWS_SESSION_TOKEN' => false,
        ], null, max(1, $timeout));
        if (! $capture) {
            $process->disableOutput();
        }

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new OcrFailed('timeout');
        } catch (Throwable) {
            throw new OcrFailed('unavailable');
        }

        if (! $process->isSuccessful()) {
            throw new OcrFailed($process->getExitCode() === 127 ? 'unavailable' : 'failed');
        }

        return $capture ? $process->getOutput() : '';
    }

    private function makeTempDir(): string
    {
        $root = config('receipts.ocr.temp_root');
        $root = is_string($root) && $root !== '' ? $root : sys_get_temp_dir();

        $dir = rtrim($root, '/').'/receipt-ocr-'.bin2hex(random_bytes(12));
        if (! @mkdir($dir, 0700) || is_link($dir) || ! is_dir($dir)) {
            throw new OcrFailed('failed');
        }

        return $dir;
    }

    /** 専用ディレクトリの中身（直下のファイルのみ）を消してからディレクトリを消す。 */
    private function removeDir(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && is_file($dir.'/'.$name)) {
                @unlink($dir.'/'.$name);
            }
        }
        @rmdir($dir);
    }
}
