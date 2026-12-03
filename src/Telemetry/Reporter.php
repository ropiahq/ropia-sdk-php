<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use Ropia\FlagResult;
use Ropia\Reason;
use Ropia\Settings;

/**
 * Counts evaluations and sends them to Ropia.
 *
 * Nothing here may delay or fail an evaluation. Counting is a handful of
 * additions in memory; sending happens when a window is due, in whichever
 * process takes the claim, and a send that fails is simply not retried in a
 * way that costs the application anything.
 */
final class Reporter
{
    /** The first report comes early, so a new integration shows in the console within a minute or so. */
    private const FIRST_REPORT_MS = 60_000;
    private const REPORT_EVERY_MS = 5 * 60_000;

    /**
     * How long to wait before offering a report again when Ropia did not ask
     * for a delay. Nothing: a send whose answer was lost is not Ropia asking
     * this runtime to slow down, and the report is owed. A delay Ropia did
     * ask for is honoured instead, and by every worker sharing the pool.
     */
    private const RETRY_AFTER_MS = 0;
    private Counts $counts;

    /**
     * Windows this process closed because the ruleset changed under them, on
     * their way to the pool, one per ruleset version it has counted against.
     * Bounded by how many versions one process sees before it reports, and
     * held in memory because observing an evaluation must not write a file.
     *
     * @var array<string, Counts>
     */
    private array $closed = [];

    private readonly PooledCounts $pooled;

    private bool $stopped = false;

    /** When the pool was last looked at, so a tight loop does not read the file every turn. */
    private float $lookedAt = 0.0;

    /**
     * @param callable(): ?int $rulesetVersion What the counts were made against.
     * @param callable(string, array<string, mixed>): ?array{unit: string, subjectId: string} $exposure
     * Which subject an experiment assigned by, asked for only when the
     * application wants assignments reported.
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Sender $sender,
        PooledCounts $pooled,
        private $rulesetVersion,
        private $exposure,
    ) {
        $this->pooled = $pooled;
        $this->counts = new Counts(microtime(true) * 1000, $settings->reportAttributeNames, ($rulesetVersion)());
        // A web request ends without anyone calling close(), so this is where
        // its counts reach the pool.
        register_shutdown_function(fn () => $this->asTheProcessEnds());
    }

    /** True while evaluations are still being counted. */
    public function counting(): bool
    {
        return !$this->stopped;
    }

    /**
     * Counts one evaluation.
     *
     * @param float $micros How long it took.
     * @param array<string, mixed> $context
     */
    public function observe(string $flagKey, FlagResult $result, float $micros, array $context): void
    {
        if ($this->stopped) {
            return;
        }
        // A report says which rules produced its counts, so the window has to
        // end where the rules changed. Carrying on would put both sides of a
        // change under whichever version happened to be current when the
        // report went. Closing it is a few handovers in memory and no file
        // work: the pool is written to when this process reports.
        $version = ($this->rulesetVersion)();
        if ($version !== $this->counts->version) {
            $this->rotate($version);
        }
        $this->counts->record($flagKey, $result, $micros, $context);
        if (!$this->settings->recordExperimentAssignments
            || $result->reason !== Reason::EXPERIMENT
            || $result->variantId === null) {
            return;
        }
        $exposure = ($this->exposure)($flagKey, $context);
        // No run to name, no record. A report can be held for a day, by which
        // time the experiment it belongs to may have ended and another begun
        // on the same flag; without a run id Ropia could only file it against
        // whichever is live when it lands, and that cannot be undone. The
        // assignment itself still happens: the user sees their variant, only
        // the record is withheld.
        if ($exposure !== null && ($exposure['runId'] ?? '') !== '') {
            $this->counts->expose($flagKey, $exposure['unit'], $exposure['subjectId'], $result->variantId, microtime(true) * 1000, $exposure['runId']);
        }
    }

