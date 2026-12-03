<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Http;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Snapshot;
use Ropia\Ruleset\Document;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Reply;
use Ropia\Delivery\Store;
use Ropia\Delivery\Stream;
use Ropia\Delivery\StreamedRuleset;
use Ropia\RopiaError;

/** Covers holding a stream open and what Ropia sends down it. */
function streaming(Suite $suite): void
{
    $suite->group('stream');
    aRulesetArrivesDownTheStream($suite);
    aPatchIsAppliedToTheVersionHeld($suite);
    aPatchOntoAVersionNotHeldStartsAgain($suite);
    aStreamThatKeepsNamingANewerVersionIsReopened($suite);
    aRevokedCredentialStopsTheSdk($suite);
    aMovedCredentialStartsAgain($suite);
    ropiaCanAskToBeReconnected($suite);
    aHealthyStreamStopsTheWorkersPolling($suite);
    aChangeDoesNotWaitBehindAProof($suite);
    whatThePatchesBuiltIsProvedAgainstWhatWasPublished($suite);
    anIgnoredRulesetDoesNotPostponeTheProof($suite);
    aPatchFromAnotherDocumentReopensRatherThanEscaping($suite);
    aMalformedBaseChecksumIsRefused($suite);
    aFrameBehindOneThatRaisesIsNotLost($suite);
    correctingALocalSnapshotDoesNotRollBackTheStore($suite);
    aMovedCredentialTakesItsNewEnvironment($suite);
    aParsedFrameIsServicedBeforeAnotherRead($suite);
    theTailOfADeadStreamIsNotAppliedToTheNextOne($suite);
    aCallWithNoTimeToSpendStartsNoProof($suite);
    aHeartbeatBeforeAProofIsDueDoesNotQualifyIt($suite);
    aWriteWorkedOutFromSomethingElseIsRefused($suite);
    anUnprovenancedWriteCannotMoveEnvironment($suite);
    aRefusedWriteIsReconciledSoReadersCatchUp($suite);
    aPatchResultIsNeverWrittenOverAPeersCorrection($suite);
    aFailedReconnectDoesNotRestoreTheOldResumeId($suite);
    aStreamCannotWriteAnotherBindingsRules($suite);
    anOldStreamCannotKeepAnotherBindingsFileLookingCurrent($suite);
    aWriteThatCouldNotLandReportsNothing($suite);
    aSettledConnectionCannotCrossLater($suite);
    aReconnectStartsFromAWholeRuleset($suite);
    nothingIsConfirmedOnAVersionAlone($suite);
    aPollerAsksNothingItCannotCheck($suite);
}

/** The whole point of a stream: a new ruleset reaches this process at once. */
function aRulesetArrivesDownTheStream(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $stream = streamOf($store, (new FakeStream())->willSend("event: ruleset\ndata: $document\n\n"));

    $stream->open();
    $suite->same(null, $stream->pump(0.0), 'the stream stays open');
    $suite->same(5, $stream->held()?->version(), 'and the ruleset it carried is held');
    $suite->same(5, $store->read()?->version(), 'and written where every worker reads');
}

/** Most changes are small, so Ropia sends the change rather than the document. */
function aPatchIsAppliedToTheVersionHeld(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $patch = (string) json_encode([
        'base' => 5,
        'checksum' => 'sha256:' . str_repeat('b', 64),
        'flags' => ['remove' => [], 'set' => [Canonical::flag('harbour-map', ['enabled' => false])]],
        'publishedAt' => '2026-11-04T12:00:00.000Z',
        'version' => 6,
    ]);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        "event: ruleset-patch\ndata: $patch\n\n",
    ));

    $stream->open();
    $stream->pump(0.0);
    $suite->same(null, $stream->pump(0.0), 'a patch keeps the stream open');
    $suite->same(6, $stream->held()?->version(), 'and moves the ruleset to the version it makes');
    $suite->check(
        ($stream->held()?->document['flags'][0]['enabled'] ?? null) === false,
        'and the change is in the ruleset answering evaluations',
    );
}

