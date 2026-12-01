<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/** The identifier a batch carries, so Ropia can tell one report from the same one sent twice. */
final class Ulid
{
    private const CROCKFORD = '0123456789abcdefghjkmnpqrstvwxyz';

    /**
     * A ULID: forty-eight bits of time, then eighty random bits.
     *
     * @param float $now Milliseconds since the epoch.
     */
    public static function at(float $now): string
    {
        $id = '';
        $time = (int) $now;
        for ($i = 0; $i < 10; $i++, $time = intdiv($time, 32)) {
            $id = self::CROCKFORD[$time % 32] . $id;
        }
        foreach (unpack('C*', random_bytes(16)) ?: [] as $byte) {
            $id .= self::CROCKFORD[$byte & 31];
        }

        return $id;
    }
}
