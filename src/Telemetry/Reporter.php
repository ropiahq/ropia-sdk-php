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
    private Counts $counts;

    /** @var array<string, Counts> */
    private array $closed = [];

    private readonly PooledCounts $pooled;

    private readonly Sending $sending;

    private bool $stopped = false;

    /** When the pool was last looked at, so a tight loop does not read the file every turn. */
    private float $lookedAt = 0.0;

    /**
     * @param callable(): ?int $rulesetVersion What the counts were made against.
     * @param callable(string, array<string, mixed>): ?array{unit: string, subjectId: string} $exposure
     * Which subject an experiment assigned by, asked for only when the
     * application wants assignments reported.
     * @param callable(string, array<string, mixed>): list<array{runId: string, subjectId: string}> $measuring
     * The running experiments that measure a goal, with who each one says reached it.
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Sender $sender,
        PooledCounts $pooled,
        private $rulesetVersion,
        private $exposure,
        private $measuring,
    ) {
        $this->pooled = $pooled;
        $this->sending = new Sending($sender, $pooled);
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
        $this->keepToOneVersion();
        $this->counts->record($flagKey, $result, $micros, $context);
        if (
            !$this->settings->recordExperimentAssignments
            || $result->reason !== Reason::EXPERIMENT
            || $result->variantId === null
        ) {
            return;
        }
        $exposure = ($this->exposure)($flagKey, $context);
        // No run to name, no record: a report held for a day would otherwise
        // be filed against whichever experiment is live when it lands.
        if ($exposure !== null && ($exposure['runId'] ?? '') !== '') {
            $this->counts->expose($flagKey, $exposure['unit'], $exposure['subjectId'], $result->variantId, microtime(true) * 1000, $exposure['runId']);
        }
    }

    /**
     * Records who reached a goal, where the application asked for assignments to be reported.
     *
     * @param array<string, mixed> $context
     */
    public function reached(string $goal, array $context): void
    {
        if ($this->stopped || !$this->settings->recordExperimentAssignments) {
            return;
        }
        $this->keepToOneVersion();
        foreach (($this->measuring)($goal, $context) as $experiment) {
            $this->counts->reach($goal, $experiment['runId'], $experiment['subjectId'], microtime(true) * 1000);
        }
    }

    private function keepToOneVersion(): void
    {
        // A report says which rules produced its counts, so the window ends
        // where the rules changed, not where the report happens to go.
        $version = ($this->rulesetVersion)();
        if ($version !== $this->counts->version) {
            $this->rotate($version);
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
        if (!$whatever && !$this->sending->isDue($now)) {
            return;
        }
        if (!$this->sending->whatIsReady($now)) {
            $this->stop();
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
            // Kept in memory, never written here: observing an evaluation
            // runs on the application's path and must not reach a file lock.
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
}