/** A patch onto a version this process never held cannot be applied to anything. */
function aPatchOntoAVersionNotHeldStartsAgain(Suite $suite): void
{
    $patch = (string) json_encode([
        'base' => 41,
        'checksum' => 'sha256:' . str_repeat('c', 64),
        'publishedAt' => '2026-11-04T12:00:00.000Z',
        'version' => 42,
    ]);
    $stream = streamOf(new MemoryStore(), (new FakeStream())->willSend("event: ruleset-patch\ndata: $patch\n\n"));

    $stream->open();
    $suite->same(0, $stream->pump(0.0), 'the stream is reopened at once to ask for a whole document');
}

/** Ropia saying a newer version exists, while sending none, means this stream has gone wrong. */
function aStreamThatKeepsNamingANewerVersionIsReopened(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), (new FakeStream())->willSend(
        "event: heartbeat\ndata: {\"version\":9}\n\n",
        "event: heartbeat\ndata: {\"version\":9}\n\n",
    ));

    $stream->open();
    $suite->same(null, $stream->pump(0.0), 'one heartbeat naming a newer version is let pass');
    $suite->same(0, $stream->pump(0.0), 'twice in a row reopens the stream');
}

/** A credential that has been taken away cannot be retried into working. */
function aRevokedCredentialStopsTheSdk(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), (new FakeStream())->willSend(
        "event: credential-revoked\ndata: {\"reason\":\"deleted\"}\n\n",
    ));
    $stream->open();

    $failure = failureFrom(static fn () => $stream->pump(0.0));
    $suite->same('CREDENTIAL_REVOKED', $failure?->code(), 'a revoked credential is reported');
    $suite->check($failure?->fatal === true, 'and the SDK is told that retrying cannot help');
    $suite->check(
        str_contains($failure?->getMessage() ?? '', 'deleted'),
        'and the message says what Ropia said about it',
    );
}

/** A credential moved to another environment reads a different ruleset, whose versions start again. */
function aMovedCredentialStartsAgain(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(version: 5);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        "event: credential-revoked\ndata: {\"reason\":\"environment-changed\"}\n\n",
    ));

    $stream->open();
    $stream->pump(0.0);
    $suite->same(0, $stream->pump(0.0), 'the stream is reopened rather than given up on');
}

/** Ropia moves processes off a server it is about to stop. */
function ropiaCanAskToBeReconnected(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), (new FakeStream())->willSend("event: reconnect\ndata: {\"afterMs\":250}\n\n"));
    $stream->open();

    $suite->same(250, $stream->pump(0.0), 'the stream is reopened after the wait Ropia asked for');
}



/** A stream wired to a Ropia that sends what a test wrote for it. */
function streamOf(Store $store, FakeStream $sending, int $idleTimeoutMs = 45_000): Stream
{
    return streamServedBy($store, $sending, new FakeRopia(), $idleTimeoutMs);
}

/**
 * The same, with the Ropia behind it handed in, for a test that has to say
 * what the delivery lookup and the published ruleset answer.
 */
function streamServedBy(Store $store, FakeStream $sending, FakeRopia $ropia, int $idleTimeoutMs = 45_000): Stream
{
    $settings = settingsFor($store, updates: 'stream', idleTimeoutMs: $idleTimeoutMs);
    $ropia->stream = $sending;
    $published = new Published($settings, $ropia);

    return new Stream($settings, $ropia, new StreamedRuleset($settings, $published, new Poll($settings, $ropia, $published)));
}

/**
 * A stream that is healthy is continuous proof that the version held is still
 * the newest. Without that, the workers beside a sync command would poll for a
 * ruleset it already has.
 */
