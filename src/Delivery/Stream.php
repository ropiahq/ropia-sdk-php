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
            $failure = Rejection::of(new Reply($stream->status(), (string) $stream->read(1.0)));
            $this->close();

            throw $failure;
        }
        if (!str_starts_with($stream->header('content-type') ?? '', 'text/event-stream')) {
            $this->close();

            throw new RopiaError('PROTOCOL', 'Ropia did not answer with a stream.');
        }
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
        $chunk = $stream->read($seconds);
        if ($chunk === null) {
            $this->close();

            throw new RopiaError('STREAM_CLOSED', 'The stream ended.');
        }
        if ($chunk === '') {
            return $this->checkItIsAlive();
        }
        $this->spokeAt = microtime(true);
        foreach ($this->parser->push($chunk) as $event) {
            $again = $this->ruleset->apply($event);
            if ($again !== null) {
                $this->close();

                return $again;
            }
        }

        return null;
    }

    /** Ends the stream. The ruleset it delivered keeps answering evaluations. */
    public function close(): void
    {
        $this->open?->close();
        $this->open = null;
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
