<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/** The stretch of time a report covers, written the way Ropia reads times. */
final class Window
{
    /** Ropia takes a report covering at most ten minutes. */
    public const LONGEST_MS = 10 * 60_000;

    /**
     * Writes a moment the way Ropia reads it.
     *
     * @param float $milliseconds Milliseconds since the epoch.
     */
    public static function at(float $milliseconds): string
    {
        return gmdate('Y-m-d\TH:i:s', (int) ($milliseconds / 1000))
            . '.' . str_pad((string) ((int) $milliseconds % 1000), 3, '0', STR_PAD_LEFT) . 'Z';
    }

    /**
     * When a report's window started.
     *
     * @param float $since When counting began, in milliseconds since the epoch.
     * @param float $now Milliseconds since the epoch.
     * @return float The later of the two, because Ropia refuses a window
     * longer than ten minutes and a process can sit idle for far longer.
     */
    public static function startedAt(float $since, float $now): float
    {
        return max($since, $now - self::LONGEST_MS);
    }

    /**
     * When a report's window ended.
     *
     * @return float Now, or a moment after it started, because Ropia refuses a
     * window of no length at all.
     */
    public static function endedAt(float $since, float $now): float
    {
        return max($now, $since + 1);
    }
}