function aHealthyStreamStopsTheWorkersPolling(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(version: 5);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        "event: heartbeat\ndata: {\"version\":5}\n\n",
    ));

    $stream->open();
    $stream->pump(0.0);
    $confirmedOnArrival = $store->read()?->confirmedAt ?? 0.0;
    usleep(2000);
    $suite->same(null, $stream->pump(0.0), 'a heartbeat naming the version held keeps the stream open');
    $suite->check(
        ($store->read()?->confirmedAt ?? 0.0) > $confirmedOnArrival,
        'and records that the ruleset held is still the newest',
    );
    $suite->same(5, $store->read()?->version(), 'without writing the document again');
}

/**
 * Builds a chain of patches, each onto the one before it, as Ropia sends them.
 *
 * @param string $from The document the chain starts from, as text.
 * @param int $count How many patches to build.
 * @param callable(int): bool $enabled What the flag says at each version.
 * @return list<string> The stream frames carrying them.
 */
function patchChain(string $from, int $count, callable $enabled): array
{
    /** @var array<string, mixed> $document */
    $document = (array) json_decode($from, true);
    $held = (string) $document['checksum'];
    $version = (int) $document['version'];
    $frames = [];
    for ($i = 0; $i < $count; $i++) {
        $version++;
        $checksum = 'sha256:' . str_pad((string) $version, 64, '0', STR_PAD_LEFT);
        $patch = (string) json_encode([
            'base' => $version - 1,
            'baseChecksum' => $held,
            'checksum' => $checksum,
            'flags' => ['remove' => [], 'set' => [Canonical::flag('harbour-map', ['enabled' => $enabled($version)])]],
            'publishedAt' => '2026-11-04T12:00:00.000Z',
            'version' => $version,
        ]);
        $held = $checksum;
        $frames[] = "event: ruleset-patch\ndata: $patch\n\n";
    }

    return $frames;
}

/**
 * Proving reaches the network twice. Nothing arriving down the stream may wait
 * behind it, because a kill switch is one of the things that arrives.
 */
function aChangeDoesNotWaitBehindAProof(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $frames = patchChain($document, 21, static fn (int $version): bool => true);
    $ropia = new FakeRopia();
    $stream = streamServedBy($store, (new FakeStream())->willSend("event: ruleset\ndata: $document\n\n", ...$frames), $ropia);

    $stream->open();
    for ($i = 0; $i <= 21; $i++) {
        $stream->pump(0.0);
    }

    $suite->same(26, $stream->held()?->version(), 'every change was taken, including the one after the twentieth');
    $suite->same(0, $ropia->timesAsked(settingsFor($store)->deliveryUrl), 'nothing was asked of the network on the stream thread');
}

/** The whole reason patches are allowed: what they build is checked against the published ruleset. */
function whatThePatchesBuiltIsProvedAgainstWhatWasPublished(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    // The twentieth patch turns the flag off. Ropia published it on.
    $frames = patchChain($document, 20, static fn (int $version): bool => $version !== 25);
    $settings = settingsFor($store);
    $truth = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 25);
    $ropia = new FakeRopia();
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        ...$frames,
        ...["event: heartbeat\ndata: {\"version\":25}\n\n"],
    ), $ropia);
    $ropia->willAnswer($settings->deliveryUrl, new Reply(200, (string) json_encode([
        'version' => 25, 'documentUrl' => 'https://cdn.example/v25.json', 'pointerUrl' => null, 'pointerMaxAgeSeconds' => 5,
    ])));
    $ropia->willAnswer('https://cdn.example/v25.json', new Reply(200, $truth));

    $stream->open();
    for ($i = 0; $i <= 20; $i++) {
        $stream->pump(0.0);
    }
    $suite->check(($stream->held()?->document['flags'][0]['enabled'] ?? null) === false, 'the patches built something of their own');

    $raised = null;
    try {
        // With time to spend: proving reaches the network, and a call asking
        // only for what has already arrived leaves it owed.
        $stream->pump(0.5);
    } catch (RopiaError $error) {
        $raised = $error;
    }
    $suite->same('RULESET_DIVERGED', $raised?->code(), 'the difference is said out loud');
    $suite->check(
        ($stream->held()?->document['flags'][0]['enabled'] ?? null) === true,
        'and what Ropia published is what answers evaluations now',
    );
}

