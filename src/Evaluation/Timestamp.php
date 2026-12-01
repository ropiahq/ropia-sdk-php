<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use DateTimeImmutable;
use DateTimeZone;

/** Reads the timestamps Ropia writes: UTC, to the millisecond, as in `2026-11-04T10:30:00.000Z`. */
final class Timestamp
{
    /**
     * Reads one as a number of milliseconds since the epoch.
     *
     * @param string|null $written The timestamp, or null when there is none.
     * @return float `INF` when there is none, so a comparison against it is
     * always below. `-INF` when it cannot be read, so a timer nobody can read
     * counts as passed: maintenance mode fails open rather than refusing
     * requests for ever.
     */
    public static function milliseconds(?string $written): float
    {
        if ($written === null) {
            return INF;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $written) !== 1) {
            return -INF;
        }
        $at = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.v\Z', $written, new DateTimeZone('UTC'));
        // createFromFormat rolls a 13th month over into January rather than
        // refusing it, so the only way to reject one is to write it back.
        if ($at === false || $at->format('Y-m-d\TH:i:s.v\Z') !== $written) {
            return -INF;
        }

        return (float) $at->format('U') * 1000 + (float) $at->format('v');
    }
}
