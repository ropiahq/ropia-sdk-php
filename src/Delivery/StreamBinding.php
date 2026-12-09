<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Which environment a stream is serving, and when that may change.
 *
 * A credential can be moved to another environment, whose versions start
 * again from one. A checksum says what a ruleset contains and never which
 * environment reads it, so nothing but a connection Ropia has just accepted
 * may settle this: a frame arriving late on an older connection says nothing
 * about what the credential reads now.
 */
final class StreamBinding
{
    /**
     * Whether this credential has moved to another environment and has yet to
     * acquire a ruleset for it. Until it does, what the store holds belongs
     * to the environment it has left, and nothing of it may be used: that
     * snapshot's pointer names where the old environment publishes, and
     * asking there confirms the very ruleset this process is leaving behind.
     */
    private bool $moved = false;

    /**
     * Which environment this stream has actually served, once it has served
     * one. A ruleset for any other belongs to a binding this stream is not
     * part of, whatever its checksum says.
     */
    private ?string $serving = null;

    /** Which connection this is. Ropia authenticates each one. */
    private int $connection = 0;

    /**
     * The connection that last settled what this process is serving. A
     * connection Ropia has just accepted may settle it; once it has, its
     * later frames may not change it again.
     */
    private int $settledOn = -1;

    /** Opens the record of a new connection. */
    public function opened(): void
    {
        $this->connection++;
        // Nothing settled yet on this one.
        $this->settledOn = -1;
    }

    /** Whether this credential has moved and has yet to acquire a ruleset. */
    public function hasMoved(): bool
    {
        return $this->moved;
    }

    /** Records that Ropia said this credential now reads another environment. */
    public function movedAway(): void
    {
        $this->moved = true;
        $this->serving = null;
    }

    /** Records which environment this process is serving, and from where. */
    public function settleOn(string $environmentKey): void
    {
        $this->serving = $environmentKey !== '' ? $environmentKey : null;
        $this->settledOn = $this->connection;
    }

    /** Records that something for the environment moved to is now in use. */
    public function arrived(): void
    {
        $this->moved = false;
    }

    /**
     * Whether this process may record a different environment than the one it
     * has been serving.
     *
     * Either it was told its credential moved, or this connection is newer
     * than the one that recorded the binding, which Ropia accepted knowing
     * which environment the credential reads.
     */
    public function mayChange(): bool
    {
        return $this->moved || $this->serving === null || $this->settledOn !== $this->connection;
    }

    /**
     * Whether a ruleset belongs to a binding this stream is not part of.
     *
     * @param array<string, mixed> $document
     */
    public function refuses(array $document): bool
    {
        if ($this->mayChange() || $this->serving === null) {
            return false;
        }
        $incoming = (string) ($document['environmentKey'] ?? '');

        return $incoming !== '' && $incoming !== $this->serving;
    }

    /**
     * Whether a ruleset belongs to a different environment from the one held.
     *
     * A credential that is moved reads another environment, whose versions
     * start again from one. Comparing those numbers with the ones held would
     * discard the new environment's first ruleset as older and leave this
     * process serving the environment it no longer belongs to.
     *
     * @param array<string, mixed> $document
     */
    public static function isAnotherEnvironment(array $document, Snapshot $held): bool
    {
        $incoming = (string) ($document['environmentKey'] ?? '');

        return $incoming !== '' && $incoming !== $held->environmentKey();
    }
}
