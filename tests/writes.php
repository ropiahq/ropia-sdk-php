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
 * Covers writing the copy every worker reads. Peers write the same file, so
 * a write says what it read and the store may refuse one that no longer
 * applies.
 */
function writes(Suite $suite): void
{
    $suite->group('stream');
    correctingALocalSnapshotDoesNotRollBackTheStore($suite);
    aWriteWorkedOutFromSomethingElseIsRefused($suite);
    aRefusedWriteIsReconciledSoReadersCatchUp($suite);
    aPatchResultIsNeverWrittenOverAPeersCorrection($suite);
    aWriteThatCouldNotLandReportsNothing($suite);
    aPollerAsksNothingItCannotCheck($suite);
}

/** Two processes write to one store. Correcting a local copy must not undo a newer one. */
function correctingALocalSnapshotDoesNotRollBackTheStore(Suite $suite): void
{
    $store = new FileStore(scratch(), 'production');
    $store->write(new Snapshot(Document::parse(Canonical::document(version: 26)), microtime(true), null));
    $store->write(new Snapshot(Document::parse(Canonical::document(version: 25)), microtime(true), null));

    $suite->same(26, $store->read()?->version(), 'an older ruleset never replaces a newer one in the shared store');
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

    $fresh = $poll->refresh();
    $suite->same(null, $ropia->sent[$settings->rulesetUrl]['If-None-Match'] ?? null, 'the first fetch carries no validator');
    $suite->same('next', $fresh->environmentKey(), 'so the environment it actually reads arrives');

    // And never asks it afterwards. A version is the only thing an ETag can
    // carry, and the environment a credential reads can change under a
    // process without the number changing with it, so refresh() is not even
    // told what is held.
    $store->write($fresh);
    $ropia->willAnswer($settings->rulesetUrl, new Reply(200, Canonical::document(['environmentKey' => 'next'], version: 5)));
    $poll->refresh();
    $suite->same(null, $ropia->sent[$settings->rulesetUrl]['If-None-Match'] ?? null, 'and never asks it afterwards either');
}
