<?php

namespace App\Services\Exports;

use App\Enums\ExpenseCategory;
use DOMDocument;
use ZipArchive;

/**
 * 原本準拠 Excel の生成。原本は読むだけ（一時ディレクトリへコピーして、そのコピーだけを変更する）。
 *
 * 変更するのは xl/worksheets/sheet1.xml の B〜J 列・9〜1003 行のセルと、必要なときの workbook.xml の
 * calcPr fullCalcOnLoad="1" だけ。それ以外の ZIP 部品（説明シート・保護・入力規則・図形・画像・印刷設定・
 * calcChain など）は ZipArchive が元のまま持ち越す。A 列と C3/C4 の数式には書かない。
 * XML は文字列として編集し、DOCTYPE/ENTITY を含む部品は拒否する（XXE・ネットワーク取得なし）。
 */
final class MedicalTaxWorkbook
{
    public const FIRST_ROW = 9;

    public const LAST_ROW = 1003;

    private const SHEET = 'xl/worksheets/sheet1.xml';

    private const WORKBOOK = 'xl/workbook.xml';

    private const MAX_PART_BYTES = 16 * 1024 * 1024;

    private const MAX_ENTRIES = 5000;

    /** 列番号(B=2) => [style, 種別] */
    private const COLUMNS = [
        2 => [6, 'text'], 3 => [6, 'text'],
        4 => [6, 'mark'], 5 => [6, 'mark'], 6 => [6, 'mark'], 7 => [6, 'mark'],
        8 => [5, 'int'], 9 => [5, 'int'],
        10 => [40, 'text'],
    ];

    /** 原本の存在と SHA-256 を確認する（プレビュー用）。 */
    public function assertTemplate(): string
    {
        $path = (string) config('medical_tax.template');
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            throw new ExcelExportException('Excel の原本ファイルが配置されていません。環境変数 MEDICAL_TAX_TEMPLATE に読取専用の原本ファイルを指定してください。');
        }
        if (! hash_equals((string) config('medical_tax.template_sha256'), (string) hash_file('sha256', $path))) {
            throw new ExcelExportException('Excel の原本ファイルが想定している版と一致しません。正しい原本を配置してください。');
        }

