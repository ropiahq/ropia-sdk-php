<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/**
 * How a value is read and compared. Every Ropia SDK must render and read
 * values the same way, or the same user would land on different sides of the
 * same rule in two languages.
 */
final class Value
{
    /** The Unicode White_Space set, which is what a list element is trimmed of. */
    private const EDGE_SPACE = '/^[\t\n\x{0B}\f\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+'
        . '|[\t\n\x{0B}\f\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+$/u';

    /**
     * Renders an attribute as the text a rule compares against.
     *
     * @param mixed $value One value from the context.
     * @return string|null Its text, or null when it is of a kind rules cannot
     * match: null, a list, an object, or a number that is not finite.
     */
    public static function text(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return Decimal::of((float) $value);
        }
        if (is_float($value)) {
            return is_finite($value) ? Decimal::of($value) : null;
        }

        return null;
    }

    /**
     * Lowercases A to Z and nothing else, so `MÜNCHEN` does not become
     * `münchen`. Unicode case rules differ between languages; this one cannot.
     *
     * PHP 8.2 made `strtolower` ASCII-only and locale-independent, which is
     * exactly this rule. On anything earlier it would follow the locale.
     */
    public static function lowerAscii(string $text): string
    {
        return strtolower($text);
    }

    /**
     * Folds text for the case-insensitive plan comparison. Beyond A to Z, only
     * the long s and the Kelvin sign fold to an ASCII letter.
     */
    public static function foldAscii(string $text): string
    {
        return strtr(strtolower($text), ['ſ' => 's', 'K' => 'k']);
    }

    /** Trims the Unicode White_Space set from both ends, which PHP's own `trim` does not. */
    public static function trimSpace(string $text): string
    {
        if ($text === '') {
            return $text;
        }
        $first = ord($text[0]);
        $last = ord($text[strlen($text) - 1]);
        if ($first > 0x20 && $first < 0x80 && $last > 0x20 && $last < 0x80) {
            return $text;
        }

        return (string) preg_replace(self::EDGE_SPACE, '', $text);
    }

    /**
     * Whether a value appears in a comma-separated rule value. Empty elements
     * are dropped, so an empty value is never listed.
     *
     * @param string $list The rule's value, with or without commas.
     * @param string $value The attribute, already rendered and folded.
     */
    public static function listed(string $list, string $value): bool
    {
        if ($value === '') {
            return false;
        }
        if (!str_contains($list, ',')) {
            return self::trimSpace($list) === $value;
        }
        foreach (explode(',', $list) as $item) {
            if (self::trimSpace($item) === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reads the one number form every SDK agrees on: an optional minus sign,
     * digits, and optionally a point followed by digits.
     *
     * @return float|null The number, or null when it is not written that way.
     * A value too large for a double is not a number either.
     */
    public static function number(string $text): ?float
    {
        if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $text) !== 1) {
            return null;
        }
        $number = (float) $text;

        return is_finite($number) ? $number : null;
    }

    /**
     * Reads a dotted version: an optional leading `v`, then groups of digits.
     * Anything from the first `-` or `+` on is ignored, so `2.4.0-beta` orders
     * as `2.4.0`.
     *
     * @return list<string>|null Its groups without leading zeros, ready for
     * {@see compareVersions}, or null when the text is not a version.
     */
    public static function version(string $text): ?array
    {
        if (preg_match('/^[vV]?([0-9]+(?:\.[0-9]+)*)(?:[-+][\s\S]*)?$/', $text, $found) !== 1) {
            return null;
        }
        $groups = [];
        foreach (explode('.', $found[1]) as $group) {
            $groups[] = ltrim($group, '0');
        }

        return $groups;
    }

    /**
     * Orders two versions read by {@see version}.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return int -1, 0 or 1. A missing group counts as zero, so 2.4 equals
     * 2.4.0, and groups are compared as digit strings so a number of any
     * length stays exact.
     */
    public static function compareVersions(array $a, array $b): int
    {
        $length = max(count($a), count($b));
        for ($i = 0; $i < $length; $i++) {
            $x = $a[$i] ?? '';
            $y = $b[$i] ?? '';
            if (strlen($x) !== strlen($y)) {
                return strlen($x) < strlen($y) ? -1 : 1;
            }
            if ($x !== $y) {
                return $x < $y ? -1 : 1;
            }
        }

        return 0;
    }
}
