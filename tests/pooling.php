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

/**
 * Covers the pool a set of workers shares: that fifty of them report once,
 * and that counts of two rulesets are never merged.
 */
function pooling(Suite $suite): void
{
    $suite->group('telemetry');
    everyWorkerCountsIntoOneReport($suite);
    workersOnDifferentRulesetsReportSeparately($suite);
    countsAreReportedAgainstTheRulesetThatProducedThem($suite);
    aProcessThatLivesPoolsAsItWorks($suite);
    observingAnEvaluationNeverWritesThePool($suite);
}

/** Fifty workers must report once, not fifty times. */
function everyWorkerCountsIntoOneReport(Suite $suite): void
{
    $directory = scratch();
    $pooled = new PooledCounts($directory, 'production');

    foreach ([3, 4] as $evaluations) {
        $worker = new Counts(microtime(true) * 1000);
        for ($i = 0; $i < $evaluations; $i++) {
            $worker->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, ['country' => 'GB']);
        }
        $pooled->add($worker);
    }

    $taken = $pooled->take(microtime(true) * 1000);
    $suite->same(1, count($taken), 'two workers on one ruleset make one report');
    $reported = $taken[0]->reported();
    $suite->same(1, count($reported['evaluations'] ?? []), 'what two workers counted is one row');
    $suite->same(7, $reported['evaluations'][0]['count'] ?? null, 'carrying both their counts');
    $suite->same(7, array_sum($reported['evaluations'][0]['latencyMicros'] ?? []), 'and both their measurements');
    $suite->same([], $pooled->take(microtime(true) * 1000), 'and taking it leaves the pool empty');
}

/**
 * A report says which rules produced its counts. Workers holding two versions
 * must not be merged into one that can only name one of them.
 */
function workersOnDifferentRulesetsReportSeparately(Suite $suite): void
{
    $directory = scratch();
    $pooled = new PooledCounts($directory, 'production');

    foreach ([41, 42, 41] as $version) {
        $worker = new Counts(microtime(true) * 1000, version: $version);
        $worker->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, ['country' => 'GB']);
        $pooled->add($worker);
    }

    $taken = $pooled->take(microtime(true) * 1000);
    $counted = [];
    foreach ($taken as $counts) {
        $counted[(string) $counts->version] = $counts->reported()['evaluations'][0]['count'] ?? 0;
    }
    ksort($counted);
    $suite->same(['41' => 2, '42' => 1], $counted, 'each ruleset version is reported with its own counts');
}

/**
 * The rules change under a running process. What was counted before the
 * change was produced by the rules before it, and must be reported as such.
 */
function countsAreReportedAgainstTheRulesetThatProducedThem(Suite $suite): void
{
    $version = 41;
    $reporter = reporterFor($suite, rulesetVersion: static function () use (&$version): ?int {
        return $version;
    });
    $reporter->observe('harbour-map', new FlagResult(false, Reason::ENVIRONMENT_OFF), 1.0, []);
    $version = 42;
    $reporter->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $reporter->report(whatever: true);

    $filed = [];
    foreach (batchesSent($reporter) as $batch) {
        $decoded = json_decode($batch, true);
        $filed[(string) ($decoded['rulesetVersion'] ?? 'none')] = $decoded['evaluations'][0]['value'] ?? null;
    }
    ksort($filed);
    $suite->same(['41' => false, '42' => true], $filed, 'each answer is filed against the rules that gave it');
}

/**
 * A process that lives counts for hours, and Ropia takes a window of at most
 * ten minutes, so it has to hand its counts over as it works rather than
 * keeping them until it stops.
 */
function aProcessThatLivesPoolsAsItWorks(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 2)));
    $ropia->willAnswer(TELEMETRY, new Reply(202, ''));
    $directory = scratch();

    $client = new \Ropia\Ropia(
        new \Ropia\Options(
            clientId: 'id',
            clientSecret: 'secret',
            app: new \Ropia\App(name: 'worker'),
            baseUrl: ROPIA,
            storeDirectory: $directory,
        ),
        $ropia,
    );
    $client->connect();
    $client->isOn('harbour-map');
    $pooled = new PooledCounts($directory, substr(hash('sha256', 'id'), 0, 32));
    $suite->same(null, $pooled->since(), 'nothing is pooled until the process comes back round');

    $client->connect();
    $suite->check($pooled->since() !== null, 'and the next time round, what it counted is in the pool');
    $suite->same(0, $ropia->timesAsked(TELEMETRY), 'but nothing is sent before the first report falls due');
}

/** Observing an evaluation runs on the application's own path and must not touch a file. */
function observingAnEvaluationNeverWritesThePool(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $version = 1;
    $reporter = reporterFor($suite, rulesetVersion: static function () use (&$version): ?int {
        return $version;
    }, counts: $pool);

    for ($i = 0; $i < 12; $i++) {
        $version = $i + 1;
        $reporter->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    }

    $suite->same(null, $pool->since(), 'twelve ruleset changes while evaluating wrote nothing');
    $reporter->report(whatever: true);
    $suite->same(12, count(batchesSent($reporter)), 'and every window reaches Ropia when the process reports');
}
