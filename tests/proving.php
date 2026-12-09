<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\ProofSchedule;
use Ropia\Delivery\Snapshot;
use Ropia\Ruleset\Document;
use Ropia\Delivery\Reply;
use Ropia\RopiaError;

/** Covers what the stream does about a check that is owed. */
function proving(Suite $suite): void
{
    $suite->group('stream');
    aChangeDoesNotWaitBehindAProof($suite);
    whatThePatchesBuiltIsProvedAgainstWhatWasPublished($suite);
    anIgnoredRulesetDoesNotPostponeTheProof($suite);
    aCallWithNoTimeToSpendStartsNoProof($suite);
    aHeartbeatBeforeAProofIsDueDoesNotQualifyIt($suite);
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
