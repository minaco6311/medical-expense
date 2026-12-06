<?php

namespace App\Services\Receipts\Ocr;

use App\Enums\ExpenseCategory;
use App\Models\CalendarYear;
use App\Support\NameNormalizer;
use Normalizer;

/** OCR 本文から確認用の候補だけを抽出する。本文の保存やログ出力は行わない。 */
final class ReceiptTextParser
{
    private const WORD = '\p{Han}\p{Hiragana}\p{Katakana}ー々・A-Za-z0-9';

    private const PROVIDER_SUFFIX = '医療センター|クリニック|診療所|病院|医院|歯科|薬局|ファーマシー|ドラッグストア|整骨院|接骨院|治療院|鍼灸院'
        .'|心療内科|内科|整形外科|外科|小児科|皮膚科|眼科|耳鼻咽喉科|耳鼻科|産婦人科|婦人科|泌尿器科|精神科|デンタルオフィス'
        .'|保健センター|健診センター|検診センター|訪問看護ステーション';

    /** 支店名を伴うことが多い薬局・ドラッグストア（例: 「〇〇薬局 △△店」）。 */
    private const BRANCH_SUFFIX = '薬局|ファーマシー|ドラッグストア';

    /** 医療機関名ではなく診療科などの見出し。 */
    private const PROVIDER_NOT_NAME = '\\A(?:診療科|受診科|科名|診療内容|担当科|標榜科)';

    private const EXCLUDED_LABEL = '保険点数|合計点数|総点数|点数|総医療費|医療費総額|お?預(?:か)?り金|お?預(?:か)?り|お釣り|お釣|おつり|釣り銭|釣銭|つり銭|お返し';

    private const PAID_LABEL = '領収(?:金額合計|額合計|金額|額)|(?:今回(?:の)?)?お?支払[い]?(?:金額|額|金)|合計領収(?:金額|額)';

    private const PAYABLE_LABEL = '合計金額|合計額|ご?請求(?:金額|額)|今回(?:ご)?請求(?:金額|額)?|請求合計|窓口(?:負担|支払)(?:金額|額)?|(?:患者|自己|本人)負担(?:金額|額|金)'
        .'|一部負担金(?:額)?|負担(?:金)?額|お会計|総合計|お買上(?:げ)?(?:金額|額|合計)?|合計';

    private const DATE_LABEL = '(?:支払[い]?|領収|会計|発行|診療|受診)(?:年月)?日';

    private const SEPARATOR = '[\s:|=]*';

    private const NAME_LABEL = '患者氏名|患者名|受診者氏名|受診者名|受診者|氏名|お名前|名前';

