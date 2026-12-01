<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use RuntimeException;

/**
 * Keeps the ruleset in a file, which every PHP deployment can do. One file
 * holds the ruleset and a second one carries the refresh claim.
 */
final class FileStore implements Store
{
    private readonly string $path;

    /** @var resource|null The open claim file, while this process holds it. */
    private $claim = null;

    /**
     * @param string $directory Where to keep it. It is created if it is not
     * there, readable only by the user running PHP, because the ruleset says
     * what every customer of this workspace may use.
     * @param string $name Distinguishes one credential's ruleset from
     * another's in the same directory.
     * @throws RuntimeException If the directory cannot be made or written to,
     * which would otherwise look like a ruleset that never arrives.
     */
    public function __construct(string $directory, string $name)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Ropia cannot create the directory it keeps the ruleset in: $directory");
        }
        if (!is_writable($directory)) {
            throw new RuntimeException("Ropia cannot write to the directory it keeps the ruleset in: $directory");
        }
        $this->path = $directory . '/' . $name;
    }

    public function read(): ?Snapshot
    {
        $held = @file_get_contents($this->path . '.ruleset');
        if ($held === false || $held === '') {
            return null;
        }
        // No classes: this file is only ever written by the SDK, and reading
        // one that is not would otherwise be a way to build objects.
        $parts = @unserialize($held, ['allowed_classes' => false]);
        if (!is_array($parts) || !is_array($parts['document'] ?? null)) {
            return null;
        }

        // When it was last confirmed is the file's own modified time, so a
        // process holding a stream can say "still current" by touching it
        // rather than by writing the whole document again.
        return new Snapshot($parts['document'], (float) @filemtime($this->path . '.ruleset'), $parts['pointerUrl']);
    }

    /**
     * Writes to a file of its own and renames it over the last one, because a
     * rename is atomic and a half-written ruleset must never be read.
     */
    public function write(Snapshot $snapshot): void
    {
        $written = (string) serialize([
            'document' => $snapshot->document,
            'pointerUrl' => $snapshot->pointerUrl,
        ]);
        $incoming = $this->path . '.ruleset.' . getmypid();
        if (@file_put_contents($incoming, $written, LOCK_EX) === strlen($written)) {
            @chmod($incoming, 0600);
            @rename($incoming, $this->path . '.ruleset');

            return;
        }
        @unlink($incoming);
    }

    public function confirm(): void
    {
        @touch($this->path . '.ruleset');
    }

    /**
     * Takes the claim with a lock the operating system releases on its own, so
     * a process killed mid-refresh does not leave every other one waiting for
     * ever. The file itself carries the moment the next attempt may start,
     * which is what makes a Ropia that is down cost one slow request rather
     * than all of them.
     */
    public function claimRefresh(int $quietSeconds): bool
    {
        $file = @fopen($this->path . '.refreshing', 'c+');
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
        $this->claim = $file;
        $this->mark(microtime(true) + $quietSeconds);

        return true;
    }

    public function refreshSucceeded(): void
    {
        $this->mark(0.0);
        $this->release();
    }

    /** The moment written when the claim was taken stands, so the next attempt waits. */
    public function refreshFailed(): void
    {
        $this->release();
    }

    /** Writes the moment the next attempt may start into the claim file. */
    private function mark(float $until): void
    {
        if ($this->claim !== null) {
            ftruncate($this->claim, 0);
            rewind($this->claim);
            fwrite($this->claim, (string) $until);
            fflush($this->claim);
        }
    }

    /**
     * Reads the identity this pool settled on, writing the proposal only if no
     * worker has settled one yet. The read and the write happen under a lock,
     * so two workers starting together cannot settle on two.
     */
    public function pool(string $proposedHostId): Pool
    {
        $file = @fopen($this->path . '.pool', 'c+');
        if ($file === false) {
            return new Pool($proposedHostId, microtime(true));
        }
        try {
            flock($file, LOCK_EX);
            $settled = @unserialize((string) stream_get_contents($file), ['allowed_classes' => false]);
            if (is_array($settled) && is_string($settled['hostId'] ?? null)) {
                return new Pool($settled['hostId'], (float) $settled['startedAt']);
            }
            $pool = new Pool($proposedHostId, microtime(true));
            rewind($file);
            fwrite($file, (string) serialize(['hostId' => $pool->hostId, 'startedAt' => $pool->startedAt]));
            fflush($file);

            return $pool;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    private function release(): void
    {
        if ($this->claim !== null) {
            flock($this->claim, LOCK_UN);
            fclose($this->claim);
            $this->claim = null;
        }
    }
}
