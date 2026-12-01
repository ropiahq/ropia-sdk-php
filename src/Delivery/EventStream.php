<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * One open stream of server-sent events.
 *
 * Reading never blocks for longer than it is asked to, so a process that holds
 * a stream can still do its own work between reads.
 */
interface EventStream
{
    /** The status Ropia answered with. Known as soon as the stream is open. */
    public function status(): int;

    /** One header of that answer, or null when it carried none of that name. */
    public function header(string $name): ?string;

    /**
     * Reads whatever has arrived.
     *
     * @param float $seconds How long to wait for the first byte. Zero returns
     * at once with whatever is already here.
     * @return string|null The bytes, an empty string when none arrived in
     * time, or null when the stream has ended.
     */
    public function read(float $seconds): ?string;

    /** Ends the stream. Safe to call more than once. */
    public function close(): void;
}
