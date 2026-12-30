<?php

declare(strict_types=1);

namespace Metrion;

/**
 * The identity token links a server-side order to the visitor who placed it. It is a short
 * reference (user id and session id), not data: Metrion keeps what belongs to those ids. It fits
 * in a payment provider's metadata value.
 */
final class Identity
{
    public const VERSION = 'm1';

    private const ID = '/^[A-Za-z0-9_-]{1,128}$/D';

    /**
     * `m1.<user id>.<session id>`. Either id may be empty, not both. Cookie values are accepted:
     * only the id part is used. Null when there is no usable id.
     */
    public static function token(?string $userId, ?string $sessionId): ?string
    {
        $userId = Cookies::baseId($userId ?? '');
        $sessionId = Cookies::baseId($sessionId ?? '');
        if ($userId === '' && $sessionId === '') {
            return null;
        }
        if (($userId !== '' && !self::isId($userId)) || ($sessionId !== '' && !self::isId($sessionId))) {
            return null;
        }
        return self::VERSION . '.' . $userId . '.' . $sessionId;
    }

    /**
     * The token for a request's cookies, without telling Metrion anything. `Metrion::identity()`
     * does the same and also stores the visitor's click ids and consent with the token.
     *
     * @param array<string, mixed>  $cookies name => value, as in `$_COOKIE`
     * @param array<string, string> $names   the installation's cookie names, when they were renamed
     */
    public static function fromCookies(array $cookies, array $names = []): ?string
    {
        $names = Cookies::names($names);
        // The HttpOnly cookie wins when it holds a valid id: a script cannot have changed it.
        $user = self::cookie($cookies, $names['user']);
        if (!self::isId(Cookies::baseId($user))) {
            $user = self::cookie($cookies, $names['user_js']);
        }
        return self::token($user, self::cookie($cookies, $names['session']));
    }

    /**
     * What the cookies say about the visitor, as the body of `POST /v1/identity`. Null when there
     * is nothing to store: no token, or no consent cookie (without consent Metrion keeps nothing).
     *
     * @param array<string, mixed>  $cookies
     * @param array<string, string> $names
     * @return array<string, mixed>|null
     */
    public static function snapshot(array $cookies, array $names = []): ?array
    {
        $names = Cookies::names($names);
        $token = self::fromCookies($cookies, $names);
        $consent = Cookies::parseConsent(self::cookie($cookies, $names['consent']));
        if ($token === null || $consent === null) {
            return null;
        }

        // The script counts sessions in its own copy of the user cookie: `<id>--<number>`. The
        // HttpOnly cookie has the number third: `<id>--<expiry>--<number>`.
        $start = Cookies::numberPart(self::cookie($cookies, $names['session']), 2);
        $session = array_filter([
            'number' => Cookies::numberPart(self::cookie($cookies, $names['user_js']), 1)
                ?: Cookies::numberPart(self::cookie($cookies, $names['user']), 2),
            // Outside these bounds the API refuses the snapshot.
            'start_time' => $start >= 1_000_000_000 && $start <= 99_999_999_999 ? $start : 0,
        ]);

        $adCookies = [];
        foreach (Cookies::AD_COOKIES as $field => $name) {
            $value = self::cookie($cookies, $name);
            if ($value !== '' && strlen($value) <= (in_array($field, ['fbp', 'ttp', 'uetvid'], true) ? 256 : 512)) {
                $adCookies[$field] = $value;
            }
        }

        return array_filter([
            'identity' => $token,
            'consent' => $consent,
            'session' => $session,
            'click_ids' => Cookies::parseClickIds(self::cookie($cookies, $names['click_ids'])),
            'ad_cookies' => $adCookies,
        ]);
    }

    private static function isId(string $id): bool
    {
        return preg_match(self::ID, $id) === 1;
    }

    /** @param array<string, mixed> $cookies */
    private static function cookie(array $cookies, string $name): string
    {
        return is_string($cookies[$name] ?? null) ? $cookies[$name] : '';
    }
}