/** A ruleset that was ignored proves nothing about the rules that are answering. */
function anIgnoredRulesetDoesNotPostponeTheProof(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $frames = patchChain($document, 20, static fn (int $version): bool => $version !== 25);
    $stale = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 2);
    $settings = settingsFor($store);
    $truth = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 25);
    $ropia = new FakeRopia();
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        ...array_slice($frames, 0, 19),
        // An older whole ruleset, which cannot replace what is held.
        ...["event: ruleset\ndata: $stale\n\n"],
        ...array_slice($frames, 19),
        ...["event: heartbeat\ndata: {\"version\":25}\n\n"],
    ), $ropia);
    $ropia->willAnswer($settings->deliveryUrl, new Reply(200, (string) json_encode([
        'version' => 25, 'documentUrl' => 'https://cdn.example/v25.json', 'pointerUrl' => null, 'pointerMaxAgeSeconds' => 5,
    ])));
    $ropia->willAnswer('https://cdn.example/v25.json', new Reply(200, $truth));

    $stream->open();
    for ($i = 0; $i <= 21; $i++) {
        $stream->pump(0.0);
    }
    $suite->same(25, $stream->held()?->version(), 'the older ruleset was ignored');

    $raised = null;
    try {
        $stream->pump(0.5);
    } catch (RopiaError $error) {
        $raised = $error;
    }
    $suite->same('RULESET_DIVERGED', $raised?->code(), 'and did not start the count towards the proof again');
}

/** A patch this process cannot apply must not end the process reading the stream. */
function aPatchFromAnotherDocumentReopensRatherThanEscaping(Suite $suite): void
{
    $store = new MemoryStore();
    $seed = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $patch = (string) json_encode([
        'base' => 5, 'version' => 6, 'checksum' => 'sha256:' . str_repeat('a', 64),
        'baseChecksum' => 'sha256:' . str_repeat('b', 64), 'publishedAt' => '2026-12-02T00:00:00.000Z',
    ]);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $seed\n\n",
        "event: ruleset-patch\ndata: $patch\n\n",
    ));

    $stream->open();
    $stream->pump(0.0);
    $suite->same(0, $stream->pump(0.0), 'the stream is reopened to ask for a whole ruleset');
    $suite->same(5, $stream->held()?->version(), 'and what was held still answers');
}

/** A patch that names its base in a form this SDK cannot read is not a patch it can check. */
function aMalformedBaseChecksumIsRefused(Suite $suite): void
{
    $store = new MemoryStore();
    $seed = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $patch = (string) json_encode([
        'base' => 5, 'version' => 6, 'checksum' => 'sha256:' . str_repeat('a', 64),
        'baseChecksum' => 42, 'publishedAt' => '2026-12-02T00:00:00.000Z',
    ]);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $seed\n\n",
        "event: ruleset-patch\ndata: $patch\n\n",
    ));

    $stream->open();
    $stream->pump(0.0);
    $stream->pump(0.0);
    $suite->same(5, $stream->held()?->version(), 'a base checksum that is not a checksum is refused');
}

/** One read can carry several frames. Acting on one must not lose the rest. */
function aFrameBehindOneThatRaisesIsNotLost(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $frames = patchChain($document, 20, static fn (int $version): bool => $version !== 25);
    $settings = settingsFor($store);
    $ropia = new FakeRopia();
    $truth = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 25);
    // The heartbeat makes a proof due; the whole v26 shares the same read.
    $together = "event: heartbeat\ndata: {\"version\":25}\n\n"
        . 'event: ruleset' . "\ndata: " . Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 26) . "\n\n";
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        ...$frames,
        ...[$together],
    ), $ropia);
    $ropia->willAnswer($settings->deliveryUrl, new Reply(200, (string) json_encode(['documentUrl' => 'https://cdn.example/v25.json'])));
    $ropia->willAnswer('https://cdn.example/v25.json', new Reply(200, $truth));

    $stream->open();
    for ($i = 0; $i <= 21; $i++) {
        $stream->pump(0.0);
    }
    $suite->same(26, $stream->held()?->version(), 'the ruleset sharing a read with the heartbeat is in use');
}

