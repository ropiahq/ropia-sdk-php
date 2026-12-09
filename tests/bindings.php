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
 * Covers which environment a stream is serving. A credential can be moved,
 * and a ruleset carries no proof of which environment it belongs to beyond
 * what it says.
 */
function bindings(Suite $suite): void
{
    $suite->group('stream');
    aMovedCredentialTakesItsNewEnvironment($suite);
    anUnprovenancedWriteCannotMoveEnvironment($suite);
    aStreamCannotWriteAnotherBindingsRules($suite);
    anOldStreamCannotKeepAnotherBindingsFileLookingCurrent($suite);
    aSettledConnectionCannotCrossLater($suite);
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

/** A bare write may move its own environment forward, never move to another one. */
function anUnprovenancedWriteCannotMoveEnvironment(Suite $suite): void
{
    $store = new FileStore(scratch(), 'shared');
    $store->write(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'next'], version: 1)), microtime(true), null));
    $store->write(new Snapshot(Document::parse(Canonical::document(['environmentKey' => 'production'], version: 7)), microtime(true), null));

    $suite->same('next', $store->read()?->environmentKey(), 'a late writer from the environment left behind does not reverse the move');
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
