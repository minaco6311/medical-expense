<?php

namespace App\Support;

/**
 * TRUSTED_PROXIES（カンマ区切りの IP / CIDR）から、明示された proxy だけを取り出す。
 * ワイルドカード（* / **）・不正な値・空は無視する。空なら誰も信頼せず、X-Forwarded-* は無視される。
 */
final class TrustedProxies
{
    /** @return list<string> */
    public static function parse(?string $value): array
    {
        $out = [];

        foreach (explode(',', (string) $value) as $entry) {
            $entry = trim($entry);

            if ($entry !== '' && self::valid($entry)) {
                $out[] = $entry;
            }
        }

        return array_values(array_unique($out));
    }

    private static function valid(string $entry): bool
    {
        [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);

        $v4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $v6 = ! $v4 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;

        if (! $v4 && ! $v6) {
            return false;
        }

        if ($mask === null) {
            return true;
        }

        // /0 は全アドレスを信頼してしまうので認めない。
        return preg_match('/\A[0-9]{1,3}\z/', $mask) === 1
            && (int) $mask >= 1
            && (int) $mask <= ($v4 ? 32 : 128);
    }
}