/** Two processes write to one store. Correcting a local copy must not undo a newer one. */
function correctingALocalSnapshotDoesNotRollBackTheStore(Suite $suite): void
{
    $store = new FileStore(scratch(), 'production');
    $store->write(new Snapshot(Document::parse(Canonical::document(version: 26)), microtime(true), null));
    $store->write(new Snapshot(Document::parse(Canonical::document(version: 25)), microtime(true), null));

    $suite->same(26, $store->read()?->version(), 'an older ruleset never replaces a newer one in the shared store');
}

/** A credential that moves reads another environment, whose versions start again from one. */
function aMovedCredentialTakesItsNewEnvironment(Suite $suite): void
{
    $store = new MemoryStore();
    $production = Canonical::document(['environmentKey' => 'production'], version: 5);
    $next = Canonical::document(['environmentKey' => 'development'], version: 1);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $production\n\n",
        "event: credential-revoked\ndata: {\"reason\":\"environment-changed\"}\n\n",
    ));
    $stream->open();
    $stream->pump(0.0);
    $suite->same(0, $stream->pump(0.0), 'the stream is reopened for the new environment');

    $moved = streamOf($store, (new FakeStream())->willSend("event: ruleset\ndata: $next\n\n"));
    $moved->open();
    $moved->pump(0.0);
    $suite->same('development', $moved->held()?->environmentKey(), 'the new environment answers');
    $suite->same(1, $moved->held()?->version(), 'from its own first version');
}

/** A frame already parsed must be acted on before the socket is read again. */
function aParsedFrameIsServicedBeforeAnotherRead(Suite $suite): void
{
    $store = new MemoryStore();
    $five = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $six = Canonical::document(['flags' => [Canonical::flag('harbour-map', ['enabled' => false])]], version: 6);
    // Both in one read, then nothing.
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $five\n\nevent: ruleset\ndata: $six\n\n",
        '',
    ));

    $stream->open();
    $stream->pump(0.0);
    $stream->pump(0.0);
    $suite->same(6, $stream->held()?->version(), 'the second ruleset is not left waiting behind an empty read');
}

/** A parsed frame belongs to the connection that carried it, and dies with it. */
function theTailOfADeadStreamIsNotAppliedToTheNextOne(Suite $suite): void
{
    $store = new MemoryStore();
    $seven = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 7);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: reconnect\ndata: {\"afterMs\":0}\n\nevent: ruleset\ndata: $seven\n\n",
    ));

    $stream->open();
    $suite->same(0, (int) $stream->pump(0.0), 'the reconnect ends this stream');
    $stream->close();
    $suite->same(null, $stream->held()?->version(), 'and the frame behind it is not carried onto the next one');
}

/** Proving reaches the network twice. A caller asking only for what has arrived must not pay for it. */
function aCallWithNoTimeToSpendStartsNoProof(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $frames = patchChain($document, 20, static fn (): bool => true);
    $settings = settingsFor($store);
    $ropia = new FakeRopia();
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        ...$frames,
        ...["event: heartbeat\ndata: {\"version\":25}\n\n"],
    ), $ropia);
    $ropia->willAnswer($settings->deliveryUrl, new Reply(200, (string) json_encode(['documentUrl' => 'https://cdn.example/v25.json'])));
    $ropia->willAnswer('https://cdn.example/v25.json', new Reply(200, Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 25)));

    $stream->open();
    for ($i = 0; $i <= 21; $i++) {
        $stream->pump(0.0);
    }
    $suite->same(0, $ropia->timesAsked($settings->deliveryUrl), 'a zero-time call leaves the proof owed');

    $stream->pump(0.5);
    $suite->same(1, $ropia->timesAsked($settings->deliveryUrl), 'and a call with time to spend takes it');
}

