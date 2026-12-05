<?php

namespace App\Services\Receipts\Ocr;

/** Tesseract の疎な文字認識結果を、画面内の座標に沿って表の行へ戻す。 */
final class TesseractRows
{
    public static function fromTsv(string $tsv): string
    {
        $words = [];
        foreach (explode("\n", $tsv) as $line) {
            $columns = explode("\t", $line, 12);
            if (count($columns) !== 12 || $columns[0] !== '5' || (float) $columns[10] < 15 || trim($columns[11]) === '') {
                continue;
            }
            [$left, $top, $width, $height] = array_map('intval', array_slice($columns, 6, 4));
            $words[] = ['left' => $left, 'right' => $left + $width, 'middle' => $top + $height / 2, 'height' => $height, 'text' => trim($columns[11])];
        }
        usort($words, fn (array $a, array $b): int => [$a['middle'], $a['left']] <=> [$b['middle'], $b['left']]);

        $rows = [];
        foreach ($words as $word) {
            $nearby = array_key_last($rows);
            if ($nearby === null || abs($word['middle'] - $rows[$nearby]['middle']) > 0.48 * max($word['height'], $rows[$nearby]['height'])) {
                $rows[] = ['middle' => $word['middle'], 'height' => $word['height'], 'words' => [$word]];
                continue;
            }
            $count = count($rows[$nearby]['words']);
            $rows[$nearby]['middle'] += ($word['middle'] - $rows[$nearby]['middle']) / ($count + 1);
            $rows[$nearby]['height'] = max($rows[$nearby]['height'], $word['height']);
            $rows[$nearby]['words'][] = $word;
        }

        return implode("\n", array_map(self::line(...), $rows));
    }

    private static function line(array $row): string
    {
        $words = $row['words'];
        usort($words, fn (array $a, array $b): int => $a['left'] <=> $b['left']);
        $line = '';
        $previous = null;
        foreach ($words as $word) {
            if ($previous !== null) {
                $gap = $word['left'] - $previous['right'];
                $line .= $gap > 1.5 * max($previous['height'], $word['height']) ? ' | ' : ' ';
            }
            $line .= $word['text'];
            $previous = $word;
        }

        return $line;
    }
}
