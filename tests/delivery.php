<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Feed;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\MemoryStore;
use Ropia\Ruleset\Document;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Reply;
use Ropia\Delivery\Snapshot;
use Ropia\Delivery\Store;

/** Covers keeping a ruleset current without holding a connection. */
function delivery(Suite $suite): void
{
    $suite->group('delivery');
    publishedPathIsUsed($suite);
    ropiaAnswersWhenNothingIsPublished($suite);
    aDueRefreshReadsTheWholeRuleset($suite);
    aPointerFromTheStoreIsNotUsed($suite);
    aRefreshThatIsNotDueTouchesNothing($suite);
    aFailureLeavesTheRulesetAnswering($suite);
    aWorkerInsideTheQuietPeriodIsStillToldWhy($suite);
    aDamagedRulesetIsRefused($suite);
}

/** The newest version comes from where Ropia publishes it, with no credential sent there. */
function publishedPathIsUsed(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(200, (string) json_encode(['pointerUrl' => POINTER])));
    $ropia->willAnswer(POINTER, new Reply(200, (string) json_encode(['version' => 7, 'url' => DOCUMENT_URL])));
    $ropia->willAnswer(DOCUMENT_URL, new Reply(200, Canonical::document(
        ['flags' => [Canonical::flag('harbour-map')]],
        version: 7,
    )));

    $feed = feedFor($ropia, new MemoryStore());
    $held = $feed->current();

    $suite->same(7, $held?->version(), 'the version Ropia published is the one held');
    $suite->same(0, $ropia->timesAsked(RULESET), 'and Ropia itself is not asked for the document');
    $suite->check(
        !isset($ropia->sent[DOCUMENT_URL]['Authorization']),
        'the credential is never sent to where the ruleset is published',
    );
}

/** A Ropia that publishes nothing answers the document itself. */
function ropiaAnswersWhenNothingIsPublished(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(version: 3)));

    $held = feedFor($ropia, new MemoryStore())->current();

    $suite->same(3, $held?->version(), 'the document comes from Ropia when none is published');
}

/**
 * A refresh that is due reads the whole ruleset, every time.
 *
 * Asking "still version 3?" would be cheaper, and it cannot be answered
 * truthfully: a version belongs to an environment, and a credential that has
 * moved to another one sitting at the same version answers "not changed"
 * about rules this process should no longer be serving. Nothing short of the
 * document says which environment it is for. Reads inside the freshness
 * interval still cost nothing at all; it is only a refresh that pays.
 */
function aDueRefreshReadsTheWholeRuleset(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(['environmentKey' => 'production'], version: 3)));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(['environmentKey' => 'next'], version: 3)));

    $store = new MemoryStore();
    $feed = feedFor($ropia, $store, pollIntervalMs: 0);
    $feed->current();
    $again = $feed->current();

    $suite->same(3, $again?->version(), 'the ruleset held keeps answering');
    $suite->same(null, $ropia->sent[RULESET]['If-None-Match'] ?? null, 'and Ropia is asked for the ruleset, not for a version');
    $suite->same('next', $again?->environmentKey(), 'so a credential that moved between equal versions is noticed');
}

/** Nothing reaches the network until the ruleset held is old enough. */
function aRefreshThatIsNotDueTouchesNothing(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(version: 3)));

    $feed = feedFor($ropia, new MemoryStore(), pollIntervalMs: 30_000);
    $feed->current();
    $asked = count($ropia->asked);
    $feed->current();

    $suite->same($asked, count($ropia->asked), 'a second look within the interval asks Ropia nothing');
}

/** A Ropia that cannot be reached does not stop an application answering. */
function aFailureLeavesTheRulesetAnswering(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(version: 3)));
    $ropia->willAnswer(RULESET, new Reply(503, '{"error":{"code":"UNAVAILABLE","message":"Ropia is restarting."}}'));

    $store = new MemoryStore();
    $feed = feedFor($ropia, $store, pollIntervalMs: 0);
    $feed->current();
    $after = $feed->current();

    $suite->same(3, $after?->version(), 'the ruleset already held keeps answering');
    $suite->same('UNAVAILABLE', $feed->lastError()?->code(), 'and the failure is reported in Ropia\'s own words');
    $suite->same('Ropia is restarting.', $feed->lastError()?->getMessage(), 'with the message Ropia gave');
}