        return $path;
    }

    /**
     * @param  list<array{family: string, provider: string, categories: list<string>, amount: int, applied: int, date: string|null}>  $rows
     * @return string xlsx のバイト列
     */
    public function render(array $rows): string
    {
        $template = $this->assertTemplate();
        if (count($rows) > self::LAST_ROW - self::FIRST_ROW + 1) {
            throw new ExcelExportException('出力行が上限を超えています。');
        }

        $dir = rtrim(sys_get_temp_dir(), '/').'/medtax-'.bin2hex(random_bytes(8));
        if (! @mkdir($dir, 0700)) {
            throw new ExcelExportException('一時ディレクトリを作成できませんでした。');
        }

        try {
            $copy = $dir.'/book.xlsx';
            if (! @copy($template, $copy)) {
                throw new ExcelExportException('Excel の原本を読み込めませんでした。');
            }
            chmod($copy, 0600);
            // 検証はコピーに対して行う（確認と使用の間に原本が差し替わっても、使うのは検証済みのコピー）。
            if (! hash_equals((string) config('medical_tax.template_sha256'), (string) hash_file('sha256', $copy))) {
                throw new ExcelExportException('Excel の原本ファイルが想定している版と一致しません。正しい原本を配置してください。');
            }

            $this->edit($copy, $rows);

            $bytes = file_get_contents($copy);
            if ($bytes === false) {
                throw new ExcelExportException('Excel ファイルを作成できませんでした。');
            }

            return $bytes;
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    private function edit(string $copy, array $rows): void
    {
        $zip = new ZipArchive;
        if ($zip->open($copy) !== true) {
            throw new ExcelExportException('Excel の原本を開けませんでした。');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new ExcelExportException('Excel の原本の構造が想定と異なります。');
            }

            $sheet = $this->read($zip, self::SHEET);
            $workbook = $this->read($zip, self::WORKBOOK);

            $newSheet = $this->editSheet($sheet, $rows);
            $this->assertWellFormed($newSheet);

            if ($this->needsFullCalc($zip, $sheet)) {
                $newWorkbook = $this->enableFullCalc($workbook);
                if ($newWorkbook !== $workbook) {
                    $this->assertWellFormed($newWorkbook);
                    $zip->addFromString(self::WORKBOOK, $newWorkbook);
                }
            }
            $zip->addFromString(self::SHEET, $newSheet);

            if (! $zip->close()) {
                throw new ExcelExportException('Excel ファイルを書き出せませんでした。');
            }
        } catch (\Throwable $e) {
            @$zip->unchangeAll();
            @$zip->close();
            throw $e;
        }
    }

    private function read(ZipArchive $zip, string $name): string
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > self::MAX_PART_BYTES) {
            throw new ExcelExportException('Excel の原本の構造が想定と異なります（'.$name.'）。');
        }
        $xml = $zip->getFromName($name);
        if (! is_string($xml) || preg_match('/<!(DOCTYPE|ENTITY)/i', $xml) === 1) {
            throw new ExcelExportException('Excel の原本の構造が想定と異なります（'.$name.'）。');
        }

        return $xml;
    }

    private function assertWellFormed(string $xml): void
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $ok = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok) {
            throw new ExcelExportException('Excel の内容を組み立てられませんでした。');
        }
    }

    /** 数式（キャッシュ値つき）や calcChain があるときだけ、開いたときの再計算を指定する。 */
    private function needsFullCalc(ZipArchive $zip, string $sheet): bool
    {
        if ($zip->locateName('xl/calcChain.xml') !== false || preg_match('~<f[\s>/]~', $sheet) === 1) {
            return true;
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (preg_match('~^xl/worksheets/[^/]+\.xml$~', $name) === 1 && $name !== self::SHEET) {
                if (preg_match('~<f[\s>/]~', $this->read($zip, $name)) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function enableFullCalc(string $workbook): string
    {
        if (preg_match('~<calcPr\b([^>]*?)(/?)>~', $workbook, $m, PREG_OFFSET_CAPTURE) === 1) {
            $attrs = $m[1][0];
            if (preg_match('~\sfullCalcOnLoad=(["\'])(.*?)\1~', $attrs, $a) === 1) {
                if (in_array($a[2], ['1', 'true'], true)) {
                    return $workbook;
                }
                $attrs = str_replace($a[0], ' fullCalcOnLoad="1"', $attrs);
            } else {
                $attrs .= ' fullCalcOnLoad="1"';
            }

            return substr_replace($workbook, '<calcPr'.$attrs.$m[2][0].'>', $m[0][1], strlen($m[0][0]));
        }

        $at = strlen($workbook);
        foreach (['oleSize', 'customWorkbookViews', 'pivotCaches', 'smartTagPr', 'smartTagTypes', 'webPublishing', 'fileRecoveryPr', 'webPublishObjects', 'extLst'] as $next) {
            if (preg_match('~<'.$next.'\b~', $workbook, $n, PREG_OFFSET_CAPTURE) === 1) {
                $at = min($at, $n[0][1]);
            }
        }
        if ($at === strlen($workbook)) {
            $at = strrpos($workbook, '</workbook>');
            if ($at === false) {
                throw new ExcelExportException('Excel の原本の構造が想定と異なります（workbook）。');
            }
        }

        return substr_replace($workbook, '<calcPr fullCalcOnLoad="1"/>', $at, 0);
    }

    private function editSheet(string $xml, array $rows): string
    {
        if (preg_match('~<sheetData>(.*)</sheetData>~s', $xml, $m, PREG_OFFSET_CAPTURE) !== 1) {
            throw new ExcelExportException('Excel の原本の構造が想定と異なります（sheetData）。');
        }
        $inner = $m[1][0];
        $innerAt = $m[1][1];

        preg_match_all('~<row\b([^>]*?)(?:/>|>(.*?)</row>)~s', $inner, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $existing = [];
        foreach ($found as $row) {
            if (preg_match('~\sr="(\d+)"~', $row[1][0], $r) !== 1) {
                throw new ExcelExportException('Excel の原本の構造が想定と異なります（行番号）。');
            }
            $existing[(int) $r[1]] = $row;
        }

        $pending = range(self::FIRST_ROW, self::LAST_ROW);
        $out = '';
        $cursor = 0;
        foreach ($existing as $number => $row) {
            $out .= substr($inner, $cursor, $row[0][1] - $cursor);
            foreach ($pending as $k => $n) {
                if ($n < $number) {
                    $out .= $this->buildRow($n, ' r="'.$n.'"', '', $rows[$n - self::FIRST_ROW] ?? null);
                    unset($pending[$k]);
                }
            }
            if ($number >= self::FIRST_ROW && $number <= self::LAST_ROW) {
                $out .= $this->buildRow($number, $row[1][0], $row[2][0] ?? '', $rows[$number - self::FIRST_ROW] ?? null);
                $pending = array_values(array_diff($pending, [$number]));
            } else {
                $out .= $row[0][0];
            }
            $cursor = $row[0][1] + strlen($row[0][0]);
        }
        $out .= substr($inner, $cursor);
        foreach ($pending as $n) {
            $out .= $this->buildRow($n, ' r="'.$n.'"', '', $rows[$n - self::FIRST_ROW] ?? null);
        }

        return substr_replace($xml, $out, $innerAt, strlen($inner));
    }

    /** @param  array<string, mixed>|null  $data */
    private function buildRow(int $number, string $rowAttrs, string $inner, ?array $data): string
    {
        $cells = [];
        if ($inner !== '') {
            preg_match_all('~<c\b([^>]*?)(?:/>|>(.*?)</c>)~s', $inner, $all, PREG_SET_ORDER);
            foreach ($all as $cell) {
                if (preg_match('~\sr="([A-Z]+)'.$number.'"~', $cell[1], $r) !== 1) {
                    throw new ExcelExportException('Excel の原本の構造が想定と異なります（セル番地）。');
                }
                $cells[self::columnNumber($r[1])] = ['attrs' => $cell[1], 'xml' => $cell[0]];
            }
        }

        foreach (self::COLUMNS as $col => [$style, $kind]) {
            $value = $data === null ? null : match ($col) {
                2 => $data['family'],
                3 => $data['provider'],
                4, 5, 6, 7 => in_array(ExpenseCategory::values()[$col - 4], $data['categories'], true) ? '該当する' : null,
                8 => $data['amount'],
                9 => $data['applied'],
                10 => $data['date'],
            };
            $cells[$col] = ['xml' => $this->buildCell($col, $number, $cells[$col]['attrs'] ?? null, $style, $kind, $value)];
        }
        ksort($cells);

        return '<row'.$rowAttrs.'>'.implode('', array_column($cells, 'xml')).'</row>';
    }

    private function buildCell(int $col, int $row, ?string $attrs, int $style, string $kind, string|int|null $value): string
    {
        $attrs ??= ' r="'.self::columnLetter($col).$row.'"';
        $attrs = preg_replace('~\st=(?:"[^"]*"|\'[^\']*\')~', '', $attrs);
        if (preg_match('~\ss=(?:"[^"]*"|\'[^\']*\')~', $attrs) === 1) {
            $attrs = preg_replace('~\ss=(?:"[^"]*"|\'[^\']*\')~', ' s="'.$style.'"', $attrs, 1);
        } else {
            $attrs .= ' s="'.$style.'"';
        }

        if ($value === null || $value === '') {
            return '<c'.$attrs.'/>';
        }
        if ($kind === 'int') {
            return '<c'.$attrs.'><v>'.(int) $value.'</v></c>';
        }

        return '<c'.$attrs.' t="inlineStr"><is><t xml:space="preserve">'
            .htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            .'</t></is></c>';
    }

    private static function columnNumber(string $letters): int
    {
        $n = 0;
        foreach (str_split($letters) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n;
    }

    private static function columnLetter(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $s = chr(65 + ($n - 1) % 26).$s;
            $n = intdiv($n - 1, 26);
        }

        return $s;
    }
}