    /** @return array{provider: list<string>, patient: list<string>, date: list<string>, amount: list<int>, category: list<string>, preferred_date?: string, preferred_category?: string, amount_requires_review?: true} */
    /**
     * @param  array{providers?: list<string>, patients?: list<string>}  $known  所有者が登録済みの医療機関名・家族名。
     *                                                                     本文に含まれていれば最優先の候補にする。
     */
    public function parse(string $text, array $known = []): array
    {
        $ranked = array_fill_keys(['provider', 'patient', 'date', 'amount', 'category'], []);

        $headers = [];
        // 各パスは独立して評価し、別々のパスの行をつないで値を作らない。
        foreach (explode("\f", $text) as $pass) {
            $lines = $this->lines($pass);
            $headers[] = array_slice($lines, 0, 16);
            $compactPass = $this->compactText($lines);
            $passCandidates = [
                // 読み取った表記を表示に使い、登録済みの名称と一致したものは優先度だけを上げる（同じ正規化キーは1つにまとまる）。
                'provider' => [...$this->providers($lines), ...$this->knownIn($compactPass, $known['providers'] ?? [], true)],
                'patient' => [...$this->patients($lines), ...$this->knownIn($compactPass, $known['patients'] ?? [], false)],
                'date' => $this->dates($lines),
                'amount' => $this->amounts($lines),
                'category' => $this->categories($lines),
            ];
            foreach ($passCandidates as $field => $candidates) {
                $seen = [];
                foreach ($candidates as [$value, $priority]) {
                    $key = NameNormalizer::normalize((string) $value);
                    if ($key === '') {
                        continue;
                    }
                    $seen[$key] = max($seen[$key] ?? 0, $priority);
                    $ranked[$field][$key] ??= ['value' => $value, 'priority' => 0, 'passes' => 0];
                }
                foreach ($seen as $key => $priority) {
                    $ranked[$field][$key]['priority'] = max($ranked[$field][$key]['priority'], $priority);
                    $ranked[$field][$key]['passes']++;
                }
            }
        }

        $preferred = [];
        foreach ($ranked as $field => $entries) {
            $entries = array_values($entries);
            if ($field === 'provider') {
                // 法人名や他の列が混ざったときの短い名称は、別の認識パスでも一致した場合だけ採る。
                $entries = array_values(array_filter($entries, fn (array $entry): bool =>
                    $entry['priority'] !== 2 || $entry['passes'] > 1));
                foreach ($entries as &$entry) {
                    if ($entry['priority'] === 2) {
                        $entry['priority'] = 3;
                    }
                }
                unset($entry);
            }
            usort($entries, fn (array $left, array $right): int =>
                [$right['priority'], $right['passes']] <=> [$left['priority'], $left['passes']]);
            if (in_array($field, ['amount', 'category'], true) && $entries !== []) {
                // 領収額・支払額があれば下位の総計や請求額は候補に混ぜない。
                $entries = array_filter($entries, fn (array $entry): bool => $entry['priority'] === $entries[0]['priority']);
            }
            if ($field === 'date' && isset($entries[0])
                && (! isset($entries[1]) || $entries[0]['priority'] > $entries[1]['priority'])) {
                $preferred['preferred_date'] = $entries[0]['value'];
            }
            if ($field === 'category' && count($entries) === 1 && reset($entries)['priority'] >= 3) {
                $preferred['preferred_category'] = reset($entries)['value'];
            }
            $values = array_column($entries, 'value');
            if ($field === 'provider') {
                $values = array_values(array_filter($values, fn (string $name): bool =>
                    ! str_ends_with($name, '歯科') || ! in_array($name.'医院', $values, true)));
                // 「〇〇薬局」と「〇〇薬局△△店」が両方あれば支店名つきを残す。
                $values = array_values(array_filter($values, fn (string $name): bool => ! array_filter($values,
                    fn (string $other): bool => $other !== $name && str_starts_with($other, $name) && str_ends_with($other, '店'))));
            }
            $ranked[$field] = array_slice($values, 0, 5);
        }

        if ($ranked['amount'] === [] && $ranked['provider'] !== [] && $ranked['date'] !== []) {
            $amount = $this->unlabelledAmount($headers);
            if ($amount !== null) {
                $ranked['amount'] = [$amount];
                $preferred['amount_requires_review'] = true;
            }
        }

        return $ranked + $preferred;
    }

