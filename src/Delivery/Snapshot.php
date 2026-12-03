<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** The ruleset a store holds, and what the next process needs to know about it. */
final class Snapshot
{
    public function __construct(
        /** @var array<string, mixed> The document, already read and verified. */
        public readonly array $document,
        /** When Ropia last confirmed this is the newest version, as seconds since the epoch. */
        public readonly float $confirmedAt,
        /**
         * Where published rulesets are listed, as `/v1/sdk/delivery` answered.
         * Null when Ropia publishes none and the document must come from Ropia
         * itself.
         */
        public readonly ?string $pointerUrl,
        /**
         * Which revision of the store this was read at, where the store keeps
         * them. Null for a snapshot built by this process rather than read.
         * A version is not enough on its own: a peer correcting a ruleset at
         * the version held leaves the version and the checksum it advertises
         * unchanged, and only a revision tells the two apart.
         */
        public readonly ?int $revision = null,
    ) {
    }

    /** The version this snapshot holds. */
    public function version(): int
    {
        return $this->document['version'];
    }

    /** Which environment's rules these are. */
    public function environmentKey(): string
    {
        return (string) ($this->document['environmentKey'] ?? '');
    }

    /**
     * Whether this snapshot may replace one already held.
     *
     * Another environment starts its own version history, so its versions are
     * not comparable and it always replaces. Within one environment a store
     * only ever moves forward: an equal version replaces, because that is how
     * a process puts right rules it built from a patch, but an older one
     * never does. Two processes write to the same store, and one correcting
     * its own copy must not undo a newer ruleset another has already fetched.
     */
    public function supersedes(?self $held): bool
    {
        return $held === null
            || $this->environmentKey() !== $held->environmentKey()
            || $this->version() >= $held->version();
    }

}
