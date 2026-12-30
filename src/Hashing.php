<?php

declare(strict_types=1);

namespace Metrion;

/**
 * Normalisation and per-channel hashing of customer data. The rules are in spec/hashing/README.md
 * and are the WordPress plugin's (includes/user_data.php), so one customer hashes the same on
 * every platform. A change here must keep spec/hashing/vectors.json passing.
 */
final class Hashing
{
    public const HASHED_KEYS = [
        'email',
        'email_google',
        'email_microsoft',
        'phone',
        'phone_digits',
        'first_name',
        'last_name',
        'first_name_google',
        'last_name_google',
        'street_address',
        'customer_id_sha256',
    ];

    /** What a `customer` may hold that is hashed (the country only completes a phone number). */
    public const RAW_KEYS = ['email', 'phone', 'first_name', 'last_name', 'street_address', 'country_code', 'customer_id'];

    /** What `user_data` carries unhashed. */
    public const PLAIN_KEYS = [
        'postal_code',
        'city',
        'state_code',
        'country_code',
        'customer_id',
        'order_count',
        'total_spent',
        'registered_at',
        'last_order_at',
    ];

    /** @var array<string, string>|null */
    private static ?array $callingCodes = null;

    /**
     * Normalises and hashes raw customer data. Fields that are missing or unusable are left out.
     *
     * @param array<string, mixed> $raw email, phone, first_name, last_name, street_address,
     *                                  country_code (completes a national phone number), customer_id
     * @return array<string, string> hashed field => 64 lowercase hex characters
     */
    public static function hashUserData(array $raw): array
    {
        $hashed = [];
        foreach (self::normalizeUserData($raw) as $key => $value) {
            $hash = self::sha256($value);
            if ($hash !== '') {
                $hashed[$key] = $hash;
            }
        }
        return $hashed;
    }

    /**
     * The API's `user_data` object for a customer: every hash, and the fields that are sent plain.
     * Nothing raw is in the result. A key that is not in RAW_KEYS or PLAIN_KEYS is left out,
     * because the SDK cannot know whether it is personal data.
     *
     * @param array<string, mixed> $customer raw values, as the shop has them
     * @param array<string, mixed> $userData a `user_data` object the caller built itself. Its
     *                                       hashes win, and a `raw` part is hashed here and removed
     * @return array<string, mixed>
     */
    public static function buildUserData(array $customer, array $userData = []): array
    {
        $given = static fn (string $key): array => is_array($userData[$key] ?? null) ? $userData[$key] : [];
        $source = $customer + $given('raw') + $userData;

        $result = [];
        foreach (self::PLAIN_KEYS as $key) {
            $value = $source[$key] ?? null;
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format(\DATE_ATOM);
            }
            $value = match (true) {
                !is_scalar($value) => null,
                $key === 'order_count' => is_numeric($value) && $value >= 0 ? (int) $value : null,
                $key === 'total_spent' => is_numeric($value) && $value >= 0 ? (float) $value : null,
                $key === 'country_code' => strtoupper(trim((string) $value)),
                default => trim((string) $value),
            };
            if ($value === null || $value === '' || ($key === 'country_code' && preg_match('/^[A-Z]{2}$/D', $value) !== 1)) {
                continue;
            }
            $result[$key] = $value;
        }

