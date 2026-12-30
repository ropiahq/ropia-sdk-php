<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Connection;
use Ropia\Delivery\Listener;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Snapshot;
use Ropia\Delivery\Stream;
use Ropia\Delivery\StreamedRuleset;
use Ropia\Ruleset\Document;

/** Covers opening a stream, and giving up on one that is not working. */
function connecting(Suite $suite): void
{
    $suite->group('connecting');
    aStreamRopiaRefusesIsReported($suite);
    somethingThatIsNotAStreamIsRefused($suite);
    aSilentStreamIsGivenUpOn($suite);
    listeningForNoTimeStillTakesATurn($suite);
    aRopiaThatNeverAnswersIsSaidPlainly($suite);
    aConnectThatBuysNothingSaysWhy($suite);
    connectingComesBackWhenTheRulesArrive($suite);
}

/** A credential Ropia will not accept is said plainly, in Ropia's own words. */
function aStreamRopiaRefusesIsReported(Suite $suite): void
{
    $refused = new FakeStream(401, '{"error":{"code":"INVALID_CREDENTIAL","message":"This Client Secret is not right."}}', 'application/json');
    $stream = streamOf(new MemoryStore(), $refused);

    $failure = failureFrom(static fn () => $stream->open());
    $suite->same('INVALID_CREDENTIAL', $failure?->code(), 'the refusal keeps Ropia\'s own code');
    $suite->same('This Client Secret is not right.', $failure?->getMessage(), 'and its own words');
    $suite->check($failure?->fatal === true, 'and a credential Ropia refuses is not worth retrying');
}
/** Something answering on that address that is not Ropia must not be read as a ruleset. */
function somethingThatIsNotAStreamIsRefused(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), new FakeStream(200, 'hello', 'text/html'));

    $suite->same('PROTOCOL', failureFrom(static fn () => $stream->open())?->code(), 'an answer that is not a stream is refused');
}
/** A connection that is still open but says nothing is not a stream any more. */
function aSilentStreamIsGivenUpOn(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), new FakeStream(), idleTimeoutMs: 1);
    $stream->open();
    usleep(3000);

    $suite->same('STREAM_IDLE', failureFrom(static fn () => $stream->pump(0.0))?->code(), 'a stream that goes quiet is given up on');
}

/**
 * A worker calls `listen(0.0)` between jobs to take in whatever has arrived.
 * Asking for no time must still take a turn, or that loop would quietly never
 * see a kill switch.
 */
function listeningForNoTimeStillTakesATurn(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->stream = (new FakeStream())->willSend("event: ruleset-current\ndata: {}\n\n");
    $settings = settingsFor(new MemoryStore(), updates: 'stream');
    $published = new Published($settings, $ropia);
    $listener = new Listener(
        $settings,
        new Stream($settings, $ropia, new StreamedRuleset($settings, $published, new Poll($settings, $ropia, $published))),
    );

    $listener->listen(0.0);
    $suite->same(1, $ropia->timesAsked('STREAM ' . $settings->streamUrl), 'asking for no time still opens the stream');
    $listener->listen(0.0);
    $suite->check($listener->connected(), 'and the next turn reads from it');
}

/**
 * A Ropia that never answers has no status to report. "Ropia answered 0"
 * would tell whoever reads the log nothing about what to do next.
 */
function aRopiaThatNeverAnswersIsSaidPlainly(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), new FakeStream(0, '', ''));

    $failure = failureFrom(static fn () => $stream->open());
    $suite->same('NETWORK', $failure?->code(), 'a stream that got no answer is a network failure');
    $suite->check(
        str_contains($failure?->getMessage() ?? '', 'could not be reached'),
        'said in words an operator can act on',
    );
    $suite->check(
        !str_contains($failure?->getMessage() ?? '', 'answered 0'),
        'and never as a status nobody sent',
    );
}

/**
 * A stream can open and then say nothing at all. connect() answers false for
 * that like any other failure, and a false with no error behind it leaves the
 * caller with nothing to log.
 */
function aConnectThatBuysNothingSaysWhy(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->stream = new FakeStream();
    $connection = new Connection(
        settingsFor(new MemoryStore(), updates: 'stream', connectTimeoutMs: 10),
        $ropia,
    );

    $suite->check(!$connection->connect(), 'a stream that opens and says nothing holds no ruleset');
    $suite->same('NETWORK', $connection->status()->lastError?->code(), 'and the false says why');
    $suite->check($connection->status()->lastError?->fatal === false, 'without giving up on Ropia');
    $suite->check(!$connection->status()->connected, 'and an open stream that delivered nothing is not connected');
}

function connectingComesBackWhenTheRulesArrive(Suite $suite): void
{
    foreach (['nothing held before' => 0, 'older rules in the store' => 1] as $before => $held) {
        $store = new MemoryStore();
        if ($held > 0) {
            $store->write(new Snapshot(Document::parse(Canonical::document(version: $held)), microtime(true)));
        }
        $ropia = new FakeRopia();
        $ropia->stream = (new FakeStream())->willSend("retry: 3000\n\n", "event: ruleset\ndata: " . Canonical::document(version: 2) . "\n\n");
        $connection = new Connection(settingsFor($store, updates: 'stream', connectTimeoutMs: 2_000), $ropia);
        $started = microtime(true);
        $suite->check($connection->connect(), "connecting succeeds with $before");
        $suite->same(2, $connection->status()->version, 'with the rules Ropia just sent');
        $suite->check(microtime(true) - $started < 1.0, 'and does not wait out the timeout');
        $connection->close();
    }
}
