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
        // A file of its own, because the shape changed. An SDK from before
        // this one writes `<name>.counts` and cannot read this; it keeps
        // flushing its own file while it runs, and this SDK never touches it.
        // Two files mean neither generation can destroy or double-count the
        // other's work.
        $this->path = $directory . '/' . $name . '.counts2';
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
        $this->underLock(static function (array $pools) use ($counts): array {
            $key = self::keyFor($counts->version);
            $pools[$key] ??= new Counts($counts->since, version: $counts->version);
            $pools[$key]->absorb($counts);

            return $pools;
        }, $counts->since);
    }

    /**
     * Holds a report that was built and sent but whose outcome is not known,
     * so the next attempt carries the same batch rather than a new one.
     *
     * Ropia tells one report from another by its id, and counts an id once.
     * Rebuilding the counts into a fresh batch after a send whose answer was
     * lost offers Ropia a second identity for the same evaluations, which it
     * has no way to recognise and will accept.
     *
     * @param array<string, mixed> $batch
     * @param float $notBefore When it may be tried again, as milliseconds
     * since the epoch. It lives here rather than in one process so every
     * worker sharing this pool waits out the same delay.
     */
    public function keepOutstanding(array $batch, float $notBefore): void
    {
        $this->underLock(static function (array $pools) use ($batch, $notBefore, &$outstanding): array {
            $outstanding[(string) ($batch['batchId'] ?? '')] = ['batch' => $batch, 'notBefore' => $notBefore];

            return $pools;
        }, microtime(true) * 1000, $outstanding);
    }

    /**
     * The outstanding reports that may be sent now, left where they are.
     *
     * Taking them out before they are sent loses them when the process ends
     * inside the request: under PHP-FPM a worker can be stopped mid-POST, and
     * the next one has to be able to pick up what it was carrying. A report
     * leaves here only once Ropia has given a final answer to it.
     *
     * @return list<array<string, mixed>>
     */
    public function outstandingDue(float $now): array
    {
        $due = [];
        $this->underLock(static function (array $pools) use (&$due, &$outstanding, $now): array {
            foreach ($outstanding as $waiting) {
                if ((float) ($waiting['notBefore'] ?? 0.0) <= $now) {
                    $due[] = $waiting['batch'];
                }
            }

            return $pools;
        }, $now, $outstanding);

        return $due;
    }

    /**
     * Turns everything counted into reports waiting to be sent, in one write.
     *
     * Emptying the counts and writing down the reports built from them has to
     * be the same change to the file. Done as two, a worker stopped between
     * them — which under PHP-FPM is an ordinary way to end — takes the
     * evaluations with it: they have left the pool and nothing durable yet
     * stands for them.
     *
     * @param callable(Counts): array<string, mixed> $build Makes the report
     * for one set of counts. It is called under the lock and must not touch
     * the pool itself.
     */
    public function readyForSending(float $now, callable $build): void
    {
        $this->underLock(static function (array $pools) use ($build, $now, &$outstanding): array {
            foreach ($pools as $counts) {
                if ($counts->isEmpty()) {
                    continue;
                }
                $batch = $build($counts);
                $outstanding[(string) ($batch['batchId'] ?? '')] = ['batch' => $batch, 'notBefore' => $now];
            }

            return [];
        }, $now, $outstanding);

        // The file an older worker pools into is its own, with its own
        // lock, so it cannot join the change above. It is written down
        // before it is cleared, and the report it makes is named after the
        // bytes it was made from: a worker stopped in between leaves the
        // source intact, and the next attempt builds the same report rather
        // than a second one counting the same evaluations.
    }





    /** Forgets a report Ropia has finally answered, accepted or refused. */
    public function dropOutstanding(string $batchId): void
    {
        $this->underLock(static function (array $pools) use ($batchId, &$outstanding): array {
            unset($outstanding[$batchId]);

            return $pools;
        }, microtime(true) * 1000, $outstanding);
    }

    /**
     * When this runtime may send anything at all again.
     *
     * A delay Ropia asks for is about the runtime, not about one report, so
     * it is kept here where every worker sharing the pool sees it. Counting
     * carries on meanwhile; only sending waits.
     */
    public function sendingHeldUntil(): float
    {
        $held = $this->read();

        return (float) ($held['holdUntil'] ?? 0.0);
    }

    /** Records that Ropia asked this runtime to wait before sending again. */
    public function holdSendingUntil(float $at): void
    {
        $this->underLock(static function (array $pools) use ($at, &$hold): array {
            $hold = max($hold, $at);

            return $pools;
        }, microtime(true) * 1000, $outstanding, $hold);
    }

    /** Where in the pool counts of one ruleset version are kept. */
    private static function keyFor(?int $version): string
    {
        return $version === null ? 'none' : (string) $version;
    }

    /**
     * Takes everything counted, leaving the pool empty and counting again from
     * now.
     *
     * @param float $now Milliseconds since the epoch.
     * @return list<Counts> One for each ruleset version counted against, so a
     * report never claims counts were produced by rules that did not produce
     * them. Empty when nothing has been counted.
     */
    public function take(float $now): array
    {
        $taken = [];
        $this->underLock(static function (array $pools) use (&$taken): array {
            foreach ($pools as $counts) {
                if (!$counts->isEmpty()) {
                    $taken[] = $counts;
                }
            }

            return [];
        }, $now);

        return $taken;
    }


    /** When the pool began counting, or null when nothing is there yet. */
    public function since(): ?float
    {
        $held = $this->read();
        $since = $held === null ? null : (float) ($held['since'] ?? 0.0);

        if (($held['outstanding'] ?? []) !== []) {
            // Something built and not yet acknowledged is already overdue.
            $since = 0.0;
        }

        // An older worker's file counts too. Without this, a pool holding
        // only what a previous SDK version pooled looks empty to every due
        // check, and that backlog is never discovered: it would reach Ropia
        // only when something else happened to make a report fall due.
        return $since;
    }


    /**
     * Reads the counts, hands them to a change, and writes back what it
     * returns, with nothing else touching the file in between.
     *
     * @param callable(array<string, Counts>): array<string, Counts> $change
     * @param float $since Where a pool that holds nothing yet starts counting.
     */
    private function underLock(
        callable $change,
        float $since,
        ?array &$outstanding = null,
        ?float &$hold = null,
        ?bool &$landed = null,
    ): void {
        $landed = false;
        // The lock is a file of its own, because the one holding the counts
        // is replaced rather than written through. Emptying a file and
        // filling it again are two steps, and a worker stopped between them —
        // which under PHP-FPM is an ordinary way to end — leaves nothing
        // where everything was. A rename puts the new contents there in one
        // step, so a reader sees either the old or the new.
        $lock = @fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            return;
        }
        try {
            flock($lock, LOCK_EX);
            @chmod($this->path . '.lock', 0600);
            clearstatcache(true, $this->path);
            $held = @unserialize((string) @file_get_contents($this->path), ['allowed_classes' => false]);
            $parts = is_array($held) ? $held : [];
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
     * @return array<string, mixed>
     */
    private static function flatten(
        array $pools,
        float $otherwise,
        array $outstanding = [],
        float $holdUntil = 0.0,
        ?array $legacyTaken = null,
    ): array {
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
