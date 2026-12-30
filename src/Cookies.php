<?php

declare(strict_types=1);

namespace Metrion;

/**
 * Metrion's first-party cookies: their names and value formats (spec/EDGE.md, "Cookies"). The
 * same formats the plugins use.
 */
final class Cookies
{
    public const SEPARATOR = '--';

    /** Default names, keyed as in `config()['cookie_names']`. An installation can rename them. */
    public const DEFAULT_NAMES = [
        'user' => 'me_uid',
        'session' => 'me_sid',
        'consent' => 'me_consent',
        'click_ids' => 'me_cids',
    ];

    /** The ad platforms' own cookies, by their field in `ad_cookies`. */
    public const AD_COOKIES = [
        'fbp' => '_fbp',
        'fbc' => '_fbc',
        'ttp' => '_ttp',
        'uetvid' => '_uetvid',
        'uetmsclkid' => '_uetmsclkid',
        'obref' => '__obref',
        'gcl_aw' => '_gcl_aw',
        'gcl_dc' => '_gcl_dc',
    ];

    /**
     * The five cookie names of an installation. `user_js` is the script-readable copy of the
     * HttpOnly user cookie: its name plus `_js`.
     *
     * @param array<string, string> $names overrides for user, session, consent, click_ids
     * @return array{user: string, user_js: string, session: string, consent: string, click_ids: string}
     */
    public static function names(array $names = []): array
    {
        $names = array_filter(array_intersect_key($names, self::DEFAULT_NAMES)) + self::DEFAULT_NAMES;
        return [
            'user' => $names['user'],
            'user_js' => $names['user'] . '_js',
            'session' => $names['session'],
            'consent' => $names['consent'],
            'click_ids' => $names['click_ids'],
        ];
    }

    /**
     * A `Cookie` request header as name => decoded value. The first of two cookies with one name
     * wins, as in PHP's `$_COOKIE`.
     *
     * @return array<string, string>
     */
    public static function parseHeader(string $header): array
    {
        $cookies = [];
        foreach (self::pairs($header) as [$name, $value]) {
            $cookies[$name] ??= rawurldecode($value);
        }
        return $cookies;
    }

    /**
     * A `Cookie` header with only Metrion's cookies left, values untouched. Everything else,
     * the shop's session cookie first of all, must never reach Metrion.
     *
     * @param array<string, string> $names as for names()
     */
    public static function filterHeader(string $header, array $names = []): string
    {
        $allowed = array_values(self::names($names));
        $kept = [];
        foreach (self::pairs($header) as [$name, $value]) {
            if (in_array($name, $allowed, true)) {
                $kept[] = $name . '=' . $value;
            }
        }
        return implode('; ', $kept);
    }

    /** The id part of a cookie value: everything before the first separator. */
    public static function baseId(string $value): string
    {
        return explode(self::SEPARATOR, $value, 2)[0];
    }

    /** One `--` separated part of a cookie value as a whole number, 0 when it is not one. */
    public static function numberPart(string $value, int $index): int
    {
        $part = explode(self::SEPARATOR, $value)[$index] ?? '';
        return preg_match('/^\d{1,15}$/D', $part) === 1 ? (int) $part : 0;
    }

    /**
     * The consent cookie as the API's `consent` object, or null when it is missing or unreadable.
     *
     * @return array<string, bool|int>|null
     */
    public static function parseConsent(string $value): ?array
    {
        $decoded = self::decodeJson($value);
        if ($decoded === null) {
            return null;
        }

        $consent = [
            'marketing' => ($decoded['allow_marketing'] ?? null) === '1',
            'pii' => ($decoded['allow_pii'] ?? null) === '1',
            'uid' => ($decoded['allow_uid'] ?? null) === '1',
            'sid' => ($decoded['allow_sid'] ?? null) === '1',
        ];
        $blocked = $decoded['b'] ?? null;
        if ($blocked === '1' || $blocked === '0') {
            $consent['blocked'] = $blocked === '1';
        }
        // Outside these bounds the API refuses the whole object, so a strange time is left out.
        $time = $decoded['unix'] ?? null;
        if ((is_int($time) || is_float($time)) && $time >= 1_000_000_000_000 && $time <= 99_999_999_999_999) {
            $consent['updated_at'] = (int) $time;
        }
        return $consent;
    }

    /**
     * The click-id cookie as the API's `click_ids` object: parameter => [value, unix ms captured].
     * Older cookies hold a plain value (captured at 0) or a time in seconds. Entries the API
     * would refuse are left out.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function parseClickIds(string $value): array
    {
        $clickIds = [];
        foreach (self::decodeJson($value) ?? [] as $param => $entry) {
            $entry = is_string($entry) ? [$entry, 0] : $entry;
            if (
                count($clickIds) >= 12
                || preg_match('/^[A-Za-z0-9_.\[\]-]{1,64}$/D', (string) $param) !== 1
                || !is_array($entry)
                || !is_string($entry[0] ?? null)
                || $entry[0] === ''
                || mb_strlen($entry[0]) > 1024
            ) {
                continue;
            }
            $time = is_int($entry[1] ?? null) || is_float($entry[1] ?? null) ? (int) $entry[1] : 0;
            $time = max(0, $time);
            $clickIds[(string) $param] = [$entry[0], $time > 0 && $time < 100_000_000_000 ? $time * 1000 : $time];
        }
        return $clickIds;
    }

    /** @return list<array{0: string, 1: string}> name and raw value of every cookie in a header */
    private static function pairs(string $header): array
    {
        $pairs = [];
        foreach (explode(';', $header) as $pair) {
            $parts = explode('=', trim($pair), 2);
            if (count($parts) === 2 && $parts[0] !== '') {
                $pairs[] = [rtrim($parts[0]), $parts[1]];
            }
        }
        return $pairs;
    }

    /**
     * The script writes these cookies as URL-encoded JSON. PHP and most frameworks hand over the
     * decoded value, a raw header does not: both are read.
     *
     * @return array<array-key, mixed>|null
     */
    private static function decodeJson(string $value): ?array
    {
        foreach ([$value, rawurldecode($value)] as $candidate) {
            $decoded = json_decode($candidate, true);
            if (is_array($decoded) && !array_is_list($decoded)) {
                return $decoded;
            }
        }
        return null;
    }
}
