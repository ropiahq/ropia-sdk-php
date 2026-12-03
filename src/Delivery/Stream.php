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

    private EventParser $parser;

    /** When Ropia last said anything, as seconds since the epoch. */
    private float $spokeAt = 0.0;

    /** Whether the stream now open has delivered any bytes at all. */
    private bool $carried = false;

    /** @var list<ServerEvent> Frames parsed but not yet acted on, which outlive one pump. */
    private array $pending = [];

    public function __construct(
        private readonly Settings $settings,
        private readonly Http $http,
        private readonly StreamedRuleset $ruleset,
    ) {
        $this->parser = new EventParser();
    }

    /** The ruleset this stream has delivered, or what the store held before it opened. */
    public function held(): ?Snapshot
    {
        return $this->ruleset->held();
    }

    /**
     * Opens the stream, carrying on from the version already held where Ropia
     * allows it.
     *
     * @throws RopiaError If Ropia refuses, or answers with something that is
     * not a stream.
     */
    public function open(): void
    {
        $this->close();
        $this->carried = false;
        $this->parser = new EventParser();
        $headers = $this->settings->headers + ['Accept' => 'text/event-stream'];
        $from = $this->ruleset->lastEventId();
        if ($from !== null) {
            $headers['Last-Event-ID'] = $from;
        }

        $stream = $this->http->stream($this->settings->streamUrl, $headers, $this->settings->connectTimeoutMs);
        $this->open = $stream;
        if ($stream->status() === 0) {
            // No answer at all, so there is no status to report and nothing
            // for Rejection to read. "Ropia answered 0" would tell an operator
            // nothing about what to do next.
            $this->close();

            throw new RopiaError('NETWORK', 'Ropia could not be reached: it did not answer at ' . $this->settings->streamUrl . '.');
        }
        if ($stream->status() !== 200) {
            // With its headers: a refusal that says how long to wait is the
            // server asking for a delay, and dropping it here let the stream
            // path ignore a floor every other path honours.
            $retryAfter = $stream->header('retry-after');
            $failure = Rejection::of(new Reply(
                $stream->status(),
                (string) $stream->read(1.0),
                $retryAfter === null ? [] : ['retry-after' => $retryAfter],
            ));
            $this->close();

            throw $failure;
        }
        if (!str_starts_with($stream->header('content-type') ?? '', 'text/event-stream')) {
            $this->close();

            throw new RopiaError('PROTOCOL', 'Ropia did not answer with a stream.');
        }
        // Accepted by Ropia, so this connection knows which environment the
        // credential reads now.
        $this->ruleset->opened();
        $this->spokeAt = microtime(true);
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
        $stream = $this->open;
        if ($stream === null) {
            throw new RopiaError('STREAM_CLOSED', 'The stream is not open.');
        }
        $started = microtime(true);

        // Whatever the last read parsed but did not get through comes first.
        // Reading again before servicing it leaves a ruleset already received
        // sitting behind an empty read, and the client stays on the version
        // before it.
        $waiting = $this->drain();
        if ($waiting !== null) {
            $this->close();

            return $waiting;
        }
        if ($this->pending !== []) {
            return null;
        }

        // Anything already here comes first. A change sitting in the
        // transport is the rules this process is meant to be serving, and it
        // must not wait on two HTTP requests about the rules before it.
        $chunk = $stream->read(0.0);
        if ($chunk === null) {
            $this->close();

            throw new RopiaError('STREAM_CLOSED', 'The stream ended.');
        }
        if ($chunk === '') {
            // Nothing readable. Now a proof that is owed is worth the
            // caller's time, before the rest of it goes on a read that may
            // block for all of it: a genuinely quiet stream would otherwise
            // never reach one. Half at most, so a change arriving meanwhile
            // is still waited for.
            $spent = microtime(true) - $started;
            if ($seconds - $spent > 0) {
                $this->ruleset->proveIfDue(($seconds - $spent) / 2);
            }
            $chunk = $stream->read(max(0.0, $seconds - (microtime(true) - $started)));
        }
        if ($chunk === null) {
            $this->close();

            throw new RopiaError('STREAM_CLOSED', 'The stream ended.');
        }
        if ($chunk === '') {
            $again = $this->checkItIsAlive();
            if ($again !== null) {
                return $again;
            }
            // A read that brought nothing is the quietest this stream gets,
            // and the best moment to spend the caller's remaining time on a
            // proof that is owed.
            $this->ruleset->proveIfDue($seconds - (microtime(true) - $started));

            return null;
        }
        $this->spokeAt = microtime(true);
        $this->carried = true;
        foreach ($this->parser->push($chunk) as $event) {
            $this->pending[] = $event;
        }

        // Taken off the queue before it is acted on, and the queue outlives
        // this call. One chunk can carry several frames, and acting on one can
        // raise: a correction says RULESET_DIVERGED out loud. Walking the
        // frames in place would drop whatever came after it, and since the
        // stream stays open the next read brings new frames rather than the
        // ones abandoned, so a ruleset already received would be lost.
        $again = $this->drain();
        if ($again !== null) {
            $this->close();

            return $again;
        }

        // Nothing is waiting, so this is where work that reaches the network
        // belongs. Everything already read has been acted on, so a ruleset
        // sitting in the same read as the heartbeat that made a proof due is
        // in use before the proof asks about it, rather than behind it. What
        // is left of this call's own budget is what the proof may spend.
        $this->ruleset->proveIfDue($seconds - (microtime(true) - $started));

        return null;
    }

    /**
     * Acts on the frames already parsed, taking each off the queue before it
     * is acted on so one that raises is not met again.
     *
     * @return int|null How long before the stream should be opened again,
     * when a frame says it should be. Null while it may stay open.
     */
    private function drain(): ?int
    {
        while ($this->pending !== []) {
            $again = $this->ruleset->apply(array_shift($this->pending));
            if ($again !== null) {
                return $again;
            }
        }

        return null;
    }

    /** Whether the stream now open has delivered anything, as opposed to merely being accepted. */
    public function hasCarried(): bool
    {
        return $this->carried;
    }

    /** Ends the stream. The ruleset it delivered keeps answering evaluations. */
    public function close(): void
    {
        $this->open?->close();
        $this->open = null;
        // A parsed frame belongs to the connection that carried it. Carrying
        // the tail of a dead stream onto a fresh one applies rulesets in the
        // order they were sent on two different connections, which is not an
        // order at all.
        $this->pending = [];
    }

    /**
     * A stream that has said nothing for three heartbeats has stopped being a
     * stream, whatever the connection still claims.
     *
     * @throws RopiaError With code `STREAM_IDLE` once it has gone quiet.
     */
    private function checkItIsAlive(): ?int
    {
        if ((microtime(true) - $this->spokeAt) * 1000 < $this->settings->idleTimeoutMs) {
            return null;
        }
        $this->close();

        throw new RopiaError('STREAM_IDLE', 'The stream went silent.');
    }
}
