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
use Ropia\Telemetry\Reporter;
use Ropia\Telemetry\Sender;

/** Covers what is counted, what a pool of workers reports, and what never leaves the process. */
function reporting(Suite $suite): void
{
    $suite->group('reporting');
    evaluationsAreCounted($suite);
    noContextValueIsEverKept($suite);
    exposuresAreOffUntilAskedFor($suite);
    everyWorkerCountsIntoOneReport($suite);
    aBatchIsShapedTheWayRopiaChecksIt($suite);
    aRefusedCredentialStopsTheCounting($suite);
    aProcessThatLivesPoolsAsItWorks($suite);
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

/** The promise the README makes: names and types, never a value. */
function noContextValueIsEverKept(Suite $suite): void
{
    $counts = new Counts(microtime(true) * 1000);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, [
        'userId' => 'u_8831',
        'country' => 'GH',
        'user' => ['plan' => 'Pro', 'age' => 41],
    ]);

    // Everything in a report that is made from the context. The window and the
    // batch id are not, and a digit in a timestamp would answer for a leak.
    $written = (string) json_encode($counts->reported());
    foreach (['u_8831', 'GH', 'Pro', '41'] as $value) {
        $suite->check(!str_contains($written, $value), "a report never carries the context value $value");
    }
    $names = array_column($counts->reported()['attributes'], 'key');
    sort($names);
    $suite->same(['country', 'user.age', 'user.plan', 'userId'], $names, 'but it does carry which attributes rules could match on');
    $suite->same(1, $counts->reported()['contextCount'], 'and how many contexts were looked at');
}

/** An exposure carries an end-user id, so nothing collects one until the application says to. */
function exposuresAreOffUntilAskedFor(Suite $suite): void
{
    $quiet = reporterFor($suite, recordExperimentAssignments: false);
    $quiet->observe('one-tap', new FlagResult(true, Reason::EXPERIMENT, null, 'variant-b'), 1.0, ['userId' => 'u_8831']);
    $quiet->report(whatever: true);
    $suite->check(
        !str_contains(lastBatchSent($quiet), 'u_8831'),
        'an experiment assignment carries no end-user id until the application asks',
    );

    $asked = reporterFor($suite, recordExperimentAssignments: true);
    $asked->observe('one-tap', new FlagResult(true, Reason::EXPERIMENT, null, 'variant-b'), 1.0, ['userId' => 'u_8831']);
    $asked->report(whatever: true);
    $sent = lastBatchSent($asked);
    $suite->check(str_contains($sent, 'u_8831'), 'and does once it has');
    $suite->check(str_contains($sent, 'variant-b'), 'along with the variant that subject received');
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
    $reported = $taken?->reported();
    $suite->same(1, count($reported['evaluations'] ?? []), 'what two workers counted is one row');
    $suite->same(7, $reported['evaluations'][0]['count'] ?? null, 'carrying both their counts');
    $suite->same(7, array_sum($reported['evaluations'][0]['latencyMicros'] ?? []), 'and both their measurements');
    $suite->same(null, $pooled->take(microtime(true) * 1000), 'and taking it leaves the pool empty');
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

/** A reporter whose reports are kept rather than sent on. */
function reporterFor(Suite $suite, bool $recordExperimentAssignments = false, int $status = 202): Reporter
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(TELEMETRY, new Reply($status, ''));
    $settings = settingsFor(
        new MemoryStore(),
        reportUsage: true,
        recordExperimentAssignments: $recordExperimentAssignments,
        counts: new PooledCounts(scratch(), 'production'),
    );
    $reporter = new Reporter(
        $settings,
        new Sender($settings, $ropia),
        $settings->counts,
        static fn (): ?int => 43,
        static fn (string $key, array $context): ?array => isset($context['userId'])
            ? ['unit' => 'user_id', 'subjectId' => (string) $context['userId']]
            : null,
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