    /** @param array<string, mixed> $candidates */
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
            $line = is_string($normalized) ? $normalized : $line;
            $line = preg_replace('/[｜│┃¦]+/u', '|', $line) ?? $line;
            $line = preg_replace('/[ \t]{3,}/u', ' | ', trim($line)) ?? $line;
            $line = NameNormalizer::clean($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** @param list<string> $lines @return list<array{string, int}> */
    private function providers(array $lines): array
    {
        $found = [];
        foreach ($lines as $line) {
            foreach (explode('|', $line) as $cell) {
                $cell = trim($cell);
                // 法人名が独立して記載されていれば、施設の名称部分を採る。
                $cell = preg_replace('/^医療法人(?:社団|財団)?\s*[^\s:()]+(?:会|法人)[\s:()]+/u', '', $cell) ?? $cell;
                $compact = preg_replace('/\s+/u', '', $cell) ?? $cell;
                $compact = preg_replace('/\A(?:保険医療機関|医療機関名?|病院名|医院名|施設名|機関名|発行者|領収書|領収証)[:=]?/u', '', $compact) ?? $compact;
                $compact = preg_replace('/\A(?:[\p{Han}]{0,2})法人(?:社団|財団)(?:[^()]{1,24}?(?:会|法人))?[()・]*|\A医療法人(?:[^()]{1,24}?(?:会|法人))?[()・]*/u', '', $compact) ?? $compact;
                $compact = self::fixKatakana($compact);
                if (preg_match('/'.self::PROVIDER_NOT_NAME.'/u', $compact)) {
                    continue;
                }
                if (preg_match('/(?<!['.self::WORD.'])(['.self::WORD.']{1,45}(?:'.self::BRANCH_SUFFIX.')['.self::WORD.']{1,12}店)(?!['.self::WORD.'])/u', $compact, $branch) === 1
                    && $this->namedFacility(self::trimName($branch[1]))) {
                    $found[] = [self::trimName($branch[1]), 3];
                }
                // 末尾の長い候補を優先する。「歯科医院」の途中で「歯科」に切らない。
                if (preg_match('/(?<!['.self::WORD.'])(['.self::WORD.']{1,45}(?:'.self::PROVIDER_SUFFIX.'))/u', $compact, $m) !== 1) {
                    continue;
                }
                $name = self::trimName($m[1]);
                if (! $this->namedFacility($name)) {
                    continue;
                }
                $priority = str_ends_with($name, '歯科') ? 1 : 3;
                if ($priority === 3 && preg_match('/医療機関名|施設名/u', $cell)) {
                    $priority = 4;
                }
                $found[] = [$name, $priority];

                $alias = preg_replace(
                    '/\A(?:(?:\p{Han}\s*){0,2}法\s*人\s*(?:社\s*団|財\s*団)\s+[^\s:()]+\s+|(?:[A-Za-z]{1,8}\s+){1,3})(?=[\p{Han}\p{Hiragana}\p{Katakana}])/u',
                    '',
                    $cell,
                ) ?? $cell;
                if ($alias !== $cell) {
                    $alias = preg_replace('/\s+/u', '', $alias) ?? $alias;
                    if ($alias !== $name && $this->namedFacility($alias)
                        && preg_match('/\A['.self::WORD.']{1,45}(?:'.self::PROVIDER_SUFFIX.')\z/u', $alias)) {
                        $found[] = [$alias, 2];
                    }
                }
            }
        }

        return $found;
    }

    private function namedFacility(string $name): bool
    {
        return ! in_array($name, ['医療機関', '保険薬局', '調剤薬局', '歯科医院', '歯科診療所', '保険医療機関'], true)
            && preg_match('/'.self::PROVIDER_NOT_NAME.'/u', $name) !== 1;
    }

    /** 罫線や箇条書きの記号が名前の前後に付いた場合に取り除く。 */
    private static function trimName(string $name): string
    {
        return preg_replace('/\A[・ー]+|[・]+\z/u', '', $name) ?? $name;
    }

    /** OCR で崩れやすいカタカナ（長音記号・小さいッ）を直す。 */
    private static function fixKatakana(string $value): string
    {
        $value = preg_replace('/(?<=\p{Katakana})[\-一ｰ‐―−~〜](?=\p{Katakana}|\z|店)/u', 'ー', $value) ?? $value;

        return str_replace(['クリニツク', 'クリニッタ', 'ファ一マシ一', 'フアーマシー', 'ドラツグ'], ['クリニック', 'クリニック', 'ファーマシー', 'ファーマシー', 'ドラッグ'], $value);
    }

    /** @param list<string> $lines */
    private function compactText(array $lines): string
    {
        return self::fixKatakana(NameNormalizer::normalize(str_replace('|', '', implode('', $lines))));
    }

    /**
     * 登録済みの名称が本文中にあれば最優先の候補にする（登録名をそのまま返す）。
     *
     * @param  list<string>  $names
     * @return list<array{string, int}>
     */
    private function knownIn(string $compact, array $names, bool $facility): array
    {
        $found = [];
        foreach ($names as $name) {
            $key = $facility ? NameNormalizer::facility($name) : NameNormalizer::normalize($name);
            if (mb_strlen($key) >= ($facility ? 3 : 2) && str_contains($compact, self::fixKatakana($key))) {
                $found[] = [$name, 6];
            }
        }

        return $found;
    }

    /** @param list<string> $lines @return list<array{string, int}> */
    private function patients(array $lines): array
    {
        $word = '\p{Han}\p{Hiragana}\p{Katakana}ー々A-Za-z';
        $found = [];
        foreach ($this->withFollowingValue($lines, self::NAME_LABEL) as $line) {
            // 「氏 名」のように分断された見出しだけを詰め、氏名中の空白は残す。
            $line = $this->joinLabels($line, self::NAME_LABEL);
            $label = preg_match('/(?:'.self::NAME_LABEL.')'.self::SEPARATOR.'/u', $line, $m, PREG_OFFSET_CAPTURE);
            $value = $label ? substr($line, $m[0][1] + strlen($m[0][0])) : $line;
            if ($label) {
                $value = preg_replace('/\A[・。._\s|:]+/u', '', $value) ?? $value;
            }
            if (! $label && str_contains($line, '|')) {
                foreach (explode('|', $line) as $cell) {
                    if (preg_match('/[様殿]\s*$/u', $cell)) {
                        $value = $cell;
                        break;
                    }
                }
            }
            $honorific = preg_match('/[様殿](?![\p{Han}\p{Hiragana}\p{Katakana}])/u', $value) === 1;
            $value = preg_split('/[様殿](?![\p{Han}\p{Hiragana}\p{Katakana}])|患者(?:番号|ID)|診察券|領収書番号|'.self::DATE_LABEL.'|生年月日|[|:\d]/u', $value, 2)[0] ?? '';
            $name = NameNormalizer::clean($value);
            if (! $label && ! $honorific) {
                continue;
            }
            if (preg_match('/\A['.$word.']['.$word.' ]{1,39}\z/u', $name)
                && ! preg_match('/'.self::NAME_LABEL.'|領収書|番号|医療機関|院長|担当医|発行者|'.self::PROVIDER_SUFFIX.'/u', $name)) {
                $priority = ($label ? 3 : 1) + (int) $honorific;
                if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $name)) {
                    // 列の端が英字として混ざることがある。日英混在の候補は残し、他パスとの一致を優先する。
                    $priority += preg_match('/[A-Za-z]/', $name) ? -1 : 1;
                }
                $found[] = [$name, $priority];
            }
        }

