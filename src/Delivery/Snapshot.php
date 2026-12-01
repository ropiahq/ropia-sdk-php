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
    ) {
    }

    /** The version this snapshot holds. */
    public function version(): int
    {
        return $this->document['version'];
    }
}
