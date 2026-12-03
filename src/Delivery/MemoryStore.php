<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Keeps the ruleset in this process and nowhere else. Right for a process that
 * lives — a worker, a command, `bin/ropia-sync` — and for tests. Wrong for
 * PHP-FPM, where every request would start with no ruleset and have to
 * download one before it could answer anything.
 */
final class MemoryStore implements Revised
{
    private ?Snapshot $held = null;

    /** Moves with every write, so a writer can say which one it read. */
    private int $revision = 0;

    private float $quietUntil = 0.0;

    private int $quietSeconds = 0;

    private ?Pool $pool = null;

    public function read(): ?Snapshot
    {
        return $this->held;
    }

    public function replace(Snapshot $snapshot, ?int $fromRevision): ?Snapshot
    {
        if (!$snapshot->supersedes($this->held) || $fromRevision !== ($this->held?->revision)) {
            return null;
        }
        $this->keep($snapshot);

        return $this->held;
    }

    /** Takes a ruleset, giving it the next revision. */
    private function keep(Snapshot $snapshot): void
    {
        $this->revision++;
        $this->held = new Snapshot($snapshot->document, $snapshot->confirmedAt, $snapshot->pointerUrl, $this->revision);
    }

    public function write(Snapshot $snapshot): void
    {
        // Without a revision to check against, a store only ever moves its
        // own environment forward: a delayed write from the environment a
        // credential has left looks exactly like a legitimate move.
        if (!$snapshot->supersedes($this->held)) {
            return;
        }
        if ($this->held !== null && $snapshot->environmentKey() !== $this->held->environmentKey()) {
            return;
        }
        $this->keep($snapshot);
    }

    public function confirmAt(?int $revision): void
    {
        if ($revision === $this->held?->revision) {
            $this->confirm();
        }
    }

    public function confirm(): void
    {
        if ($this->held !== null) {
            // The same revision: confirming says this ruleset is still the
            // newest, which changes nothing about it. Giving it a new
            // identity here would make the next write look as though it had
            // been worked out from a revision the store no longer has.
            $this->held = new Snapshot(
                $this->held->document,
                microtime(true),
                $this->held->pointerUrl,
                $this->held->revision,
            );
        }
    }

    /** There is no other process to take it, so only the wait after a failure can refuse. */
    public function claimRefresh(int $quietSeconds): bool
    {
        if (microtime(true) < $this->quietUntil) {
            return false;
        }
        $this->quietSeconds = $quietSeconds;

        return true;
    }

    public function refreshSucceeded(): void
    {
        $this->quietUntil = 0.0;
    }

    public function refreshFailed(): void
    {
        $this->quietUntil = microtime(true) + $this->quietSeconds;
    }

    /** This process is the whole pool, so its own proposal is what it reports. */
    public function pool(string $proposedHostId): Pool
    {
        return $this->pool ??= new Pool($proposedHostId, microtime(true));
    }
}
