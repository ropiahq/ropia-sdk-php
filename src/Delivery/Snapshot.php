<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** The ruleset a store holds, and what the next process needs to know about it. */
final class Snapshot
{
    public function __construct(
        /** @var array<string, mixed> The document, already read and verified. */
        public readonly array $document,
        /** Epoch seconds. It only decides when to ask again. */
        public readonly float $confirmedAt,
        /** Unused. Kept so a store written for an earlier version still works. */
        public readonly ?string $pointerUrl = null,
        /** Needed with the version: a peer's correction keeps the same version. */
        public readonly ?int $revision = null,
        /** Epoch seconds when Ropia last said this is the newest, or null. */
        public readonly ?float $checked = null,
    ) {
    }

    /** The version this snapshot holds. */
    public function version(): int
    {
        return $this->document['version'];
    }

    public function with(?float $confirmedAt = null, ?int $revision = null, ?float $checked = null): self
    {
        return new self(
            $this->document,
            $confirmedAt ?? $this->confirmedAt,
            $this->pointerUrl,
            $revision ?? $this->revision,
            $checked ?? $this->checked(),
        );
    }

    /** Null if never, or on a snapshot stored by an earlier version. */
    public function checked(): ?float
    {
        return $this->checked ?? null;
    }

    /** Null if never, or if the clock has since been set back. */
    public function ageMs(): ?int
    {
        $checked = $this->checked();
        if ($checked === null) {
            return null;
        }
        $age = (int) ceil((microtime(true) - $checked) * 1000);

        // A second of grace: another process may have read the clock.
        return $age < -1000 ? null : max(0, $age);
    }

    /** ISO 8601 UTC, or null where the age is not known. */
    public function checkedAt(): ?string
    {
        return $this->ageMs() === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $this->checked());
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
