<?php

namespace App\Services\Receipts\Ocr;

use App\Models\CalendarYear;
use App\Support\NameNormalizer;
use Normalizer;

/**
 * OCR 本文から、医療機関・氏名・支払日・支払額の「候補」を取り出す純粋な変換（保存・ログなし）。
 *
 * - 候補はあくまで候補。確定は利用者が画像と見比べて行う。
 * - 支払額は「お支払額・請求額・窓口負担額」などの見出しの金額だけ。点数・総医療費・預り金・釣銭の行は除く。
 * - 日付は和暦（令和・平成・昭和、R6.2.29 形式）と西暦に対応し、存在しない日付（令和 5 年 2 月 29 日など）は捨てる。
 * - Tesseract は日本語を 1 文字ずつ空白で区切って返すことがあるため、1 文字トークンばかりの行は空白を詰める。
 */
final class ReceiptTextParser
{
    private const WORD = '\p{Han}\p{Hiragana}\p{Katakana}ー々・A-Za-z0-9';

    private const PROVIDER_SUFFIX = '医療センター|クリニック|診療所|病院|医院|歯科|薬局|整骨院|接骨院|治療院';

    private const EXCLUDED_LABEL = '保険点数|合計点数|総点数|点数|総医療費|医療費総額|お?預(?:か)?り金|お?預(?:か)?り|お釣り|お釣|おつり|釣り銭|釣銭|つり銭|お返し';

    private const PAYABLE_LABEL = 'お?支払い?(?:金額|額|金)|ご?請求(?:金額|額)|窓口(?:負担|支払)(?:金額|額)?|(?:患者|自己|本人)負担(?:金額|額|金)|領収(?:金額|額)|今回(?:の)?(?:お)?支払(?:金額|額)?';

    private const NAME_LABEL = '患者氏名|患者名|氏名|お名前|名前';

    /**
     * @return array{provider: list<string>, patient: list<string>, date: list<string>, amount: list<int>}
     */
    public function parse(string $text): array
    {
        $lines = $this->lines($text);

        return [
            'provider' => $this->providers($lines),
            'patient' => $this->patients($lines),
            'date' => $this->dates($lines),
            'amount' => $this->amounts($lines),
        ];
    }

    /** @param array<string, list<mixed>> $candidates */
    public static function isEmpty(array $candidates): bool
    {
        foreach (['provider', 'patient', 'date', 'amount'] as $key) {
            if (($candidates[$key] ?? []) !== []) {
                return false;
            }
        }

        return true;
    }

    // ---- 前処理 ---------------------------------------------------------------------------

