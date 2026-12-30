<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Keeps the ruleset in this process and nowhere else. Right for a process that
 * lives — a worker, a command, `bin/ropia-sync` — and for tests. Wrong for
 * PHP-FPM, where every request would start with no ruleset and have to
 * download one before it could answer anything.
 */
final class MemoryStore implements Dated, Revised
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
        $said = $snapshot->environmentKey() === $this->held?->environmentKey() ? $this->held->checked() : null;
        $this->held = $snapshot->with(revision: $this->revision, checked: max($said, $snapshot->checked()));
    }

    public function write(Snapshot $snapshot): void
    {
        // Without a revision to check, a store only moves its own environment
        // forward: a delayed write from the one left behind looks legitimate.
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
        // Keep the revision, or the next write looks worked out from a lost one.
        $this->held = $this->held?->with(confirmedAt: microtime(true));
    }

    public function checked(Checked $word): void
    {
        if ($this->held !== null && $word->isAbout($this->held) && $word->isLaterThan($this->held->checked())) {
            $this->held = $this->held->with(checked: $word->at);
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
