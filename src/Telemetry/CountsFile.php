<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use RuntimeException;

/**
 * The file a pool of workers shares, and the lock that keeps them in order.
 *
 * Every change is read, decided and written under one lock, because workers
 * change this file at the same moment and a change worked out from what one
 * of them read a moment ago would undo another's. The file itself is replaced
 * by a rename, so a reader sees either the whole of the old contents or the
 * whole of the new.
 */
final class CountsFile
{
    private readonly string $path;

    /**
     * @param string $directory Where the ruleset is kept, so counts sit beside
     * it and one setting places both.
     * @param string $name Distinguishes one credential's counts from another's.
     * @throws RuntimeException If the directory cannot be written to.
     */
    public function __construct(string $directory, string $name)
    {
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Ropia cannot create the directory it keeps its counts in: $directory");
        }
        // Raise the number whenever Counts holds something new. An older SDK
        // sharing the file would write it back without what it does not know.
        $this->path = $directory . '/' . $name . '.counts3';
    }

    /**
     * Reads the counts, hands them to a change, and writes back what it
     * returns, with nothing else touching the file in between.
     *
     * @param callable(array<string, Counts>): array<string, Counts> $change
     * @param float $since Where a pool that holds nothing yet starts counting.
     * @param array<string, mixed>|null $outstanding Reports built and not yet
     * answered, readable and writable by the change.
     * @param float|null $hold When this runtime may send again.
     * @param bool|null $landed Whether the new contents reached the file.
     */
    public function change(
        callable $change,
        float $since,
        ?array &$outstanding = null,
        ?float &$hold = null,
        ?bool &$landed = null,
    ): void {
        $landed = false;
        // The lock is its own file, because the counts file is replaced by a
        // rename: a reader sees either the old contents or the new, never none.
        $lock = @fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            flock($lock, LOCK_EX);
            @chmod($this->path . '.lock', 0600);
            clearstatcache(true, $this->path);
            $parts = $this->read() ?? [];
            $outstanding = is_array($parts['outstanding'] ?? null) ? $parts['outstanding'] : [];
            $hold = (float) ($parts['holdUntil'] ?? 0.0);
            $written = (string) serialize(self::flatten($change(self::spread($parts)), $since, $outstanding, $hold));
            $incoming = $this->path . '.' . getmypid();
            if (@file_put_contents($incoming, $written, LOCK_EX) === strlen($written)) {
                @chmod($incoming, 0600);
                if (@rename($incoming, $this->path)) {
                    $landed = true;

                    return;
                }
            }
            @unlink($incoming);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * What is in the file now, without taking the lock.
     *
     * @return array<string, mixed>|null Null where nothing readable is there.
     */
    public function read(): ?array
    {
        $held = @file_get_contents($this->path);
        if ($held === false || $held === '') {
            return null;
        }
        $parts = @unserialize($held, ['allowed_classes' => false]);

        return is_array($parts) ? $parts : null;
    }

    /**
     * Reads the pool's counts back, one set per ruleset version.
     *
     * @param array<string, mixed> $parts What was written to the file.
     * @return array<string, Counts>
     */
    private static function spread(array $parts): array
    {
        $versions = $parts['versions'] ?? null;
        if (!is_array($versions)) {
            return [];
        }
        $pools = [];
        foreach ($versions as $key => $held) {
            if (is_array($held)) {
                $pools[(string) $key] = Counts::from($held);
            }
        }

        return $pools;
    }

    /**
     * Writes the pool's counts out, with the earliest moment any of them
     * started counting, which is what says a report is due.
     *
     * @param array<string, Counts> $pools
     * @param float $otherwise Where a pool holding nothing starts counting.
     * @param array<string, mixed> $outstanding
     * @return array<string, mixed>
     */
    private static function flatten(array $pools, float $otherwise, array $outstanding, float $holdUntil): array
    {
        $versions = [];
        $since = null;
        foreach ($pools as $key => $counts) {
            $versions[$key] = $counts->held();
            $since = $since === null ? $counts->since : min($since, $counts->since);
        }

        return [
            'since' => $since ?? $otherwise,
            'versions' => $versions,
            'outstanding' => $outstanding,
            'holdUntil' => $holdUntil,
        ];
    }
}
