<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Turns the spellings different systems use for the same value into one stored form.
 */
final class Normalizer
{
    private const int MAX_EMAIL_LENGTH = 254;

    /** Control characters, soft hyphen, zero-width space, word joiners, byte order and direction marks. */
    private const string INVISIBLE = '/[\x{00}-\x{1F}\x{7F}-\x{9F}\x{AD}\x{61C}\x{200B}\x{200E}\x{200F}'
        . '\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]+/u';

    private const array ZERO_WIDTH_JOINERS = ["\u{200C}", "\u{200D}"];

    /**
     * Drops invisible characters, collapses white space and composes accents (NFC). The zero-width
     * joiner and non-joiner stay, because some scripts need them to write a name correctly; see key().
     */
    public function text(string $value): string
    {
        if (preg_match('/[^\x21-\x7E]/', $value) !== 1) {
            return $value;
        }

        // White space first: tab and newline are control characters, but they separate words.
        $value = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $value);
        $value = (string) preg_replace(self::INVISIBLE, '', $value);
        $value = trim((string) preg_replace('/ {2,}/', ' ', $value), ' ');

        // Last, because an invisible character may stand between a letter and its accent.
        return (string) \Normalizer::normalize($value, \Normalizer::FORM_C);
    }

    /**
     * For values that are compared or parsed: two that look the same must be the same.
     */
    public function key(string $value): string
    {
        return $this->text(str_replace(self::ZERO_WIDTH_JOINERS, '', $value));
    }

    /**
     * Lower case, with an international domain in its ASCII form. The result is not necessarily
     * a valid address; see isEmail().
     */
    public function email(string $value): string
    {
        $email = mb_strtolower($this->key($value));
        if (str_starts_with($email, 'mailto:')) {
            $email = ltrim(substr($email, 7));
        }

        $parts = explode('@', $email);
        if (count($parts) !== 2 || $parts[1] === '') {
            return $email;
        }

        $domain = idn_to_ascii($parts[1], IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return $domain === false ? $email : $parts[0] . '@' . $domain;
    }

    /**
     * @param string $email as returned by email()
     */
    public function isEmail(string $email): bool
    {
        $at = strpos($email, '@');

        return $at !== false
            && str_contains(substr($email, $at), '.')
            && mb_strlen($email) <= self::MAX_EMAIL_LENGTH
            && filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }

    /**
     * Fixes names typed in a single case ("O'BRIEN", "mary-jane", "j.r."). Mixed case is kept, because it
     * was typed on purpose ("McDonald", "van der Berg").
     */
    public function name(string $value): string
    {
        $name = $this->text($value);
        $lower = mb_strtolower($name);
        $upper = mb_strtoupper($name);
        if ($lower === $upper || ($name !== $lower && $name !== $upper)) {
            return $name;
        }

        return (string) preg_replace_callback(
            "/(^|[\\s\\-'’.(\"])(\\p{L})/u",
            static fn (array $match): string => $match[1] . mb_convert_case($match[2], MB_CASE_TITLE),
            $lower,
        );
    }

    public function courseCode(string $value): string
    {
        return mb_strtoupper($this->key($value));
    }

    /**
     * For values from a fixed list, such as role and status.
     */
    public function keyword(string $value): string
    {
        return mb_strtolower($this->key($value));
    }
}
