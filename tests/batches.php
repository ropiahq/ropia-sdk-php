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
 * Covers the reports themselves: their shape, their identity across a retry,
 * and that one is written down before any of it is sent.
 */
function batches(Suite $suite): void
{
    $suite->group('telemetry');
    aBatchIsShapedTheWayRopiaChecksIt($suite);
    aRefusedCredentialStopsTheCounting($suite);
    aThrottledBatchStaysDeliverable($suite);
    aRetryCarriesTheSameBatchIdentity($suite);
    aBatchIsWrittenDownBeforeItIsEverSent($suite);
    freshCountsWaitOutTheRuntimeCooldown($suite);
    countsBecomeDurableReportsInOneWrite($suite);
}

/** Ropia refuses a whole batch that breaks one of its rules, so the shape has to be right. */
function aBatchIsShapedTheWayRopiaChecksIt(Suite $suite): void
{
    $since = microtime(true) * 1000;
    $counts = new Counts($since);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE, 'r'), 1.0, ['country' => 'GB']);
    $batch = Batch::of($counts, $since + 1000, 43);

    $suite->same(26, strlen($batch['batchId']), 'the batch id is a ULID');
    $suite->check(preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/', $batch['batchId']) === 1, 'written in the alphabet Ropia reads');
    $suite->check(
        preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $batch['windowStart']) === 1,
        'the window is written the way Ropia reads times',
    );
    $suite->check($batch['windowEnd'] > $batch['windowStart'], 'and ends after it starts');
    $suite->same(43, $batch['rulesetVersion'], 'the ruleset the counts were made against is named');
    $suite->check(!array_key_exists('exposures', $batch), 'nothing says exposures when there are none');

    $old = new Counts($since - 60 * 60_000);
    $old->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $longWindow = Batch::of($old, $since, 1);
    $started = strtotime($longWindow['windowStart']);
    $ended = strtotime($longWindow['windowEnd']);
    $suite->check($ended - $started <= 600, 'a process that sat idle for an hour still reports a window Ropia accepts');
}

/** A credential Ropia has refused will not start working because counting carried on. */
function aRefusedCredentialStopsTheCounting(Suite $suite): void
{
    $reporter = reporterFor($suite, status: 403);
    $reporter->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $suite->check($reporter->counting(), 'counting goes on until Ropia says otherwise');
    $reporter->report(whatever: true);
    $suite->check(!$reporter->counting(), 'and stops once Ropia refuses the credential');
}

/** Ropia limits how many reports one runtime may send a minute. A refused batch is not a lost one. */
function aThrottledBatchStaysDeliverable(Suite $suite): void
{
    $reporter = reporterFor($suite, status: 429);
    $reporter->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $reporter->report(whatever: true);

    $suite->check($reporter->counting(), 'a throttled report does not stop the reporter');
    $sent = batchesSent($reporter);
    $suite->same(1, count($sent), 'it was attempted once');

    // Still there to try again, rather than dropped on the floor.
    $reporter->report(whatever: true);
    $suite->same(2, count(batchesSent($reporter)), 'and attempted again on the next report');
}

/** Ropia counts a report once, by its id. A retry must be the same report. */
function aRetryCarriesTheSameBatchIdentity(Suite $suite): void
{
    $reporter = reporterFor($suite, status: 429);
    $reporter->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $reporter->report(whatever: true);
    $reporter->report(whatever: true);

    $sent = batchesSent($reporter);
    $suite->same(2, count($sent), 'it was offered twice');
    $ids = [];
    foreach ($sent as $body) {
        $ids[(string) (json_decode($body, true)['batchId'] ?? '')] = true;
    }
    $suite->same(1, count($ids), 'under one identity, so Ropia cannot count the same evaluations twice');
}

/** A worker stopped inside the request must not take the report with it. */
function aBatchIsWrittenDownBeforeItIsEverSent(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    // A transport that never answers, as a process ending mid-POST looks.
    $reporter = reporterFor($suite, status: 503, counts: $pool);
    $reporter->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $reporter->report(whatever: true);

    // A replacement worker, same pool, nothing counted of its own.
    $replacement = reporterFor($suite, counts: new PooledCounts($directory, 'production'));
    $replacement->report(whatever: true);

    $sent = batchesSent($replacement);
    $suite->same(1, count($sent), 'the replacement found what the first worker was carrying');
    $suite->same(
        (string) (json_decode(batchesSent($reporter)[0] ?? '{}', true)['batchId'] ?? 'a'),
        (string) (json_decode($sent[0] ?? '{}', true)['batchId'] ?? 'b'),
        'and sent it under the same identity',
    );
}

/** A delay Ropia asks for is about the runtime, so fresh counts wait too. */
function freshCountsWaitOutTheRuntimeCooldown(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $first = reporterFor($suite, status: 429, counts: $pool, retryAfterSeconds: 60);
    $first->observe('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $first->report(whatever: true);

    // Another worker with something new to say, sharing the pool.
    $second = reporterFor($suite, counts: new PooledCounts($directory, 'production'));
    $second->observe('harbour-map', new FlagResult(false, Reason::ENVIRONMENT_OFF), 1.0, []);
    $second->report(whatever: true);

    $suite->same(0, count(batchesSent($second)), 'nothing goes out while the runtime is asked to wait');
    $suite->check($pool->since() !== null, 'and what it counted is kept for when the wait is over');
}

/** Emptying the counts and writing down the reports built from them is one change. */
function countsBecomeDurableReportsInOneWrite(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $counts = new Counts(microtime(true) * 1000, version: 7);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $pool->add($counts);

    $now = microtime(true) * 1000;
    $pool->readyForSending($now, static fn (Counts $c): array => Batch::of($c, $now, $c->version));

    // Whatever a worker does next, the evaluation is written down as a report
    // rather than sitting in counts that have already left the pool.
    $ready = (new PooledCounts($directory, 'production'))->outstandingDue($now);
    $suite->same(1, count($ready), 'a replacement worker finds the report');
    $suite->same(7, $ready[0]['rulesetVersion'] ?? null, 'under the version that produced it');
    $suite->same([], (new PooledCounts($directory, 'production'))->take($now), 'and the counts are not there to be sent twice');
}