/** A heartbeat seen before anything was owed is not a quiet moment for a later proof. */
function aHeartbeatBeforeAProofIsDueDoesNotQualifyIt(Suite $suite): void
{
    $store = new MemoryStore();
    $document = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $settings = settingsFor($store);
    $ropia = new FakeRopia();
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $document\n\n",
        ...["event: heartbeat\ndata: {\"version\":5}\n\n"],
        ...patchChain($document, 20, static fn (): bool => true),
    ), $ropia);

    $stream->open();
    for ($i = 0; $i <= 22; $i++) {
        $stream->pump(0.5);
    }
    $suite->same(0, $ropia->timesAsked($settings->deliveryUrl), 'the heartbeat came before the proof existed');
}

/** A worker that started from an older ruleset must not land on top of a newer one. */
function aWriteWorkedOutFromSomethingElseIsRefused(Suite $suite): void
{
    $store = new FileStore(scratch(), 'shared');
    $store->replace(new Snapshot(Document::parse(Canonical::document(version: 5)), microtime(true), null), null);
    $five = $store->read();
    $store->replace(new Snapshot(Document::parse(Canonical::document(version: 6)), microtime(true), null), $five?->revision);
    $suite->same(6, $store->read()?->version(), 'a write naming the revision it read is taken');

    // A peer that still believes the revision it read is current, finishing late.
    $late = new Snapshot(Document::parse(Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 7)), microtime(true), null);
    $suite->same(null, $store->replace($late, $five?->revision), 'and one worked out from a revision since replaced is refused');
    $suite->same(6, $store->read()?->version(), 'so what the peer wrote still stands');
}

/** A bare write may move its own environment forward, never move to another one. */
function anUnprovenancedWriteCannotMoveEnvironment(Suite $suite): void
{
    $store = new FileStore(scratch(), 'shared');
    $store->write(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'next'], version: 1)), microtime(true), null));
    $store->write(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'production'], version: 7)), microtime(true), null));

    $suite->same('next', $store->read()?->environmentKey(), 'a late writer from the environment left behind does not reverse the move');
}

/** A write the store refuses must not leave this process ahead of every reader. */
function aRefusedWriteIsReconciledSoReadersCatchUp(Suite $suite): void
{
    $directory = scratch();
    $store = new FileStore($directory, 'shared');
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(version: 5) . "\n\n",
        "event: ruleset\ndata: " . Canonical::document(version: 7) . "\n\n",
    ));
    $stream->open();
    $stream->pump(0.0);

    // A peer writes v6 into the same file while this one holds v5.
    (new FileStore($directory, 'shared'))->write(
        new Snapshot(Document::parse(Canonical::document(version: 6)), microtime(true), null),
    );

    $stream->pump(0.0);
    $suite->same(7, $stream->held()?->version(), 'the stream took the whole ruleset');
    $suite->same(7, (new FileStore($directory, 'shared'))->read()?->version(), 'and so did everyone reading the file');
}

/** A ruleset a patch produced was worked out from what this process had, and only that. */
function aPatchResultIsNeverWrittenOverAPeersCorrection(Suite $suite): void
{
    $directory = scratch();
    $store = new FileStore($directory, 'shared');
    $seed = Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 5);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: $seed\n\n",
        ...patchChain($seed, 1, static fn (): bool => false),
    ));
    $stream->open();
    $stream->pump(0.0);

    // A peer gets there first with its own version 6.
    (new FileStore($directory, 'shared'))->write(
        new Snapshot(Document::parse(Canonical::document(['flags' => [Canonical::flag('harbour-map')]], version: 6)), microtime(true), null),
    );

    $stream->pump(0.0);
    $flags = (new FileStore($directory, 'shared'))->read()?->document['flags'] ?? [];
    $suite->same(true, $flags[0]['enabled'] ?? null, "the peer's ruleset stands");
}

