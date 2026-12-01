<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use RuntimeException;

/**
 * Where a pool of workers puts what it counted.
 *
 * Under PHP-FPM a request ends and its process forgets everything, so a worker
 * that counted ten evaluations has nowhere to put them. Each one adds its
 * counts here as it finishes, and whichever process is due sends the lot as
 * one report. Fifty workers then report once, not fifty times.
 */
final class PooledCounts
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
        $this->path = $directory . '/' . $name . '.counts';
    }

    /**
     * Adds what this process counted to what the pool has counted.
     *
     * The file is locked for the moment it takes to read, merge and write,
     * which is short because what is held is a handful of counters however
     * many evaluations they stand for.
     */
    public function add(Counts $counts): void
    {
        if ($counts->isEmpty()) {
            return;
        }
        $this->underLock(static function (Counts $pooled) use ($counts): Counts {
            $pooled->absorb($counts);

            return $pooled;
        }, $counts->since);
    }

    /**
     * Takes everything counted, leaving the pool empty and counting again from
     * now.
     *
     * @param float $now Milliseconds since the epoch.
     * @return Counts|null Null when nothing has been counted.
     */
    public function take(float $now): ?Counts
    {
        $taken = null;
        $this->underLock(static function (Counts $pooled) use (&$taken, $now): Counts {
            $taken = $pooled->isEmpty() ? null : $pooled;

            return new Counts($now);
        }, $now);

        return $taken;
    }

    /** When the pool began counting, or null when nothing is there yet. */
    public function since(): ?float
    {
        $held = $this->read();

        return $held === null ? null : (float) ($held['since'] ?? 0.0);
    }

    /**
     * Reads the counts, hands them to a change, and writes back what it
     * returns, with nothing else touching the file in between.
     *
     * @param callable(Counts): Counts $change
     * @param float $since Where a pool that holds nothing yet starts counting.
     */
    private function underLock(callable $change, float $since): void
    {
        $file = @fopen($this->path, 'c+');
        if ($file === false) {
            return;
        }
        try {
            flock($file, LOCK_EX);
            $held = @unserialize((string) stream_get_contents($file), ['allowed_classes' => false]);
            $pooled = Counts::from(is_array($held) ? $held : ['since' => $since]);
            $written = (string) serialize($change($pooled)->held());
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, $written);
            fflush($file);
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
        @chmod($this->path, 0600);
    }

    /** @return array<string, mixed>|null */
    private function read(): ?array
    {
        $held = @file_get_contents($this->path);
        if ($held === false || $held === '') {
            return null;
        }
        $parts = @unserialize($held, ['allowed_classes' => false]);

        return is_array($parts) ? $parts : null;
    }
}
