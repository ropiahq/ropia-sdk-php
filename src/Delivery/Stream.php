<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * One stream held open.
 *
 * A kill switch or maintenance mode reaches a process through this at once,
 * rather than with the next poll. Reading hands the process back as soon as
 * there is nothing to read, so whatever holds the stream can do its own work
 * in between.
 */
final class Stream
{
    private ?EventStream $open = null;

    private readonly StreamFrames $frames;

    private readonly StreamLiveness $alive;

    private readonly StreamOpening $opening;

    public function __construct(
        Settings $settings,
        Http $http,
        private readonly StreamedRuleset $ruleset,
    ) {
        $this->alive = new StreamLiveness($settings->idleTimeoutMs);
        $this->opening = new StreamOpening($settings, $http);
        $this->frames = new StreamFrames();
    }

    /** The ruleset this stream has delivered, or what the store held before it opened. */
    public function held(): ?Snapshot
    {
        return $this->ruleset->held();
    }

    /**
     * Opens a stream and starts reading from it.
     *
     * @throws RopiaError If Ropia refuses, or answers with something that is
     * not a stream.
     */
    public function open(): void
    {
        $this->close();
        $this->frames->startAgain();
        $this->open = $this->opening->accepted($this->ruleset->lastEventId());
        // Accepted by Ropia, so this connection knows which environment the
        // credential reads now.
        $this->ruleset->opened();
        $this->alive->heard();
    }

    /** Whether the stream is open and worth reading from. */
    public function isOpen(): bool
    {
        return $this->open !== null;
    }

    /**
     * Reads whatever has arrived and acts on it.
     *
     * @param float $seconds How long to wait for Ropia to say something. Zero
     * comes back at once with whatever is already here.
     * @return int|null How long to wait before opening the stream again, when
     * it ended on terms Ropia set. Null while it is still open.
     * @throws RopiaError If the stream fails, goes silent, or the credential
     * is no longer valid.
     */
    public function pump(float $seconds): ?int
    {
        if ($this->open === null) {
            throw new RopiaError('STREAM_CLOSED', 'The stream is not open.');
        }
        $started = microtime(true);

        // What the last read parsed but did not get through comes first, or a
        // ruleset already received sits behind an empty read.
        $waiting = $this->frames->drain($this->ruleset);
        if ($waiting !== null) {
            $this->close();

            return $waiting;
        }
        if ($this->frames->anyWaiting()) {
            return null;
        }

        // Anything already here comes first: a change sitting in the transport
        // must not wait on two requests about the rules before it.
        $chunk = $this->readFor(0.0);
        if ($chunk === '') {
            // Nothing readable, so a proof is worth the caller's time now.
            // Half at most, so a change arriving meanwhile is still waited for.
            $spent = microtime(true) - $started;
            if ($seconds - $spent > 0) {
                $this->ruleset->proveIfDue(($seconds - $spent) / 2);
            }
            $chunk = $this->readFor(max(0.0, $seconds - (microtime(true) - $started)));
        }
        if ($chunk === '') {
            if ($this->alive->hasGoneQuiet()) {
                $this->close();

                throw new RopiaError('STREAM_IDLE', 'The stream went silent.');
            }
            // A read that brought nothing is the quietest this stream gets,
            // and the best moment to spend what is left on a proof.
            $this->ruleset->proveIfDue($seconds - (microtime(true) - $started));

            return null;
        }
        $this->alive->heard();
        $this->frames->take($chunk);

        $again = $this->frames->drain($this->ruleset);
        if ($again !== null) {
            $this->close();

            return $again;
        }

        // A change already in the transport comes before two requests asking
        // about the rules it changes.
        if ($this->takeWhatIsHere()) {
            return null;
        }
        $this->ruleset->proveIfDue($seconds - (microtime(true) - $started));

        return null;
    }

    /**
     * Reads what Ropia has sent, ending the stream when it has ended.
     *
     * @throws RopiaError If the stream ended.
     */
    private function readFor(float $seconds): string
    {
        $chunk = $this->open?->read($seconds);
        if ($chunk === null) {
            $this->close();

            throw new RopiaError('STREAM_CLOSED', 'The stream ended.');
        }

        return $chunk;
    }

    /**
     * Takes whatever the transport already holds, without waiting for more.
     *
     * @return bool Whether something came of it: a change to act on, or a
     * stream that has ended. Either way this is no moment for a proof. An
     * ending is left for the next read to meet and report, so a frame acted
     * on in this pump is not followed by a failure in the same call.
     */
    private function takeWhatIsHere(): bool
    {
        $chunk = $this->open?->read(0.0);
        if ($chunk === null) {
            return true;
        }
        if ($chunk === '') {
            return false;
        }
        $this->alive->heard();
        $this->frames->take($chunk);

        return true;
    }

    /** Whether the stream now open has delivered anything, as opposed to merely being accepted. */
    public function hasCarried(): bool
    {
        return $this->frames->hasCarried();
    }

    /** Ends the stream. The ruleset it delivered keeps answering evaluations. */
    public function close(): void
    {
        $this->open?->close();
        $this->open = null;
        // A parsed frame belongs to the connection that carried it.
        $this->frames->forget();
    }
}