/** A ruleset that is not the content its checksum was taken over is never used. */
function aDamagedRulesetIsRefused(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, str_replace(
        'Production',
        'Staging',
        Canonical::document(version: 4),
    )));

    $held = feedFor($ropia, new MemoryStore())->current();

    $suite->same(null, $held, 'a damaged ruleset is not taken into use');
}

/** A feed wired to a Ropia that answers from a script. */
function feedFor(FakeRopia $ropia, Store $store, int $pollIntervalMs = 30_000): Feed
{
    $settings = settingsFor($store, $pollIntervalMs);

    return new Feed($settings, new Poll($settings, $ropia, new Published($settings, $ropia)));
}

/**
 * A worker turned away by another's quiet period is still told what went
 * wrong.
 *
 * One worker goes and asks; the rest wait behind the moment it wrote. Under
 * PHP-FPM every request is a process of its own, so most of them are the ones
 * waiting, and a false from connect that carried no reason would be what
 * almost everybody saw.
 */
function aWorkerInsideTheQuietPeriodIsStillToldWhy(Suite $suite): void
{
    $directory = scratch();

    $asked = new FakeRopia();
    $asked->willAnswer(DELIVERY, new Reply(404, ''));
    $asked->willAnswer(RULESET, new Reply(503, '{"error":{"code":"UNAVAILABLE","message":"Ropia is restarting."}}'));
    $tried = feedFor($asked, new FileStore($directory, 'shared'), pollIntervalMs: 0);
    $tried->current();

    $suite->same('UNAVAILABLE', $tried->lastError()?->code(), 'the worker that asked is told why');

    // A request later, sharing the directory and nothing else.
    $waiting = feedFor(new FakeRopia(), new FileStore($directory, 'shared'), pollIntervalMs: 0);
    $waiting->current();

    $suite->same('UNAVAILABLE', $waiting->lastError()?->code(), 'and so is the one that never got to ask');
    $suite->same('Ropia is restarting.', $waiting->lastError()?->getMessage(), 'in Ropia\'s own words');
}

/** Where a ruleset is published is discovered each time, not taken from the
 * store.
 *
 * A pointer kept beside a ruleset names where the environment that wrote it
 * publishes. A credential that has since moved reads somewhere else, and that
 * old pointer goes on serving the rules it has left, at a version that may
 * well match. Discovery is authenticated, so what it answers is this
 * credential's environment.
 */
function aPointerFromTheStoreIsNotUsed(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(200, (string) json_encode([
        'version' => 5, 'pointerUrl' => 'https://cdn.example/next/pointer.json', 'documentUrl' => null, 'pointerMaxAgeSeconds' => 5,
    ])));
    $ropia->willAnswer('https://cdn.example/next/pointer.json', new Reply(200, (string) json_encode([
        'version' => 5, 'url' => 'https://cdn.example/next/v5.json',
    ])));
    $ropia->willAnswer('https://cdn.example/next/v5.json', new Reply(200, Canonical::document(['environmentKey' => 'next'], version: 5)));

    $store = new MemoryStore();
    // What a process before this one left behind: the old environment's
    // ruleset, and the old environment's pointer beside it.
    $store->write(new Snapshot(
        Document::parse(Canonical::document(['environmentKey' => 'production'], version: 5)),
        microtime(true),
        'https://cdn.example/production/pointer.json',
    ));

    $fresh = feedFor($ropia, $store, pollIntervalMs: 0)->current();

    $suite->same('next', $fresh?->environmentKey(), 'the environment this credential actually reads is served');
    $suite->same(0, $ropia->timesAsked('https://cdn.example/production/pointer.json'), 'and the old pointer is never asked');
}