    /** @return list<string> */
    private function lines(string $text): array
    {
        $text = mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $normalized = Normalizer::normalize($line, Normalizer::FORM_KC);
            $line = $this->despace(trim(is_string($normalized) ? $normalized : $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** 1 文字トークンが大半の行（文字ごとに区切られた OCR 結果）は空白を詰める。 */
    private function despace(string $line): string
    {
        $tokens = preg_split('/\s+/u', $line) ?: [];
        if (count($tokens) < 3) {
            return preg_replace('/\s+/u', ' ', $line) ?? $line;
        }

        $single = count(array_filter($tokens, fn (string $t): bool => mb_strlen($t) === 1));
        if ($single / count($tokens) >= 0.7) {
            return implode('', $tokens);
        }

        return implode(' ', $tokens);
    }

    // ---- 医療機関 -------------------------------------------------------------------------

    /** @param list<string> $lines @return list<string> */
    private function providers(array $lines): array
    {
        $word = self::WORD;
        $pattern = '/(?<!['.$word.'])(['.$word.']{1,24}?(?:'.self::PROVIDER_SUFFIX.'))/u';
        $found = [];

        foreach ($lines as $line) {
            if (preg_match_all($pattern, $line, $m) < 1) {
                continue;
            }
            foreach ($m[1] as $name) {
                $name = preg_replace('/\A(?:医療機関名?|病院名|医院名|施設名|機関名|領収書|領収証)/u', '', $name) ?? $name;
                if (mb_strlen($name) >= 3) {
                    $found[] = $name;
                }
            }
        }

        return $this->unique($found);
    }

    // ---- 氏名 -----------------------------------------------------------------------------

    /** @param list<string> $lines @return list<string> */
    private function patients(array $lines): array
    {
        $word = '\p{Han}\p{Hiragana}\p{Katakana}ー々A-Za-z';
        $found = [];

        foreach ($lines as $line) {
            if (preg_match('/(?:'.self::NAME_LABEL.')\s*[:：]?\s*(['.$word.']['.$word.' ]{0,29})/u', $line, $m) === 1) {
                $found[] = $m[1];
            } elseif (preg_match('/\A(['.$word.']['.$word.' ]{1,29}?)\s*[様殿]\z/u', $line, $m) === 1) {
                $found[] = $m[1];
            }
        }

        $names = [];
        foreach ($found as $name) {
            $name = NameNormalizer::clean(preg_replace('/\s*[様殿]\z/u', '', $name) ?? $name);
            if (mb_strlen(str_replace(' ', '', $name)) >= 2) {
                $names[] = $name;
            }
        }

        return $this->unique($names);
    }

    // ---- 日付 -----------------------------------------------------------------------------

    /** @param list<string> $lines @return list<string> Y-m-d。支払日・領収日の行を先にする。 */
    private function dates(array $lines): array
    {
        $priority = [];
        $others = [];

        foreach ($lines as $line) {
            $found = [];
            if (preg_match_all('/(令和|平成|昭和)\s*(元|\d{1,2})\s*年\s*(\d{1,2})\s*月\s*(\d{1,2})\s*日?/u', $line, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $found[] = $this->fromEra($x[1], $x[2] === '元' ? 1 : (int) $x[2], (int) $x[3], (int) $x[4]);
                }
            }
            if (preg_match_all('/(?<![A-Za-z0-9])([RHS])\s*(\d{1,2})\s*[.\/]\s*(\d{1,2})\s*[.\/]\s*(\d{1,2})(?!\d)/u', $line, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $found[] = $this->fromEra(['R' => '令和', 'H' => '平成', 'S' => '昭和'][$x[1]], (int) $x[2], (int) $x[3], (int) $x[4]);
                }
            }
            if (preg_match_all('/(?<!\d)(\d{4})\s*(?:年|[\/\-.])\s*(\d{1,2})\s*(?:月|[\/\-.])\s*(\d{1,2})\s*日?(?!\d)/u', $line, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $found[] = $this->ymd((int) $x[1], (int) $x[2], (int) $x[3]);
                }
            }

            $found = array_values(array_filter($found));
            if (preg_match('/支払|領収|会計/u', $line) === 1) {
                array_push($priority, ...$found);
            } else {
                array_push($others, ...$found);
            }
        }

        return $this->unique([...$priority, ...$others]);
    }

    private function fromEra(string $era, int $year, int $month, int $day): ?string
    {
        if ($year < 1) {
            return null;
        }

        [$base, $from, $to] = match ($era) {
            '令和' => [2018, '2019-05-01', '9999-12-31'],
            '平成' => [1988, '1989-01-08', '2019-04-30'],
            default => [1925, '1926-12-25', '1989-01-07'],
        };

        $date = $this->ymd($base + $year, $month, $day);

        return $date !== null && $date >= $from && $date <= $to ? $date : null;
    }

    /** 存在する日付（うるう日を含む）だけを Y-m-d にする。 */
    private function ymd(int $year, int $month, int $day): ?string
    {
        if ($year < CalendarYear::FIRST_SUPPORTED_YEAR || $year > CalendarYear::LAST_SUPPORTED_YEAR || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    // ---- 支払額 ---------------------------------------------------------------------------

    /**
     * 見出しと金額の組を順に拾い、点数・総医療費・預り金・釣銭の見出しの金額は捨てる。
     *
     * @param  list<string>  $lines
     * @return list<int>
     */
    private function amounts(array $lines): array
    {
        $labels = self::EXCLUDED_LABEL.'|'.self::PAYABLE_LABEL;
        $pattern = '/('.$labels.')\s*[:：]?\s*(?:\(円\)\s*)?(?:¥|金)?\s*(\d{1,3}(?:[,.]\d{3})+|\d+)(?![\d,.])/u';
        $paid = [];
        $other = [];

        foreach ($lines as $line) {
            if (preg_match_all($pattern, $line, $m, PREG_SET_ORDER) < 1) {
                continue;
            }
            foreach ($m as $x) {
                if (preg_match('/\A(?:'.self::EXCLUDED_LABEL.')\z/u', $x[1]) === 1) {
                    continue;
                }
                $amount = (int) preg_replace('/\D/', '', $x[2]);
                if ($amount > 999_999_999) {
                    continue;
                }
                if (preg_match('/支払|領収/u', $x[1]) === 1) {
                    $paid[] = $amount;
                } else {
                    $other[] = $amount;
                }
            }
        }

        return array_values(array_unique($paid === [] ? $other : $paid));
    }

    /**
     * @param  list<string|null>  $values
     * @return list<string>
     */
    private function unique(array $values): array
    {
        $seen = [];
        $result = [];
        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }
            $key = NameNormalizer::normalize($value);
            if ($key !== '' && ! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $value;
            }
        }

        return $result;
    }
}
