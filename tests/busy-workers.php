<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Connection;
use Ropia\Delivery\Checked;
use Ropia\Delivery\MemoryStore;

function busyWorkers(Suite $suite): void
{
    $suite->group('busy workers');
    aBusyWorkerCatchesUp($suite);
    anOutageDoesNotSlowEveryJob($suite);
}

function aBusyWorkerCatchesUp(Suite $suite): void
{
    foreach (["event: reconnect\ndata: {\"afterMs\":0}\n\n", null] as $end) {
        aWorkerWhoseStreamEnded($suite, $end);
    }
}

function aWorkerWhoseStreamEnded(Suite $suite, ?string $end): void
{
    $ropia = new FakeRopia();
    $old = word(3, -10 * MINUTE);
    $ropia->stream = (new FakeStream(headers: [Checked::HEADER => $old]))->willSend(
        "event: ruleset\ndata: " . switches() . "\n\n",
        '',
        beat(3, $old),
        beat(3, $old),
        beat(3, $old),
        $end,
    );
    $connection = new Connection(settingsFor(new MemoryStore(), updates: 'stream'), $ropia);
    $connection->connect();
    $suite->check($connection->rulesAgeMs() >= 10 * MINUTE, 'the rules are old before the next job');
    $ropia->stream = (new FakeStream(headers: [Checked::HEADER => word(3)]))->willSend('', '', "event: ruleset\ndata: " . switches() . "\n\n");
    $connection->connect();
    $suite->check($connection->rulesAgeMs() < MINUTE, 'and fresh when it begins, with Ropia there to ask');
}

function anOutageDoesNotSlowEveryJob(Suite $suite): void
{
    $outages = [
        'refuses' => null,
        'says nothing' => new FakeStream(),
        'asks for a long wait' => (new FakeStream())
            ->willSend("event: reconnect\ndata: {\"afterMs\":30000}\n\n"),
    ];
    foreach ($outages as $what => $stream) {
        $ropia = new FakeRopia();
        $ropia->stream = $stream;
        $down = new Connection(settingsFor(storeAged(MINUTE), updates: 'stream', connectTimeoutMs: 300), $ropia);
        $down->connect();
        $started = microtime(true);
        for ($job = 0; $job < 10; $job++) {
            $down->connect();
        }
        $suite->check(microtime(true) - $started < 1.0, "a Ropia that $what is not waited for by every job");
    }
}