    /**
     * Hands what this process counted to the pool, and sends the pool's counts
     * if a report is due.
     *
     * Call it as a process finishes its work. It never raises: telemetry must
     * never become the reason an application fails.
     *
     * @param bool $whatever True to send whatever has been counted, however
     * recently the last report went, which is what a process does as it stops.
     * Otherwise a process that calls this in a tight loop looks at the pool at
     * most once a second.
     */
    public function report(bool $whatever = false): void
    {
        $now = microtime(true) * 1000;
        if ($this->stopped || (!$whatever && $this->counts->isEmpty() && $now - $this->lookedAt < 1000)) {
            return;
        }
        $this->lookedAt = $now;
        foreach ($this->closed as $earlier) {
            $this->pooled->add($earlier);
        }
        $this->closed = [];
        $this->pooled->add($this->counts);
        $this->counts = new Counts($now, $this->settings->reportAttributeNames, ($this->rulesetVersion)());
        if (!$whatever && !$this->due($now)) {
            return;
        }
        // Everything going out is built and written down before any of it
        // is sent. A worker can be stopped inside the request, and the next
        // one has to find what it was carrying rather than counts that have
        // already left the pool.
        $this->pooled->readyForSending($now, static fn (Counts $counts): array => Batch::of($counts, $now, $counts->version));

        // A delay Ropia asked for is about this runtime, not one report.
        // Counting has already happened above; only sending waits.
        if ($now < $this->pooled->sendingHeldUntil()) {
            return;
        }

        foreach ($this->pooled->outstandingDue($now) as $batch) {
            $outcome = $this->sender->send($batch);
            if ($outcome === Sender::REFUSED) {
                $this->pooled->dropOutstanding((string) ($batch['batchId'] ?? ''));
                $this->stop();

                return;
            }
            if ($outcome === Sender::ACCEPTED) {
                $this->pooled->dropOutstanding((string) ($batch['batchId'] ?? ''));
                continue;
            }
            // Ropia may yet take it. It stays where it is, under the id it
            // already has, and nothing else goes out until the wait is over.
            $wait = $this->sender->lastRetryAfterMs() ?? self::RETRY_AFTER_MS;
            if ($wait > 0) {
                $this->pooled->holdSendingUntil($now + $wait);
            }

            return;
        }
    }

    /**
     * Ends the window the rules changed under and starts one for the new
     * version. The counts taken so far keep the version that produced them.
     *
     * @param int|null $version The ruleset version counts from now on belong to.
     */
    private function rotate(?int $version): void
    {
        if (!$this->counts->isEmpty()) {
            // Kept in memory and merged by version, never written here.
            // Observing an evaluation must not reach a file lock: this runs
            // on the application's own path, and a process that sees a
            // ruleset change for the second time has produced no more windows
            // than versions it has seen, which is a handful. They reach the
            // pool when this process reports.
            $at = (string) ($this->counts->version ?? 'none');
            if (isset($this->closed[$at])) {
                $this->closed[$at]->absorb($this->counts);
            } else {
                $this->closed[$at] = $this->counts;
            }
        }
        $this->counts = new Counts(microtime(true) * 1000, $this->settings->reportAttributeNames, $version);
    }

    /**
     * Hands this process's counts to the pool as it ends, and sends the pool's
     * counts if a report is due.
     *
     * Under PHP-FPM the reply is handed to the caller first, so a report costs
     * the person waiting on that request nothing. Where that cannot be done, a
     * web process only pools what it counted, and it goes out with the next
     * report from a process that can send one: `bin/ropia-sync`, or an
     * application calling `flush()`.
     */
    private function asTheProcessEnds(): void
    {
        if ($this->stopped) {
            return;
        }
        if (PHP_SAPI === 'fpm-fcgi' && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            $this->report();

            return;
        }
        $this->report(whatever: PHP_SAPI === 'cli');
    }

    /** Stops counting and reporting for good. */
    public function stop(): void
    {
        $this->stopped = true;
    }

    /**
     * Whether the pool has been counting for long enough to report.
     *
     * @param float $now Milliseconds since the epoch.
     */
    private function due(float $now): bool
    {
        $since = $this->pooled->since();
        if ($since === null) {
            return false;
        }
        $waited = $now - $since;

        return $waited >= self::FIRST_REPORT_MS && $waited >= min(self::REPORT_EVERY_MS, Window::LONGEST_MS);
    }
}
