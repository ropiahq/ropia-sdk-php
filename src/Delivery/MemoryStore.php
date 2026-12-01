<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Keeps the ruleset in this process and nowhere else. Right for a process that
 * lives — a worker, a command, `bin/ropia-sync` — and for tests. Wrong for
 * PHP-FPM, where every request would start with no ruleset and have to
 * download one before it could answer anything.
 */
final class MemoryStore implements Store
{
    private ?Snapshot $held = null;

    private float $quietUntil = 0.0;

    private int $quietSeconds = 0;

    private ?Pool $pool = null;

    public function read(): ?Snapshot
    {
        return $this->held;
    }

    public function write(Snapshot $snapshot): void
    {
        $this->held = $snapshot;
    }

    public function confirm(): void
    {
        if ($this->held !== null) {
            $this->held = new Snapshot($this->held->document, microtime(true), $this->held->pointerUrl);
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
