<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * The frames one open stream has carried, between arriving and being acted on.
 *
 * They outlive a single read: acting on a frame can raise, and the frames
 * behind it must be met again rather than lost. They do not outlive the
 * connection, because the tail of a dead stream has no order against a fresh
 * one's frames.
 */
final class StreamFrames
{
    private EventParser $parser;

    /** @var list<ServerEvent> Parsed but not yet acted on. */
    private array $waiting = [];

    /** Whether the stream now open has delivered any bytes at all. */
    private bool $carried = false;

    public function __construct()
    {
        $this->parser = new EventParser();
    }

    /** Starts again for a new connection, keeping nothing the last one left. */
    public function startAgain(): void
    {
        $this->parser = new EventParser();
        $this->waiting = [];
        $this->carried = false;
    }

    /** Forgets what is waiting, without saying a new connection has begun. */
    public function forget(): void
    {
        $this->waiting = [];
    }

    /** Parses what arrived into frames waiting to be acted on. */
    public function take(string $chunk): void
    {
        $this->carried = true;
        foreach ($this->parser->push($chunk) as $event) {
            $this->waiting[] = $event;
        }
    }

    /** Whether any frame is still waiting to be acted on. */
    public function anyWaiting(): bool
    {
        return $this->waiting !== [];
    }

    /** Whether this connection has delivered anything, as opposed to merely being accepted. */
    public function hasCarried(): bool
    {
        return $this->carried;
    }

    /**
     * Acts on the frames parsed so far, taking each off the queue before it is
     * acted on so one that raises is not met again.
     *
     * @return int|null How long before the stream should be opened again, when
     * a frame says it should be. Null while it may stay open.
     */
    public function drain(StreamedRuleset $ruleset): ?int
    {
        while ($this->waiting !== []) {
            $again = $ruleset->apply(array_shift($this->waiting));
            if ($again !== null) {
                return $again;
            }
        }

        return null;
    }
}
