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
    private Counts $counts;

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
        $this->counts = new Counts(microtime(true) * 1000);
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
        $this->counts->record($flagKey, $result, $micros, $context);
        if (!$this->settings->recordExperimentAssignments
            || $result->reason !== Reason::EXPERIMENT
            || $result->variantId === null) {
            return;
        }
        $exposure = ($this->exposure)($flagKey, $context);
        if ($exposure !== null) {
            $this->counts->expose($flagKey, $exposure['unit'], $exposure['subjectId'], $result->variantId, microtime(true) * 1000);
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
        $this->pooled->add($this->counts);
        $this->counts = new Counts($now);
        if (!$whatever && !$this->due($now)) {
            return;
        }
        $counts = $this->pooled->take($now);
        if ($counts !== null && !$this->sender->send(Batch::of($counts, $now, ($this->rulesetVersion)()))) {
            $this->stop();
        }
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
