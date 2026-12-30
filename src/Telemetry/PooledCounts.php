<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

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
    /** Half what a report can carry, so a busy site loses nobody while one is on its way. */
    private const SEND_EARLY_AT = 5_000;

    private readonly CountsFile $file;

    private bool $nearlyFull = false;

    /**
     * @param string $directory Where the ruleset is kept, so counts sit beside
     * it and one setting places both.
     * @param string $name Distinguishes one credential's counts from another's.
     * @throws RuntimeException If the directory cannot be written to.
     */
    public function __construct(string $directory, string $name)
    {
        $this->file = new CountsFile($directory, $name);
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
        $this->file->change(function (array $pools) use ($counts): array {
            $key = self::keyFor($counts->version);
            $pools[$key] ??= new Counts($counts->since, version: $counts->version);
            $pools[$key]->absorb($counts);
            $this->nearlyFull = $this->nearlyFull || $pools[$key]->people() >= self::SEND_EARLY_AT;

            return $pools;
        }, $counts->since);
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
        $this->file->change(static function (array $pools) use (&$due, &$outstanding, $now): array {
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
        $this->nearlyFull = false;
        $this->file->change(static function (array $pools) use ($build, $now, &$outstanding): array {
            foreach ($pools as $counts) {
                if ($counts->isEmpty()) {
                    continue;
                }
                $batch = $build($counts);
                $outstanding[(string) ($batch['batchId'] ?? '')] = ['batch' => $batch, 'notBefore' => $now];
            }

            return [];
        }, $now, $outstanding);
    }

    /** Forgets a report Ropia has finally answered, accepted or refused. */
    public function dropOutstanding(string $batchId): void
    {
        $this->file->change(static function (array $pools) use ($batchId, &$outstanding): array {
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
        $held = $this->file->read();

        return (float) ($held['holdUntil'] ?? 0.0);
    }

    /** Records that Ropia asked this runtime to wait before sending again. */
    public function holdSendingUntil(float $at): void
    {
        $this->file->change(static function (array $pools) use ($at, &$hold): array {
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
        $this->file->change(static function (array $pools) use (&$taken): array {
            foreach ($pools as $counts) {
                if (!$counts->isEmpty()) {
                    $taken[] = $counts;
                }
            }

            return [];
        }, $now);

        return $taken;
    }

    /** Whether anything added since the last report left too little room to wait for the next. */
    public function isNearlyFull(): bool
    {
        return $this->nearlyFull;
    }

    /** When the pool began counting, or null when nothing is there yet. */
    public function since(): ?float
    {
        $held = $this->file->read();
        $since = $held === null ? null : (float) ($held['since'] ?? 0.0);

        if (($held['outstanding'] ?? []) !== []) {
            // Something built and not yet acknowledged is already overdue.
            return 0.0;
        }

        return $since;
    }
}