/** Asking for a resume id is not acquiring a ruleset, and a failed open proves nothing. */
function aFailedReconnectDoesNotRestoreTheOldResumeId(Suite $suite): void
{
    $store = new MemoryStore();
    $ropia = new FakeRopia();
    $settings = settingsFor($store);
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 5) . "\n\n",
        "event: credential-revoked\ndata: {\"reason\":\"environment-changed\"}\n\n",
    ), $ropia);
    $stream->open();
    $stream->pump(0.0);
    $stream->pump(0.0);

    // Two attempts that never deliver a ruleset for the new environment.
    // Neither may offer version 5 of the environment this credential left.
    $ropia->stream = new FakeStream(503, '', 'text/plain');
    failureFrom(static fn () => $stream->open());
    $suite->same(null, $ropia->sent[$settings->streamUrl]['Last-Event-ID'] ?? null, 'the first attempt starts from nothing');
    failureFrom(static fn () => $stream->open());
    $suite->same(null, $ropia->sent[$settings->streamUrl]['Last-Event-ID'] ?? null, 'and so does the one after it fails');
}

/** A checksum says what a ruleset holds, never which environment a credential reads now. */
function aStreamCannotWriteAnotherBindingsRules(Suite $suite): void
{
    $directory = scratch();
    $store = new FileStore($directory, 'shared');
    $old = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 5) . "\n\n",
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 6) . "\n\n",
    ));
    $old->open();
    $old->pump(0.0);

    // The credential is moved, and another stream installs the new binding.
    $moved = streamOf(new FileStore($directory, 'shared'), (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'next'], version: 1) . "\n\n",
    ));
    $moved->open();
    $moved->pump(0.0);
    $suite->same('next', (new FileStore($directory, 'shared'))->read()?->environmentKey(), 'the move reached the file');

    // A delayed, perfectly valid ruleset for the environment left behind.
    $old->pump(0.0);
    $suite->same('next', (new FileStore($directory, 'shared'))->read()?->environmentKey(), 'and a late ruleset from the old binding cannot undo it');
}

/** Saying freshness is about one ruleset, not about whatever the file happens to hold. */
function anOldStreamCannotKeepAnotherBindingsFileLookingCurrent(Suite $suite): void
{
    $directory = scratch();
    $store = new FileStore($directory, 'shared');
    $old = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 5) . "\n\n",
        "event: heartbeat\ndata: {\"version\":5}\n\n",
    ));
    $old->open();
    $old->pump(0.0);

    $moved = streamOf(new FileStore($directory, 'shared'), (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'next'], version: 1) . "\n\n",
    ));
    $moved->open();
    $moved->pump(0.0);
    $aged = time() - 120;
    touch($directory . '/shared.ruleset', $aged);
    clearstatcache();

    $old->pump(0.0);
    clearstatcache();
    $suite->same($aged, filemtime($directory . '/shared.ruleset'), 'a heartbeat for another binding leaves this file alone');
}

/** A write that never reached the file must not be reported as installed. */
function aWriteThatCouldNotLandReportsNothing(Suite $suite): void
{
    $directory = scratch();
    $store = new FileStore($directory, 'shared');
    $store->replace(new Snapshot(Document::parse(Canonical::document(version: 5)), microtime(true), null), null);

    // A directory where the temporary file has to go, so the write cannot land.
    mkdir($directory . '/shared.ruleset.' . getmypid());

    $six = new Snapshot(Document::parse(Canonical::document(version: 6)), microtime(true), null);
    $suite->same(null, $store->replace($six, $store->read()?->revision), 'the store says it installed nothing');
    $suite->same(5, $store->read()?->version(), 'and what was held still answers');
}

