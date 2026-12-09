<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Whether a stream that is still connected is still a stream.
 *
 * Ropia writes a heartbeat every fifteen seconds. A connection that has said
 * nothing for three of them has stopped delivering changes, whatever the
 * socket claims, and waiting on it longer is waiting on nothing.
 */
final class StreamLiveness
{
    /** When Ropia last said anything, as seconds since the epoch. */
    private float $spokeAt = 0.0;

    public function __construct(private readonly int $quietestMs)
    {
    }

    /** Notes that Ropia said something just now. */
    public function heard(): void
    {
        $this->spokeAt = microtime(true);
    }

    /** Whether it has been quiet longer than a live stream ever is. */
    public function hasGoneQuiet(): bool
    {
        return (microtime(true) - $this->spokeAt) * 1000 >= $this->quietestMs;
    }
}
