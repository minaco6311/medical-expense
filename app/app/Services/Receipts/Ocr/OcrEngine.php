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
 * - グレースケール画像と、影・罫線を補正した画像を別々に認識する。
 * - 画像・OCR 本文は logs に出さない。失敗は OcrFailed の理由コードだけで伝える。
 */
class OcrEngine
{
    private const TOTAL_TIMEOUT = 85;

    private const FORMATS = ['jpg' => 'jpeg', 'png' => 'png', 'webp' => 'webp'];

    public function __construct(
        private readonly ReceiptStorage $storage,
        private readonly ReceiptTextParser $parser = new ReceiptTextParser,
    ) {}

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

        $deadline = hrtime(true) + self::TOTAL_TIMEOUT * 1_000_000_000;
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
            $text = $this->read($prepared, $dir, $deadline, (int) config('receipts.ocr.psm'));
            $modelDir = config('receipts.ocr.high_accuracy_models');
            if (is_string($modelDir) && is_file($modelDir.'/jpn.traineddata')) {
                $text = $this->readAdditionalPasses($prepared, $dir, $deadline, $modelDir, $text);
            }

            return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
        } finally {
            $this->removeDir($dir);
        }
    }

    private function readAdditionalPasses(string $prepared, string $dir, int $deadline, string $models, string $text): string
    {
        $alternate = null;
        try {
            $alternate = $this->prepareTable($prepared, $dir, $deadline);
            $table = $this->read($alternate, $dir, $deadline, 11, $models, true);
            $text = TesseractRows::fromTsv($table)."\f".$text;
        } catch (OcrFailed) {
            // 補助パスで時間切れになっても、先に得られた結果を利用する。
        }

        $candidates = $this->parser->parse($text);
        foreach (['provider', 'patient', 'date', 'amount'] as $field) {
            if (count($candidates[$field]) === 1) {
                continue;
            }
            try {
                // 罫線除去や強調で文字が欠けた場合に備え、グレースケールでも疎な文字を読む。
                $raw = $this->read($prepared, $dir, $deadline, 11, $models, true);
                $text = TesseractRows::fromTsv($raw)."\f".$text;
            } catch (OcrFailed) {
                // 先に得られた候補は残す。
            }
            break;
        }

        if ($alternate !== null) {
            $candidates = $this->parser->parse($text);
            if ($candidates['amount'] === [] || $candidates['patient'] === []) {
                $text = $this->readRegion($alternate, 'Center', $dir, $deadline, $models, $text);
            }
            if ($candidates['patient'] === [] && $this->parser->parse($text)['patient'] === []) {
                $text = $this->readRegion($alternate, 'North', $dir, $deadline, $models, $text);
            }

            // 横長の帳票は、同じ高さの左右に独立した金額枠と日付欄を持つことがある。
            $size = getimagesize($alternate);
            if ($size && $size[0] > $size[1]) {
                $candidates = $this->parser->parse($text);
                if ($candidates['date'] === []) {
                    $text = $this->readRegion($alternate, 'NorthEast', $dir, $deadline, $models, $text, '64%x51%+0+0');
                }
                if ($candidates['amount'] === []) {
                    $text = $this->readRegion($dir.'/flat.png', 'NorthWest', $dir, $deadline, $models, $text, '64%x48%+0+0', 11);
                }
            }
        }

        return $text;
    }

    private function readRegion(
        string $image,
        string $position,
        string $dir,
        int $deadline,
        string $models,
        string $text,
        ?string $region = null,
        int $psm = 6,
    ): string {
        try {
            $crop = $dir.'/region.png';
            $arguments = [
                '-limit', 'thread', '1', 'png:'.$image, '-gravity', $position,
                '-crop', $region ?? '100%x57%+0+0', '+repage',
            ];
            if ($region !== null) {
                array_push($arguments, '-resize', '150%', '-unsharp', '0x1+0.8+0.02', '-bordercolor', 'white', '-border', '12');
            }
            $convert = $this->limited((string) config('receipts.ocr.convert'), [...$arguments, 'png:'.$crop]);
            $this->run($convert, $dir, $this->remaining($deadline, 8), false);

            $result = $this->read($crop, $dir, $deadline, $psm, $models, $psm === 11);

            return $text."\f".($psm === 11 ? TesseractRows::fromTsv($result) : $result);
        } catch (OcrFailed) {
            return $text;
        }
    }

    private function prepareTable(string $prepared, string $dir, int $deadline): string
    {
        $flat = $dir.'/flat.png';
        $mask = $dir.'/rules.png';
        $output = $dir.'/table.png';
        $convert = (string) config('receipts.ocr.convert');
        $limits = ['-limit', 'memory', '512MiB', '-limit', 'map', '1GiB', '-limit', 'disk', '1GiB', '-limit', 'thread', '1'];
        $stages = [
            // 低解像度の照明マップで影を補正する。文字の画像自体は縮小しない。
            ['png:'.$prepared, '-resize', '1850x1850<',
                '(', '+clone', '-scale', '12.5%', '-blur', '0x3', '-resize', '800%', ')',
                '-compose', 'DivideSrc', '-composite', '-level', '36%,98%', 'png:'.$flat],
            // 長い水平・垂直の直線だけをマスクに拾う。
            ['png:'.$flat, '-negate', '-threshold', '38%',
                '(', '+clone', '-morphology', 'Open', 'Rectangle:110x1', ')',
                '-morphology', 'Open', 'Rectangle:1x110', '-compose', 'Lighten', '-composite',
                '-morphology', 'Dilate', 'Diamond:1', 'png:'.$mask],
            ['png:'.$flat, 'png:'.$mask, '-compose', 'Lighten', '-composite',
                '-compose', 'Over', '-bordercolor', 'white', '-border', '14', '-depth', '8', 'png:'.$output],
        ];
        foreach ($stages as $arguments) {
            $this->run($this->limited($convert, [...$limits, ...$arguments]), $dir,
                $this->remaining($deadline, (int) config('receipts.ocr.convert_timeout')), false);
        }

        return $output;
    }

    private function read(string $image, string $dir, int $deadline, int $psm, ?string $models = null, bool $tsv = false): string
    {
        $languages = (string) config('receipts.ocr.languages');
        if (preg_match('/\A[a-z_]+(?:\+[a-z_]+)*\z/', $languages) !== 1) {
            throw new OcrFailed('unavailable');
        }

        $arguments = [$image, 'stdout', '-l', $languages, '--oem', '1', '--psm', (string) $psm, '--dpi', '300'];
        if ($models !== null) {
            array_push($arguments, '--tessdata-dir', $models);
        }
        if ($tsv) {
            array_push($arguments, '-c', 'tessedit_create_tsv=1');
        }
        $limit = $this->remaining($deadline, (int) config('receipts.ocr.tesseract_timeout'));

        return substr($this->run($this->limited((string) config('receipts.ocr.tesseract'), $arguments), $dir, $limit, true),
            0, (int) config('receipts.ocr.max_output_bytes') * ($tsv ? 4 : 1));
    }

    private function remaining(int $deadline, int $limit): int
    {
        $seconds = min($limit, (int) ceil(($deadline - hrtime(true)) / 1_000_000_000));
        if ($seconds < 1) {
            throw new OcrFailed('timeout');
        }

        return $seconds;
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
