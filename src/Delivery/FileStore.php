<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use RuntimeException;

/** Keeps the ruleset in files, which every PHP deployment can do. */
final class FileStore implements Dated, Explained, Revised
{
    private readonly string $path;

    private readonly RefreshClaim $claim;

    private readonly RulesetFile $file;

    private readonly CheckedFile $checked;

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
        $this->file = new RulesetFile($this->path . '.ruleset');
        $this->checked = new CheckedFile($this->path . '.checked');
    }

    public function read(): ?Snapshot
    {
        $held = $this->file->read();
        $word = $held === null ? null : $this->checked->read();

        return $word?->standsFor($held) ? $held->with(checked: $word->at) : $held;
    }

    /** Installs a ruleset, unless what is there is already as new or newer. */
    public function write(Snapshot $snapshot): void
    {
        $this->locked(function (?Snapshot $held) use ($snapshot): void {
            // Without a revision to check, a store only moves its own
            // environment forward: a write from the one left behind looks fine.
            if ($held === null || ($snapshot->supersedes($held) && $snapshot->environmentKey() === $held->environmentKey())) {
                $this->put($snapshot, $held);
            }
        });
    }

    public function replace(Snapshot $snapshot, ?int $fromRevision): ?Snapshot
    {
        return $this->locked(function (?Snapshot $held) use ($snapshot, $fromRevision): ?Snapshot {
            return $snapshot->supersedes($held) && $fromRevision === $held?->revision ? $this->put($snapshot, $held) : null;
        });
    }

    /** @return Snapshot|null Null where nothing reached the file, so no other reader sees it. */
    private function put(Snapshot $snapshot, ?Snapshot $held): ?Snapshot
    {
        $revision = ($held?->revision ?? 0) + 1;
        if (!$this->file->put($snapshot, $revision)) {
            return null;
        }
        $checked = $snapshot->checked();
        if ($checked !== null) {
            $this->checked->keep(new Checked($snapshot->environmentKey(), $snapshot->version(), $checked));
        }

        return $snapshot->with(revision: $revision);
    }

    /**
     * Locked across read and write, so a slower process cannot bring old rules back.
     *
     * @template T
     * @param callable(?Snapshot): T $act
     * @return T
     */
    private function locked(callable $act): mixed
    {
        $lock = @fopen($this->path . '.ruleset.lock', 'c');
        if ($lock !== false) {
            @chmod($this->path . '.ruleset.lock', 0600);
            flock($lock, LOCK_EX);
        }
        try {
            clearstatcache(true, $this->path . '.ruleset');

            return $act($this->read());
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    public function confirmAt(?int $revision): void
    {
        $this->locked(function (?Snapshot $held) use ($revision): void {
            if ($held !== null && $revision === $held->revision) {
                $this->file->confirm();
            }
        });
    }

    public function checked(Checked $word): void
    {
        $this->locked(function (?Snapshot $held) use ($word): void {
            if ($held !== null && $word->isAbout($held)) {
                $this->checked->keep($word);
            }
        });
    }

    public function confirm(): void
    {
        $this->confirmAt($this->read()?->revision);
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