        $hashed = array_intersect_key($given('hashed'), array_flip(self::HASHED_KEYS)) + self::hashUserData($source);
        return ($hashed === [] ? [] : ['hashed' => $hashed]) + $result;
    }

    /**
     * What each hashed field is computed from. Public so the test vectors can check both steps.
     *
     * @param array<string, mixed> $raw
     * @return array<string, string>
     */
    public static function normalizeUserData(array $raw): array
    {
        $string = static fn (string $key): string => is_scalar($raw[$key] ?? null) ? (string) $raw[$key] : '';
        $email = $string('email');
        $phone = $string('phone');
        $country = $string('country_code');
        $firstName = $string('first_name');
        $lastName = $string('last_name');

        return [
            'email' => self::normalizeEmail($email),
            'email_google' => self::normalizeEmailGoogle($email),
            'email_microsoft' => self::normalizeEmailMicrosoft($email),
            'phone' => self::normalizePhoneE164($phone, $country),
            'phone_digits' => self::normalizePhoneDigits($phone, $country),
            'first_name' => self::normalizeName($firstName),
            'last_name' => self::normalizeName($lastName),
            'first_name_google' => self::normalizeNameGoogle($firstName),
            'last_name_google' => self::normalizeNameGoogle($lastName),
            'street_address' => self::normalizeText($string('street_address')),
            // The id as the string it is. The plugin makes it a whole number first, because a
            // WordPress id is one: for a numeric id both give the same hash.
            'customer_id_sha256' => trim($string('customer_id')),
        ];
    }

    /** SHA-256 as lowercase hex. An empty (or whitespace-only) value gives '', never a hash. */
    public static function sha256(string $value): string
    {
        $value = trim($value);
        return $value === '' ? '' : hash('sha256', $value);
    }

    /** Meta, TikTok, OpenAI and Klaviyo: cleaned and lowercased. */
    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim(self::sanitizeEmail($email)));
    }

    /** Google: for gmail.com and googlemail.com the dots and the +suffix are removed from the name. */
    public static function normalizeEmailGoogle(string $email): string
    {
        $email = self::normalizeEmail($email);
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
            $local = strstr(str_replace('.', '', $local) . '+', '+', true);
        }
        return $local . '@' . $domain;
    }

    /** Microsoft: the +tag and every dot before the @ are removed, on all domains. */
    public static function normalizeEmailMicrosoft(string $email): string
    {
        $email = self::normalizeEmail($email);
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }

        $local = strstr(substr($email, 0, $at) . '+', '+', true);
        return str_replace('.', '', $local) . '@' . substr($email, $at + 1);
    }

    /** Free text such as a street address: tags removed, lowercased, whitespace collapsed. */
    public static function normalizeText(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::lower(self::stripTags($value))));
    }

    /** Names for Meta and OpenAI: lowercased, no whitespace, no ASCII punctuation. Accents stay. */
    public static function normalizeName(string $name): string
    {
        $name = (string) preg_replace('/\s+/u', '', self::lower(self::stripTags($name)));
        return trim((string) preg_replace('/[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]/', '', $name));
    }

    /** Names for Google: lowercased and trimmed, inner spaces kept. */
    public static function normalizeNameGoogle(string $name): string
    {
        return self::normalizeText($name);
    }

    /**
     * Phone number in E.164 (+31612345678). The country (ISO 3166-1 alpha-2) completes a number
     * written in national format. A number that cannot be valid gives ''.
     */
    public static function normalizePhoneE164(string $phone, string $countryCode = ''): string
    {
        $phone = trim($phone);
        if ($phone === '') {
            return '';
        }

        $international = str_starts_with($phone, '+');
        if ($international) {
            // "+31 (0)6 12345678": the trunk zero in brackets is not dialled internationally.
            $phone = (string) preg_replace('/\(\s*0\s*\)/', '', $phone);
        }
        $digits = (string) preg_replace('/\D+/', '', $phone);
        if ($digits === '') {
            return '';
        }

        // "00" is the international prefix in most countries.
        if (!$international && str_starts_with($digits, '00')) {
            $international = true;
            $digits = substr($digits, 2);
        }

        if (!$international) {
            $country = strtoupper(trim($countryCode));
            $callingCode = self::callingCodes()[$country] ?? '';
            if ($callingCode !== '') {
                if (str_starts_with($digits, '0')) {
                    // National format: drop the trunk zero (Italy keeps it) and add the calling code.
                    $digits = $callingCode . ($country === 'IT' ? $digits : ltrim($digits, '0'));
                } elseif (
                    // A national number can start with its own calling code (312345678 in NL), so
                    // the length decides.
                    !str_starts_with($digits, $callingCode)
                    || strlen($digits) - strlen($callingCode) < 8
                ) {
                    $digits = $callingCode . $digits;
                }
            }
            // Without a known country the digits stay as they are: a wrong guess is worse than none.
        }

        // E.164 allows at most 15 digits. Under 7 is not a usable number.
        $length = strlen($digits);
        return $length < 7 || $length > 15 ? '' : '+' . $digits;
    }

    /** Meta and OpenAI hash the E.164 number without the "+". */
    public static function normalizePhoneDigits(string $phone, string $countryCode = ''): string
    {
        return ltrim(self::normalizePhoneE164($phone, $countryCode), '+');
    }

    /**
     * Country calling code per ISO 3166-1 alpha-2 country.
     *
     * @return array<string, string>
     */
    public static function callingCodes(): array
    {
        return self::$callingCodes ??= require __DIR__ . '/calling-codes.php';
    }

    // WordPress' sanitize_email(): drops characters that cannot be part of an address. An address
    // that is unusable gives ''.
    private static function sanitizeEmail(string $email): string
    {
        if (strlen($email) < 6 || strpos($email, '@', 1) === false) {
            return '';
        }

        [$local, $domain] = explode('@', $email, 2);
        $local = (string) preg_replace('/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~.-]/', '', $local);
        if ($local === '') {
            return '';
        }

        $domain = trim((string) preg_replace('/\.{2,}/', '', $domain), " \t\n\r\0\x0B.");
        if ($domain === '') {
            return '';
        }

        $labels = explode('.', $domain);
        if (count($labels) < 2) {
            return '';
        }
        $cleaned = [];
        foreach ($labels as $label) {
            $label = (string) preg_replace('/[^a-z0-9-]+/i', '', trim($label, " \t\n\r\0\x0B-"));
            if ($label !== '') {
                $cleaned[] = $label;
            }
        }
        return count($cleaned) < 2 ? '' : $local . '@' . implode('.', $cleaned);
    }

    // Lowercase by Unicode's rules. PHP before 8.3 does not know the Greek final sigma: there
    // "ΟΔΥΣΣΕΥΣ" ends in "σ", everywhere else (PHP 8.3, JavaScript, the ad platforms) in "ς".
    // One customer must hash the same on every PHP version, so older versions get the rule here:
    // a sigma after a letter and not before one is a final sigma.
    private static function lower(string $value): string
    {
        if (\PHP_VERSION_ID < 80300) {
            $ignorable = '[\p{Mn}\p{Me}\p{Cf}\p{Lm}\p{Sk}\'’.:·]*';
            $value = preg_replace('/([\p{Lu}\p{Ll}\p{Lt}]' . $ignorable . ')Σ(?!' . $ignorable . '[\p{Lu}\p{Ll}\p{Lt}])/u', '$1ς', $value) ?? $value;
        }
        return mb_strtolower($value, 'UTF-8');
    }

    // WordPress' wp_strip_all_tags(): script and style go with their content.
    private static function stripTags(string $value): string
    {
        return trim(strip_tags((string) preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $value)));
    }
}
