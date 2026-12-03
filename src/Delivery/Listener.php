<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * Keeps a stream running: opens it, reopens it after a failure, and stops for
 * good when nothing but a new credential could help.
 *
 * It only ever waits for as long as it is asked to, so a process that has work
 * of its own can hold a stream between pieces of it.
 */
final class Listener
{
    private ?RopiaError $lastError = null;

    private bool $gaveUp = false;

    /** Failures in a row, which is what lengthens the wait before trying again. */
    private int $failures = 0;

    /** When the stream may be opened again, as seconds since the epoch. */
    private float $openAfter = 0.0;

    /** When the stream now open was opened, as seconds since the epoch. */
    private float $openedAt = 0.0;

    /**
     * How long a stream has to have carried before it counts as healthy.
     * Opening one is not enough: a stream that opens, says the ruleset is
     * current and closes would otherwise reset the wait every time, and a
     * fleet would hammer a server that is answering just well enough to look
     * alive.
     */
    private const HEALTHY_AFTER_SECONDS = 30.0;

    public function __construct(
        private readonly Settings $settings,
        private readonly Stream $stream,
    ) {
    }

    /**
     * Holds the stream for a while.
     *
     * @param float $seconds How long to give it. It comes back sooner only if
     * it has given up. Zero still takes one turn, so a process that calls this
     * between pieces of its own work takes in whatever has arrived rather than
     * doing nothing at all.
     */
    public function listen(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        do {
            if ($this->gaveUp) {
                return;
            }
            $this->turn(max(0.0, $until - microtime(true)));
        } while (microtime(true) < $until);
    }

    /** True once nothing but a new credential or a changed option could help. */
    public function gaveUp(): bool
    {
        return $this->gaveUp;
    }

    /** The last failure, or null when the last contact with Ropia succeeded. */
    public function lastError(): ?RopiaError
    {
        return $this->lastError;
    }

    /** The ruleset the stream has delivered, or what the store held before it opened. */
    public function held(): ?Snapshot
    {
        return $this->stream->held();
    }

    /** Whether Ropia is answering right now. */
    public function connected(): bool
    {
        return $this->stream->isOpen() && $this->lastError === null;
    }

    public function close(): void
    {
        $this->stream->close();
    }

    /**
     * One turn: open the stream if it is time to, otherwise read from it.
     *
     * @param float $seconds How long this turn may take.
     */
    private function turn(float $seconds): void
    {
        try {
            if (!$this->stream->isOpen()) {
                $wait = $this->openAfter - microtime(true);
                if ($wait > 0) {
                    usleep((int) (min($wait, $seconds) * 1_000_000));

                    return;
                }
                $this->stream->open();
                $this->openedAt = microtime(true);
                $this->lastError = null;

                return;
            }
            $again = $this->stream->pump($seconds);
            $this->lastError = null;
            // Sustained, and carrying. A connection Ropia accepted and then
            // said nothing down is not a working stream however long it stays
            // open: without the second half of this, thirty seconds of silence
            // clears the backoff before the idle timeout has even noticed.
            if ($this->stream->hasCarried() && microtime(true) - $this->openedAt >= self::HEALTHY_AFTER_SECONDS) {
                $this->failures = 0;
            }
            if ($again !== null) {
                // What Ropia asks for is a floor, never an instruction for
                // every process it told to come back at the same moment.
                $this->openAfter = microtime(true)
                    + ($again + random_int(0, $this->settings->retryBaseMs)) / 1000;
            }
        } catch (RopiaError $failure) {
            $this->failed($failure);
        }
    }

    /**
     * Records a failure and decides when to try again.
     *
     * The wait is a random time between zero and a ceiling that doubles with
     * every failure, so a fleet that lost the same server does not all come
     * back at the same moment. A delay Ropia itself asked for is a floor
     * under that rather than a replacement for it.
     */
    private function failed(RopiaError $failure): void
    {
        $this->lastError = $failure;
        if ($failure->fatal) {
            $this->gaveUp = true;

            return;
        }
        $ceiling = min($this->settings->retryMaxMs, $this->settings->retryBaseMs * 2 ** min($this->failures, 20));
        $this->failures++;
        // A delay Ropia asked for is a floor with a spread after it, not an
        // instruction to return at the same instant as everybody else, and
        // never a shortening of the wait it would otherwise have taken.
        $local = random_int(0, (int) $ceiling);
        // A floor, under the wait this process would have taken anyway. Using
        // the server's number instead of the larger of the two would let a
        // short Retry-After shorten a backoff that has been growing for a
        // reason, which is the opposite of what a floor is for.
        $wait = $failure->retryAfterMs === null
            ? $local
            : max($failure->retryAfterMs + random_int(0, $this->settings->retryBaseMs), $local);
        $this->openAfter = microtime(true) + $wait / 1000;
    }
}
