<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use RuntimeException;

/**
 * Keeps the ruleset in a file, which every PHP deployment can do.
 *
 * Three files beside each other: the ruleset, the claim that says which
 * worker refreshes it, and the identity every worker here reports as. Only
 * the first is this class's own work; the other two are next door.
 */
final class FileStore implements Explained, Revised
{
    private readonly string $path;

    private readonly RefreshClaim $claim;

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
        $this->claim = new RefreshClaim($this->path . '.refreshing');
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

        // The file's own modified time, so a process holding a stream says
        // "still current" by touching it rather than rewriting the document.
        return new Snapshot(
            $parts['document'],
            (float) @filemtime($this->path . '.ruleset'),
            $parts['pointerUrl'],
            isset($parts['revision']) && is_int($parts['revision']) ? $parts['revision'] : 0,
        );
    }

    /** Installs a ruleset, unless what is there is already as new or newer. */
    public function write(Snapshot $snapshot): void
    {
        $this->under(function (?Snapshot $held) use ($snapshot): ?Snapshot {
            if (!$snapshot->supersedes($held)) {
                return null;
            }
            // Without a revision to check, a store only moves its own
            // environment forward: a write from the one left behind looks fine.
            if ($held !== null && $snapshot->environmentKey() !== $held->environmentKey()) {
                return null;
            }

            return $snapshot;
        });
    }

    public function replace(Snapshot $snapshot, ?int $fromRevision): ?Snapshot
    {
        $stored = null;
        $failed = false;
        $this->under(function (?Snapshot $held) use ($snapshot, $fromRevision, &$stored): ?Snapshot {
            if (!$snapshot->supersedes($held) || $fromRevision !== ($held?->revision)) {
                return null;
            }
            $stored = new Snapshot(
                $snapshot->document,
                $snapshot->confirmedAt,
                $snapshot->pointerUrl,
                ($held?->revision ?? 0) + 1,
            );

            return $snapshot;
        }, $failed);

        return $failed ? null : $stored;
    }

    /**
     * Reads what is held, offers it to a decision, and renames the result
     * over the file, with nothing else touching it in between.
     *
     * A rename is atomic but it is not a decision. Two processes write here,
     * and one working from a ruleset the other has already moved past would
     * otherwise take every reader backwards with it, so reading and writing
     * happen under one lock.
     *
     * @param callable(?Snapshot): ?Snapshot $decide Null to leave it alone.
     */
    private function under(callable $decide, ?bool &$failed = null): void
    {
        $failed = false;
        $lock = @fopen($this->path . '.ruleset.lock', 'c');
        if ($lock !== false) {
            @chmod($this->path . '.ruleset.lock', 0600);
            flock($lock, LOCK_EX);
        }
        try {
            clearstatcache(true, $this->path . '.ruleset');
            $held = $this->read();
            $snapshot = $decide($held);
            if ($snapshot === null) {
                return;
            }
            $written = (string) serialize([
                'document' => $snapshot->document,
                'pointerUrl' => $snapshot->pointerUrl,
                'revision' => ($held?->revision ?? 0) + 1,
            ]);
            $incoming = $this->path . '.ruleset.' . getmypid();
            if (@file_put_contents($incoming, $written, LOCK_EX) === strlen($written)) {
                @chmod($incoming, 0600);
                if (@rename($incoming, $this->path . '.ruleset')) {
                    return;
                }
            }
            // Nothing reached the file, so nothing was installed: saying
            // otherwise serves a ruleset no other reader can see.
            @unlink($incoming);
            $failed = true;
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function confirmAt(?int $revision): void
    {
        $lock = @fopen($this->path . '.ruleset.lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        try {
            clearstatcache(true, $this->path . '.ruleset');
            // Under the same lock as the read, so a file another binding has
            // written since is not kept looking current by this one.
            if ($revision === $this->read()?->revision) {
                @touch($this->path . '.ruleset');
            }
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function confirm(): void
    {
        @touch($this->path . '.ruleset');
    }

    public function claimRefresh(int $quietSeconds): bool
    {
        return $this->claim->take($quietSeconds);
    }

    public function refreshSucceeded(): void
    {
        $this->claim->succeeded();
    }

    public function refreshFailed(): void
    {
        $this->claim->failed();
    }

    public function refreshFailedBecause(RopiaError $failure): void
    {
        $this->claim->failed($failure);
    }

    public function whyRefreshFailed(): ?RopiaError
    {
        return $this->claim->turnedAwayBecause();
    }

    public function pool(string $proposedHostId): Pool
    {
        return Pool::settledIn($this->path . '.pool', $proposedHostId);
    }
}
