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
 * Covers what never leaves the process. No context value, no user id and no
 * target id is ever reported, and the two things that can carry a person are
 * off until the application asks for them.
 */
function privacy(Suite $suite): void
{
    $suite->group('telemetry');
    noContextValueIsEverKept($suite);
    exposuresAreOffUntilAskedFor($suite);
    anAssignmentWithNoRunIsNotReported($suite);
    aContextKeyThatIsAnEndUserIsNeverReportedUnlessAskedFor($suite);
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
