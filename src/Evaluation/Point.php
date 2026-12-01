<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/**
 * The consistent hash a rollout and an experiment both split by. Every SDK
 * must reproduce it exactly, or the same user would fall on different sides of
 * the same line in two languages.
 */
final class Point
{
    /** How many slots a percentage is divided into. */
    public const SPACE = 10000;

    /**
     * The point a context sits on, from the first eight bytes of
     * SHA-256("namespace:flagKey:salt:unit") read as an unsigned big-endian
     * integer, modulo 10000.
     *
     * @param string $namespace `rollout` or `experiment`, so one flag's two
     * mechanisms place the same user independently.
     * @param string $flagKey The flag being decided.
     * @param string $salt The flag's salt, which moves every user at once when
     * an operator wants a fresh draw.
     * @param string $unit The id this flag splits by, as text.
     * @return int Between 0 and 9999.
     */
    public static function of(string $namespace, string $flagKey, string $salt, string $unit): int
    {
        $digest = hash('sha256', "$namespace:$flagKey:$salt:$unit", true);
        /** @var array{1: int, 2: int} $halves */
        $halves = unpack('N2', substr($digest, 0, 8));

        // 7296 is 2^32 mod 10000. Reducing each half first keeps the
        // multiplication inside 32 bits, so this is exact on a 32-bit build too.
        return (($halves[1] % self::SPACE) * 7296 + ($halves[2] % self::SPACE)) % self::SPACE;
    }

    /**
     * The point a context must fall below to be inside a share. The slots are
     * split evenly, so one percent is a hundredth of them: 30% of 10000 is 3000.
     */
    public static function lineFor(int $percentage): int
    {
        return $percentage * (self::SPACE / 100);
    }
}
