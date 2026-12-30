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

/** Covers holding a stream open and what each message down it means. */
function streaming(Suite $suite): void
{
    $suite->group('stream');
    aRulesetArrivesDownTheStream($suite);
    aStreamThatKeepsNamingANewerVersionIsReopened($suite);
    aRevokedCredentialStopsTheSdk($suite);
    aMovedCredentialStartsAgain($suite);
    ropiaCanAskToBeReconnected($suite);
    aHealthyStreamStopsTheWorkersPolling($suite);
    nothingIsConfirmedOnAVersionAlone($suite);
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
    $confirmed = $store->read()?->confirmedAt;
    $behind = streamOf($store, (new FakeStream())->willSend(beat(4)));
    $behind->open();
    $behind->pump(0.0);
    $suite->same($confirmed, $store->read()?->confirmedAt, 'one naming another version puts off nobody\'s poll');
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