/** Once a connection has settled what it serves, its later frames may not change it. */
function aSettledConnectionCannotCrossLater(Suite $suite): void
{
    $directory = scratch();
    $store = new FileStore($directory, 'shared');
    $wire = (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 5) . "\n\n",
    );
    $stream = streamOf($store, $wire);
    $stream->open();
    $stream->pump(0.0);

    $peer = streamOf(new FileStore($directory, 'shared'), (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'next'], version: 1) . "\n\n",
    ));
    $peer->open();
    $peer->pump(0.0);
    $suite->same('next', (new FileStore($directory, 'shared'))->read()?->environmentKey(), 'the peer moved the file');

    $wire->willSend("event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 6) . "\n\n");
    $stream->pump(0.0);
    $suite->same('next', (new FileStore($directory, 'shared'))->read()?->environmentKey(), 'and a later frame on the settled connection leaves it alone');
}

/** A version is all a resume can say, and across a reconnect that is not enough. */
function aReconnectStartsFromAWholeRuleset(Suite $suite): void
{
    $store = new MemoryStore();
    $ropia = new FakeRopia();
    $settings = settingsFor($store);
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'production'], version: 5) . "\n\n",
        null,
    ), $ropia);
    $stream->open();
    $stream->pump(0.0);
    failureFrom(static fn () => $stream->pump(0.0));

    $ropia->stream = (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'next'], version: 5) . "\n\n",
    );
    $stream->open();
    $suite->same(null, $ropia->sent[$settings->streamUrl]['Last-Event-ID'] ?? null, 'the reconnect offers no version to confirm');
    $stream->pump(0.0);
    $suite->same('next', $stream->held()?->environmentKey(), 'so a credential moved while it was away is noticed');
}

/** A version is not an environment, so nothing is confirmed on a version alone. */
function nothingIsConfirmedOnAVersionAlone(Suite $suite): void
{
    $store = new MemoryStore();
    $ropia = new FakeRopia();
    $settings = settingsFor($store);

    // What a process reading an existing store would have offered.
    $store->write(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'production'], version: 5)), microtime(true), null));
    $stream = streamServedBy($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'next'], version: 5) . "\n\n",
    ), $ropia);
    $stream->open();
    $suite->same(null, $ropia->sent[$settings->streamUrl]['Last-Event-ID'] ?? null, 'the first connection offers no version to confirm');

    $stream->pump(0.0);
    $suite->same('next', $stream->held()?->environmentKey(), 'so a credential pointing elsewhere at the same version is noticed');
}

/** The same holds for the authenticated fetch: an ETag is a version too. */
function aPollerAsksNothingItCannotCheck(Suite $suite): void
{
    $store = new MemoryStore();
    $store->write(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'production'], version: 5)), microtime(true), null));
    $ropia = new FakeRopia();
    $settings = settingsFor($store, updates: 'poll');
    $ropia->willAnswer($settings->rulesetUrl, new Reply(200, Canonical::document(['environmentKey' => 'next'], version: 5)));
    $published = new Published($settings, $ropia);
    $poll = new Poll($settings, $ropia, $published);

    $fresh = $poll->refresh($store->read());
    $suite->same(null, $ropia->sent[$settings->rulesetUrl]['If-None-Match'] ?? null, 'the first fetch carries no validator');
    $suite->same('next', $fresh->environmentKey(), 'so the environment it actually reads arrives');

    // And never asks it, however much it has held before. A version is the
    // only thing an ETag can carry, and the environment a credential reads
    // can change under a process without the number changing with it.
    $store->write($fresh);
    $ropia->willAnswer($settings->rulesetUrl, new Reply(200, Canonical::document(['environmentKey' => 'next'], version: 5)));
    $poll->refresh($store->read());
    $suite->same(null, $ropia->sent[$settings->rulesetUrl]['If-None-Match'] ?? null, 'and never asks it afterwards either');
}
