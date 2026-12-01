<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/**
 * How a double is written as text. Every SDK agrees on these characters, so a
 * rule reading `at_least 1.5` cannot mean one thing in PHP and another in
 * JavaScript.
 */
final class Decimal
{
    /**
     * Writes a double in plain decimal with the fewest digits that round-trip,
     * switching to exponent form only from 1e21 up.
     *
     * Whole numbers are written without a point, and a number beyond 2^53 is
     * written as the double it actually is rather than as the integer that was
     * asked for.
     *
     * @param float $number Any finite double. Both zeros are written `0`.
     */
    public static function of(float $number): string
    {
        if ($number === 0.0) {
            return '0';
        }
        $text = (string) json_encode($number);
        $negative = $text[0] === '-';
        if ($negative) {
            $text = substr($text, 1);
        }
        $exponent = 0;
        $marker = strpos($text, 'e');
        if ($marker !== false) {
            $exponent = (int) substr($text, $marker + 1);
            $text = substr($text, 0, $marker);
        }
        $point = strpos($text, '.');
        if ($point !== false) {
            $exponent -= strlen($text) - $point - 1;
            $text = substr($text, 0, $point) . substr($text, $point + 1);
        }
        $digits = ltrim($text, '0');
        $shortest = rtrim($digits, '0');
        $exponent += strlen($digits) - strlen($shortest);
        $written = self::place($shortest, strlen($shortest) + $exponent);

        return $negative ? '-' . $written : $written;
    }

    /**
     * Puts the decimal point into a number's digits.
     *
     * @param string $digits The significant digits, with no leading or
     * trailing zero.
     * @param int $pointAt How many digits belong before the point. Zero or
     * less puts the number below one, and more than there are digits puts
     * zeros between them and the point.
     */
    private static function place(string $digits, int $pointAt): string
    {
        $length = strlen($digits);
        if ($pointAt > 21) {
            $mantissa = $length === 1 ? $digits : $digits[0] . '.' . substr($digits, 1);

            return $mantissa . 'e+' . ($pointAt - 1);
        }
        if ($pointAt >= $length) {
            return $digits . str_repeat('0', $pointAt - $length);
        }
        if ($pointAt > 0) {
            return substr($digits, 0, $pointAt) . '.' . substr($digits, $pointAt);
        }

        return '0.' . str_repeat('0', -$pointAt) . $digits;
    }
}
