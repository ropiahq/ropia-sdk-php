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

/** Covers what is counted, what a pool of workers reports, and what never leaves the process. */
function reporting(Suite $suite): void
{
    $suite->group('reporting');
    evaluationsAreCounted($suite);
    noContextValueIsEverKept($suite);
    exposuresAreOffUntilAskedFor($suite);
    anAssignmentWithNoRunIsNotReported($suite);
    everyWorkerCountsIntoOneReport($suite);
    countsAreReportedAgainstTheRulesetThatProducedThem($suite);
    workersOnDifferentRulesetsReportSeparately($suite);
    twoRulesetsThatOnlyLookEqualAreNotEqual($suite);
    aThrottledBatchStaysDeliverable($suite);
    anotherWorkersVariantDoesNotDateThisOne($suite);
    aRetryCarriesTheSameBatchIdentity($suite);
    observingAnEvaluationNeverWritesThePool($suite);
    aBatchIsWrittenDownBeforeItIsEverSent($suite);
    freshCountsWaitOutTheRuntimeCooldown($suite);
    countsBecomeDurableReportsInOneWrite($suite);
    aReaderNeverSeesAHalfWrittenPool($suite);
    anOlderSdksPoolIsLeftToIt($suite);
    aBatchIsShapedTheWayRopiaChecksIt($suite);
    aRefusedCredentialStopsTheCounting($suite);
    aProcessThatLivesPoolsAsItWorks($suite);
    aContextKeyThatIsAnEndUserIsNeverReportedUnlessAskedFor($suite);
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
    // Names are only gathered when the application asked for them.
    $counts = new Counts(microtime(true) * 1000, names: true);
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
    $suite->check(str_contains($sent, 'xrun_3'), 'and which run of the experiment it happened in');
}

/**
 * A report can be held for a day. Without the run named, Ropia could only file
 * it against whichever experiment is live when it lands.
 */
function anAssignmentWithNoRunIsNotReported(Suite $suite): void
{
    $asked = reporterFor($suite, recordExperimentAssignments: true, runId: '');
    $asked->observe('one-tap', new FlagResult(true, Reason::EXPERIMENT, null, 'variant-b'), 1.0, ['userId' => 'u_8831']);
    $asked->report(whatever: true);
    $sent = lastBatchSent($asked);

    $suite->check(!str_contains($sent, 'u_8831'), 'an assignment Ropia could not attribute is not reported at all');
    $suite->check(str_contains($sent, 'one-tap'), 'though what was evaluated is still counted');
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

/**
 * A context key is a name to whoever wrote it and an identifier to whoever
 * reads it. Nothing can tell the two apart by looking, and counting how often
 * one is seen does not either: a single request checking fifty flags carries
 * one context fifty times. So no name is gathered at all unless the
 * application asked for it.
 */
function aContextKeyThatIsAnEndUserIsNeverReportedUnlessAskedFor(Suite $suite): void
{
    $context = ['country' => 'GH', 'members' => ['alice@example.com' => true]];

    // One request, fifty flags, one context: as often seen as anything can be.
    $byDefault = new Counts(microtime(true) * 1000);
    for ($i = 0; $i < 50; $i++) {
        $byDefault->record("flag-$i", new FlagResult(true, Reason::ELIGIBLE), 1.0, $context);
    }
    $reported = $byDefault->reported();
    $suite->same([], $reported['attributes'], 'no attribute name is gathered unless it was asked for');
    $suite->check(
        !str_contains((string) json_encode($reported), '@example.com'),
        'an end user reached Ropia through an attribute name'
    );
    $suite->same(50, count($reported['evaluations']), 'the evaluations are still counted');
    // contextCount is the denominator the console divides an attribute's
    // sightings by, not a count of evaluations. Nothing was sampled, so it is
    // nothing: counting here would report an attribute nobody gathered as
    // carried by a share of traffic.
    $suite->same(0, $reported['contextCount'], 'and no context counts towards an attribute sample that was never taken');

    // Asked for: the application gets what it turned on, keys and all.
    $askedFor = new Counts(microtime(true) * 1000, names: true);
    $askedFor->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, $context);
    $names = array_column($askedFor->reported()['attributes'], 'key');
    sort($names);
    $suite->same(['country', 'members.alice@example.com'], $names, 'and gets every name once it has');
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

/** A worker stopped mid-write must not leave the pool empty for everyone else. */
function aReaderNeverSeesAHalfWrittenPool(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $counts = new Counts(microtime(true) * 1000, version: 3);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $pool->add($counts);

    // Rewritten many times while another process reads it throughout.
    $reader = new PooledCounts($directory, 'production');
    $empty = 0;
    for ($i = 0; $i < 50; $i++) {
        $more = new Counts(microtime(true) * 1000, version: 3);
        $more->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
        $pool->add($more);
        if ($reader->since() === null) {
            $empty++;
        }
    }

    $suite->same(0, $empty, 'the pool is replaced, never emptied and filled again');
}

/**
 * A pool written by an SDK from before this one belongs to that SDK. Draining
 * it would mean both generations offering the same evaluations under
 * different ids while a rolling deploy has them running side by side, and
 * Ropia counts an id once, not an evaluation once.
 */
function anOlderSdksPoolIsLeftToIt(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $older = new Counts(1000.0);
    $older->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $held = $older->held();
    unset($held['version']);
    file_put_contents($directory . '/production.counts', serialize($held));

    $suite->same(null, $pool->since(), 'the older pool is not a reason for this SDK to report');

    $now = microtime(true) * 1000;
    $pool->readyForSending($now, static fn (Counts $c): array => Batch::of($c, $now, $c->version));
    $suite->same([], $pool->outstandingDue($now), 'and nothing of it is taken');
    $suite->check(filesize($directory . '/production.counts') > 0, 'its file is left exactly as its own SDK will find it');
}
