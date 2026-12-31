<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\App;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\Snapshot;
use Ropia\FlagResult;
use Ropia\Options;
use Ropia\Reason;
use Ropia\Ropia;
use Ropia\Ruleset\Document;
use Ropia\Telemetry\Counts;
use Ropia\Telemetry\Goals;
use Ropia\Telemetry\PooledCounts;
use Ropia\Telemetry\Sender;
use Ropia\Telemetry\Sending;

function tracking(Suite $suite): void
{
    $suite->group('experiment goals');
    aGoalIsFiledAgainstEachExperimentThatMeasuresIt($suite);
    noGoalIsSentUntilAskedFor($suite);
    aPoolKeepsTheLatestTimeForEachPerson($suite);
    aBusyPoolSendsEarly($suite);
    anOlderVersionCannotDropAGoal($suite);
}

function clientMeasuring(FakeRopia $ropia, bool $recordExperimentAssignments): Ropia
{
    $flags = [];
    foreach (
        [
            ['exposureUnit' => 'session_id', 'goal' => 'signed-up', 'runId' => 'xrun_headline'],
            ['exposureUnit' => 'user_id', 'goal' => 'signed-up', 'runId' => 'xrun_users'],
            ['exposureUnit' => 'session_id', 'goal' => 'paid', 'runId' => 'xrun_other_goal'],
            ['exposureUnit' => 'session_id', 'runId' => 'xrun_no_goal'],
            ['exposureUnit' => 'session_id', 'goal' => 'signed-up'],
        ] as $i => $experiment
    ) {
        $flags[] = Canonical::flag("flag-$i", ['enabled' => true, 'experiment' => $experiment + ['variants' => [
            ['id' => 'control', 'trafficPercent' => 50],
            ['id' => 'variant-b', 'trafficPercent' => 50],
        ]]]);
    }
    $store = new FileStore(scratch(), 'production');
    $store->write(new Snapshot(Document::parse(Canonical::document(['flags' => $flags])), microtime(true)));

    return new Ropia(new Options(
        clientId: 'id',
        clientSecret: 'secret',
        app: new App(name: 'harbour-api'),
        baseUrl: ROPIA,
        store: $store,
        recordExperimentAssignments: $recordExperimentAssignments,
    ), $ropia);
}

function aGoalIsFiledAgainstEachExperimentThatMeasuresIt(Suite $suite): void
{
    $server = new FakeRopia();
    $ropia = clientMeasuring($server, recordExperimentAssignments: true);
    $ropia->track('signed-up', ['sessionId' => 'too-early']);
    $ropia->connect();
    $ropia->track('signed-up', ['sessionId' => 'ses_1']);
    $ropia->track('signed-up', ['sessionId' => 'ses_1']);
    $ropia->track('signed-up', ['sessionId' => 'ses_2', 'userId' => 'usr_2']);
    $ropia->track('nobody-measures-this', ['sessionId' => 'ses_3']);
    $ropia->track('', ['sessionId' => 'ses_3']);
    $ropia->track('signed-up', []);
    $ropia->track('signed-up', ['sessionId' => str_repeat('s', 201)]);
    $ropia->flush();

    $batch = json_decode($server->posted[TELEMETRY] ?? '{}', true);
    $suite->same([], $batch['evaluations'] ?? null, 'goals are sent when nothing was evaluated');
    $goals = $batch['goals'] ?? [];
    $suite->same(
        ['xrun_headline ses_1', 'xrun_headline ses_2', 'xrun_users usr_2'],
        array_map(static fn (array $goal): string => $goal['runId'] . ' ' . $goal['subjectId'], $goals),
        'once for each person, in each running experiment that measures the goal',
    );
    $suite->check(abs(strtotime($goals[0]['reachedAt'] ?? '') - time()) < 10, 'with when it happened');
}

function noGoalIsSentUntilAskedFor(Suite $suite): void
{
    $server = new FakeRopia();
    $ropia = clientMeasuring($server, recordExperimentAssignments: false);
    $ropia->connect();
    $ropia->isOn('flag-0', ['sessionId' => 'ses_1']);
    $ropia->track('signed-up', ['sessionId' => 'ses_1']);
    $ropia->flush();
    $sent = $server->posted[TELEMETRY] ?? '';
    $suite->check(str_contains($sent, 'flag-0'), 'a flag is counted without recording assignments');
    $suite->check(!str_contains($sent, 'ses_1') && !str_contains($sent, 'goals'), 'and no goal or id is sent');
}

function aPoolKeepsTheLatestTimeForEachPerson(Suite $suite): void
{
    $now = microtime(true) * 1000;
    $pooled = new PooledCounts(scratch(), 'production');
    foreach ([$now - 1_000, $now, $now - 5_000] as $at) {
        $worker = new Counts($now);
        $worker->reach('signed-up', 'xrun_1', 'ses_1', $at);
        $pooled->add($worker);
    }
    $busy = new Counts($now);
    $busy->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $pooled->add($busy);
    $goals = $pooled->take($now)[0]->reported()['goals'];
    $suite->same(1, count($goals), 'one person in three workers is one record');
    $latest = new Goals();
    $latest->add('signed-up', 'xrun_1', 'ses_1', $now);
    $suite->same($latest->reported(), $goals, 'with the latest time any of them saw');
}

function aBusyPoolSendsEarly(Suite $suite): void
{
    $now = microtime(true) * 1000;
    $pooled = new PooledCounts(scratch(), 'production');
    $sending = new Sending((new \ReflectionClass(Sender::class))->newInstanceWithoutConstructor(), $pooled);
    $worker = static function (int $from, int $to) use ($now, $pooled): void {
        $counts = new Counts($now);
        for ($i = $from; $i < $to; $i++) {
            $counts->reach('signed-up', 'xrun_1', 'ses_' . $i, $now);
        }
        $pooled->add($counts);
    };
    $worker(0, 4_000);
    $suite->check(!$sending->isDue($now), 'a pool with room waits for its time');
    $worker(4_000, 5_000);
    $other = new Counts($now, version: 2);
    $other->reach('signed-up', 'xrun_1', 'ses_1', $now);
    $pooled->add($other);
    $suite->check($sending->isDue($now), 'a nearly full one does not, whatever is added after');
    $pooled->readyForSending($now, static fn (): array => ['batchId' => 'one']);
    $pooled->dropOutstanding('one');
    $worker(5_000, 5_001);
    $suite->check(!$sending->isDue($now), 'and waits again once it is empty');
}

function anOlderVersionCannotDropAGoal(Suite $suite): void
{
    $now = microtime(true) * 1000;
    $directory = scratch();
    $pooled = new PooledCounts($directory, 'production');
    $worker = new Counts($now);
    $worker->reach('signed-up', 'xrun_1', 'ses_1', $now);
    $pooled->add($worker);
    // 0.2.0 writes the file it knows without the goals it found there.
    $older = serialize(['since' => $now, 'versions' => []]);
    file_put_contents($directory . '/production.counts2', $older);
    $kept = $pooled->take($now)[0] ?? new Counts($now);
    $suite->same(1, count($kept->reported()['goals']), 'a goal survives a 0.2.0 worker beside it');
    $suite->same($older, file_get_contents($directory . '/production.counts2'), 'and what 0.2.0 counted is left to it');
}
