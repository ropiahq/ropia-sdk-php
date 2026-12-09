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

/** Covers turning the version held into the next one, down the stream. */
function patching(Suite $suite): void
{
    $suite->group('stream');
    aPatchIsAppliedToTheVersionHeld($suite);
    aPatchOntoAVersionNotHeldStartsAgain($suite);
    aPatchFromAnotherDocumentReopensRatherThanEscaping($suite);
    aMalformedBaseChecksumIsRefused($suite);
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
