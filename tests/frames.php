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

/**
 * Covers the frames a stream carries: that one is acted on before the next
 * read, that a frame behind one that raised is met again, and that the tail of
 * a dead stream never reaches a fresh one.
 */
function frames(Suite $suite): void
{
    $suite->group('stream');
    aFrameBehindOneThatRaisesIsNotLost($suite);
    aParsedFrameIsServicedBeforeAnotherRead($suite);
    theTailOfADeadStreamIsNotAppliedToTheNextOne($suite);
    aFailedReconnectDoesNotRestoreTheOldResumeId($suite);
    aReconnectStartsFromAWholeRuleset($suite);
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
