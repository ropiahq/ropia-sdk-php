<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Http;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Reply;
use Ropia\Delivery\Store;
use Ropia\Delivery\Stream;
use Ropia\Delivery\StreamedRuleset;
use Ropia\RopiaError;
use Ropia\Settings;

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
    aStreamRopiaRefusesIsReported($suite);
    somethingThatIsNotAStreamIsRefused($suite);
    aSilentStreamIsGivenUpOn($suite);
    aHealthyStreamStopsTheWorkersPolling($suite);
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

/** A stream wired to a Ropia that sends what a test wrote for it. */
function streamOf(Store $store, FakeStream $sending, int $idleTimeoutMs = 45_000): Stream
{
    $settings = settingsFor($store);
    $settings = new Settings(
        streamUrl: $settings->streamUrl,
        rulesetUrl: $settings->rulesetUrl,
        deliveryUrl: $settings->deliveryUrl,
        telemetryUrl: $settings->telemetryUrl,
        headers: $settings->headers,
        store: $store,
        updates: 'stream',
        allowInsecureHttp: false,
        reportUsage: false,
        recordExperimentAssignments: false,
        pollIntervalMs: $settings->pollIntervalMs,
        requestTimeoutMs: $settings->requestTimeoutMs,
        connectTimeoutMs: $settings->connectTimeoutMs,
        idleTimeoutMs: $idleTimeoutMs,
        retryBaseMs: $settings->retryBaseMs,
        retryMaxMs: $settings->retryMaxMs,
    );
    $ropia = new FakeRopia();
    $ropia->stream = $sending;
    $published = new Published($settings, $ropia);

    return new Stream($settings, $ropia, new StreamedRuleset($settings, $published, new Poll($settings, $ropia, $published)));
}

/** The failure a call reported, or null when it did not fail. */
function failureFrom(callable $call): ?RopiaError
{
    try {
        $call();

        return null;
    } catch (RopiaError $failure) {
        return $failure;
    }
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