        return $found;
    }

    /** @param list<string> $lines @return list<array{string, int}> */
    private function dates(array $lines): array
    {
        $found = [];
        foreach ($this->withFollowingValue($lines, self::DATE_LABEL) as $line) {
            $line = preg_replace('/[\s|]+/u', '', $line) ?? $line;
            foreach (preg_split('/(?=(?:'.self::DATE_LABEL.'|生年月日|有効期限))/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
                if (preg_match('/^(?:生年月日|有効期限)/u', $part)) {
                    continue;
                }
                $priority = match (true) {
                    preg_match('/^(?:支払[い]?|領収|会計)(?:年月)?日/u', $part) === 1 => 4,
                    preg_match('/^発行(?:年月)?日/u', $part) === 1 => 3,
                    preg_match('/^(?:診療|受診)(?:年月)?日/u', $part) === 1 => 2,
                    default => 1,
                };
                $values = [];
                if (preg_match_all('/(令和|平成|昭和)(元|\d{1,2})[年.\/\-](\d{1,2})[月.\/\-](\d{1,2})日?(?!\d)/u', $part, $m, PREG_SET_ORDER)) {
                    foreach ($m as $x) {
                        $values[] = $this->fromEra($x[1], $x[2] === '元' ? 1 : (int) $x[2], (int) $x[3], (int) $x[4]);
                    }
                }
                // 元号を省いた「8年12月4日」は令和として読む（生年月日・有効期限は上で除外済み）。
                if (preg_match_all('/(?<!\d|令和|平成|昭和|元)(\d{1,2})年(\d{1,2})月(\d{1,2})日/u', $part, $m, PREG_SET_ORDER)) {
                    foreach ($m as $x) {
                        $reiwa = $this->fromEra('令和', (int) $x[1], (int) $x[2], (int) $x[3]);
                        if ($reiwa !== null && $reiwa <= date('Y-m-d', time() + 86400)) {
                            $values[] = $reiwa;
                        }
                    }
                }
                if (preg_match_all('/(?<![A-Za-z0-9])([RHS])(\d{1,2})[.\/\-](\d{1,2})[.\/\-](\d{1,2})(?!\d)/iu', $part, $m, PREG_SET_ORDER)) {
                    foreach ($m as $x) {
                        $values[] = $this->fromEra(['R' => '令和', 'H' => '平成', 'S' => '昭和'][strtoupper($x[1])], (int) $x[2], (int) $x[3], (int) $x[4]);
                    }
                }
                if (preg_match_all('/(?<!\d)(\d{4})(?:年|[\/\-.])(\d{1,2})(?:月|[\/\-.])(\d{1,2})日?(?!\d)/u', $part, $m, PREG_SET_ORDER)) {
                    foreach ($m as $x) {
                        $values[] = $this->ymd((int) $x[1], (int) $x[2], (int) $x[3]);
                    }
                }
                foreach (array_filter($values) as $value) {
                    $found[] = [$value, $priority];
                }
            }
        }

        return $found;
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

    /** @param list<string> $lines @return list<array{int, int}> */
    private function amounts(array $lines): array
    {
        $paid = self::PAID_LABEL;
        $labels = self::EXCLUDED_LABEL.'|'.$paid.'|'.self::PAYABLE_LABEL;
        $pattern = '/('.$labels.')'.self::SEPARATOR.'(?:\(円\)\s*)?(?:[¥￥\\\\Y]|金)?\s*(\d{1,3}(?:[,.]\d{3})+|\d+)(?![\d,.\/\-])(?:\s*円)?(?!\s*(?:点|割|%))/u';
        $found = [];
        foreach ($this->withFollowingValue($lines, $paid.'|'.self::PAYABLE_LABEL) as $line) {
            $line = preg_replace('/\s+/u', '', $line) ?? $line;
            $line = preg_replace('/(領収|支払[い]?|負担)\|+(?=金額|額|金)/u', '$1', $line) ?? $line;
            $line = preg_replace('/(領収(?:金額|額))\|+(?=合計)/u', '$1', $line) ?? $line;
            if (! preg_match_all($pattern, $line, $m, PREG_SET_ORDER)) {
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
                $found[] = [$amount, preg_match('/\A(?:'.$paid.')\z/u', $x[1]) ? 3 : 1];
            }
        }

        return $found;
    }

    /** @param list<list<string>> $headers */
    private function unlabelledAmount(array $headers): ?int
    {
        $votes = [];
        $isReceipt = false;
        $digits = '(?:\d{1,3}(?:[,.]\d{3})+|\d{1,9})';
        foreach ($headers as $lines) {
            $seen = [];
            foreach ($lines as $line) {
                $line = preg_replace('/\s+/u', '', $line) ?? $line;
                if (preg_match('/見積書|領収予定|領収前|未払い|未領収/u', $line)) {
                    return null;
                }
                $isReceipt = $isReceipt || preg_match('/領収(?:書|証|日|額|金額)|請求兼領収|受領証/u', str_replace('|', '', $line)) === 1;
                if (preg_match('/'.self::EXCLUDED_LABEL.'|単価|消費税|税率|値引|返金|残高/u', $line)) {
                    continue;
                }
                foreach (explode('|', $line) as $cell) {
                    if (preg_match('/\A(?:[¥\\\\]('.$digits.')円?|('.$digits.')円)\z/u', $cell, $m)) {
                        $amount = (int) preg_replace('/\D/', '', ($m[1] !== '' ? $m[1] : $m[2]));
                        if ($amount <= 999_999_999) {
                            $seen[$amount] = true;
                        }
                    }
                }
            }
            foreach (array_keys($seen) as $amount) {
                $votes[$amount] = ($votes[$amount] ?? 0) + 1;
            }
        }

        $corroborated = array_filter($votes, fn (int $count): bool => $count >= 2);

        return $isReceipt && count($corroborated) === 1 ? array_key_first($corroborated) : null;
    }

    /** @param list<string> $lines @return list<array{string, int}> */
    private function categories(array $lines): array
    {
        $found = [];
        foreach ($lines as $line) {
            $line = preg_replace('/[\s|]+/u', '', $line) ?? $line;
            $signals = [
                ExpenseCategory::Care->value => '介護保険(?:サービス|利用料)|居宅(?:介護|サービス)|訪問介護|通所介護',
                ExpenseCategory::Medicine->value => '調剤(?:料|報酬|明細|基本料|技術料|[・･]医薬品)|薬剤料|医薬品(?:購入|代|費)|処方薬',
                ExpenseCategory::Treatment->value => '診療[・･]治療|歯科診療|診療報酬|(?:初|再)診料|治療費|診療費|(?:保険|診療|総)点数|保険診療',
                ExpenseCategory::Other->value => 'その他の医療費|医療用(?:器具|装具)|治療用装具',
            ];
            foreach ($signals as $category => $pattern) {
                if (preg_match('/'.$pattern.'/u', $line)) {
                    $found[] = [$category, str_contains($line, '点数') ? 1 : 3];
                }
            }
        }
        $strong = array_filter($found, fn (array $entry): bool => $entry[1] === 3);

        return array_values($strong !== [] ? $strong : $found);
    }

    /** Separate table rows can contain a label followed by a standalone value in the next OCR line. */
    private function withFollowingValue(array $lines, string $labels): array
    {
        $joined = [];
        foreach ($lines as $i => $line) {
            $joined[] = $line;
            $label = $labels === self::NAME_LABEL ? $this->joinLabels($line, $labels) : (preg_replace('/\s+/u', '', $line) ?? $line);
            $next = $lines[$i + 1] ?? '';
            if ($next !== '' && preg_match('/\A(?:'.$labels.')'.self::SEPARATOR.'\z/u', $label)) {
                $joined[] = $label.' | '.$next;
            }
        }

        return $joined;
    }

    private function joinLabels(string $line, string $labels): string
    {
        $pattern = implode('|', array_map(
            fn (string $label): string => preg_match('/\A\p{Han}+\z/u', $label)
                ? implode('\\s*', mb_str_split($label))
                : $label,
            explode('|', $labels),
        ));

        return preg_replace_callback('/'.$pattern.'/u', fn (array $m): string => str_replace(' ', '', $m[0]), $line) ?? $line;
    }
}
