<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Which worker sharing a directory goes and refreshes the ruleset.
 *
 * One at a time, and not again until the quiet period written in the file has
 * passed. The lock is one the operating system releases on its own, so a
 * process killed mid-refresh does not leave every other one waiting for ever,
 * and the moment written in the file is what makes a Ropia that is down cost
 * one slow request rather than all of them.
 */
final class RefreshClaim
{
    /** @var resource|null The lock held while this process refreshes. */
    private $held = null;

    public function __construct(private readonly string $path)
    {
    }

    /** Whether this process is the one to refresh now. */
    public function take(int $quietSeconds): bool
    {
        $file = @fopen($this->path, 'c+');
        if ($file === false) {
            // Better to refresh twice than never.
            return true;
        }
        if (!flock($file, LOCK_EX | LOCK_NB)) {
            fclose($file);

            return false;
        }
        if (microtime(true) < (float) stream_get_contents($file)) {
            flock($file, LOCK_UN);
            fclose($file);

            return false;
        }
        $this->held = $file;
        $this->waitUntil(microtime(true) + $quietSeconds);

        return true;
    }

    /** Clears the quiet period and lets the next worker through. */
    public function succeeded(): void
    {
        $this->waitUntil(0.0);
        $this->release();
    }

    /** The moment written when the claim was taken stands, so the next attempt waits. */
    public function failed(): void
    {
        $this->release();
    }

    /** Writes the moment the next attempt may start into the claim file. */
    private function waitUntil(float $until): void
    {
        if ($this->held !== null) {
            ftruncate($this->held, 0);
            rewind($this->held);
            fwrite($this->held, (string) $until);
            fflush($this->held);
        }
    }

    private function release(): void
    {
        if ($this->held !== null) {
            flock($this->held, LOCK_UN);
            fclose($this->held);
            $this->held = null;
        }
    }
}
