<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Reply;
use Ropia\FlagResult;
use Ropia\Reason;
use Ropia\Telemetry\Batch;
use Ropia\Telemetry\Counts;
use Ropia\Telemetry\PooledCounts;
use Ropia\Telemetry\Ulid;
use Ropia\Telemetry\Window;
use Ropia\Telemetry\Exposures;
use Ropia\Ruleset\Document;
use Ropia\Telemetry\Reporter;
use Ropia\Telemetry\Sender;

/** Covers what is counted and what a count is counted against. */
function reporting(Suite $suite): void
{
    $suite->group('telemetry');
    evaluationsAreCounted($suite);
    twoRulesetsThatOnlyLookEqualAreNotEqual($suite);
    anotherWorkersVariantDoesNotDateThisOne($suite);
}

/** The console shows how often a flag was checked, and what it answered. */
function evaluationsAreCounted(Suite $suite): void
{
    $counts = new Counts(microtime(true) * 1000);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE, 'r'), 7.0, []);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE, 'r'), 300.0, []);
    $counts->record('harbour-map', new FlagResult(false, Reason::NO_MATCH), 1.0, []);

    $reported = $counts->reported();
    $suite->same(2, count($reported['evaluations']), 'two different answers are counted apart');
    $together = array_column($reported['evaluations'], 'count');
    sort($together);
    $suite->same([1, 2], $together, 'and the same answer twice is counted once, as two');

    $buckets = $reported['evaluations'][0]['latencyMicros'];
    $suite->same(15, count($buckets), 'every histogram has the fifteen buckets Ropia expects');
    $suite->same(2, array_sum($buckets), 'and holds as many measurements as the count says');
    $suite->same(1, $buckets[1], 'seven microseconds falls in the bucket bounded at ten');
    $suite->same(1, $buckets[6], 'and three hundred in the one bounded at five hundred');
}

/** Two strings PHP calls numerically equal are not the same rules. */
function twoRulesetsThatOnlyLookEqualAreNotEqual(Suite $suite): void
{
    $held = Document::parse(Canonical::document(['configs' => [['configKey' => 'code', 'overrides' => [], 'value' => '01']]], version: 25));
    $published = Document::parse(Canonical::document(['configs' => [['configKey' => 'code', 'overrides' => [], 'value' => '1']]], version: 25));

    $suite->same(false, Document::sameRules($held, $published), '"01" and "1" are different answers');
    $suite->same(false, Document::sameRules($published, $held), 'and the other way round');
    $suite->same(true, Document::sameRules($held, $held), 'the same rules still compare equal');
}

/** Two workers, two variants, one subject. The time kept must describe the variant kept. */
function anotherWorkersVariantDoesNotDateThisOne(Suite $suite): void
{
    $first = new Exposures();
    $first->add('one-tap', 'user_id', 'u_1', 'control', 1000.0, 'xrun_1');
    $second = new Exposures();
    $second->add('one-tap', 'user_id', 'u_1', 'variant-b', 2000.0, 'xrun_1');
    $first->absorb($second);

    $reported = $first->reported();
    $suite->same('control', $reported[0]['variantId'] ?? null, 'the first assignment is the one that counts');
    $suite->same(Window::at(1000.0), $reported[0]['lastExposedAt'] ?? null, 'and its last exposure is its own');
}

/** A reporter whose reports are kept rather than sent on. */
function reporterFor(Suite $suite, bool $recordExperimentAssignments = false, int $status = 202, string $runId = 'xrun_3', ?callable $rulesetVersion = null, ?PooledCounts $counts = null, ?int $retryAfterSeconds = null): Reporter
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(TELEMETRY, new Reply($status, '', $retryAfterSeconds === null ? [] : ['retry-after' => (string) $retryAfterSeconds]));
    $settings = settingsFor(
        new MemoryStore(),
        reportUsage: true,
        recordExperimentAssignments: $recordExperimentAssignments,
        counts: $counts ?? new PooledCounts(scratch(), 'production'),
    );
    $reporter = new Reporter(
        $settings,
        new Sender($settings, $ropia),
        $settings->counts,
        $rulesetVersion ?? static fn (): ?int => 43,
        static fn (string $key, array $context): ?array => isset($context['userId'])
            ? ['unit' => 'user_id', 'subjectId' => (string) $context['userId'], 'runId' => $runId]
            : null,
        static fn (): array => [],
    );
    $GLOBALS['ropia_ropias'][spl_object_id($reporter)] = $ropia;

    return $reporter;
}

/** The body of the last report a reporter sent. */
function lastBatchSent(Reporter $reporter): string
{
    $ropia = $GLOBALS['ropia_ropias'][spl_object_id($reporter)] ?? null;

    return $ropia instanceof FakeRopia ? ($ropia->posted[TELEMETRY] ?? '') : '';
}

/**
 * Every report a reporter sent, in order, for a test that expects more than
 * one.
 *
 * @return list<string>
 */
function batchesSent(Reporter $reporter): array
{
    $ropia = $GLOBALS['ropia_ropias'][spl_object_id($reporter)] ?? null;

    return $ropia instanceof FakeRopia ? ($ropia->postedEach[TELEMETRY] ?? []) : [];
}
