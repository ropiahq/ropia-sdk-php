<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Feed;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Reply;
use Ropia\Delivery\Snapshot;
use Ropia\Delivery\Store;
use Ropia\Settings;
use Ropia\Telemetry\PooledCounts;

const ROPIA = 'http://localhost:8081';
const DELIVERY = ROPIA . '/v1/sdk/delivery';
const RULESET = ROPIA . '/v1/sdk/ruleset';
const POINTER = 'https://cdn.example.test/ws/production/current.json';
const DOCUMENT_URL = 'https://cdn.example.test/ws/production/7.json';

/** Covers keeping a ruleset current without holding a connection. */
function delivery(Suite $suite): void
{
    $suite->group('delivery');
    publishedPathIsUsed($suite);
    ropiaAnswersWhenNothingIsPublished($suite);
    anUnchangedRulesetIsNotDownloadedAgain($suite);
    aRefreshThatIsNotDueTouchesNothing($suite);
    aFailureLeavesTheRulesetAnswering($suite);
    aDamagedRulesetIsRefused($suite);

    $suite->group('store');
    oneProcessRefreshesAtATime($suite);
    aFailedRefreshQuietensTheFleet($suite);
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

/** A version that has not moved costs a short answer, not a download. */
function anUnchangedRulesetIsNotDownloadedAgain(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document(version: 3)));
    $ropia->willAnswer(RULESET, new Reply(304, ''));

    $store = new MemoryStore();
    $feed = feedFor($ropia, $store, pollIntervalMs: 0);
    $feed->current();
    $again = $feed->current();

    $suite->same(3, $again?->version(), 'the ruleset held keeps answering');
    $suite->same('"3"', $ropia->sent[RULESET]['If-None-Match'] ?? null, 'and Ropia was told which version is held');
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

/** Two processes refreshing at once would be two downloads where one will do. */
function oneProcessRefreshesAtATime(Suite $suite): void
{
    $directory = scratch();
    $first = new FileStore($directory, 'production');
    $second = new FileStore($directory, 'production');

    $suite->check($first->claimRefresh(30), 'the first process takes the refresh');
    $suite->check(!$second->claimRefresh(30), 'the second is turned away while it is held');
    $first->refreshSucceeded();
    $suite->check($second->claimRefresh(30), 'and may refresh once the first is done');
    $second->refreshSucceeded();
}

/** After a failure the fleet waits, so a Ropia that is down costs one slow request, not all of them. */
function aFailedRefreshQuietensTheFleet(Suite $suite): void
{
    $directory = scratch();
    $failed = new FileStore($directory, 'production');
    $failed->claimRefresh(30);
    $failed->refreshFailed();

    $next = new FileStore($directory, 'production');
    $suite->check(!$next->claimRefresh(30), 'the next process waits rather than trying again at once');

    $elsewhere = scratch();
    $brief = new FileStore($elsewhere, 'production');
    $brief->claimRefresh(0);
    $brief->refreshFailed();
    $suite->check(
        (new FileStore($elsewhere, 'production'))->claimRefresh(0),
        'and tries again once the wait is over',
    );
}

/** A feed wired to a Ropia that answers from a script. */
function feedFor(FakeRopia $ropia, Store $store, int $pollIntervalMs = 30_000): Feed
{
    $settings = settingsFor($store, $pollIntervalMs);

    return new Feed($settings, new Poll($settings, $ropia, new Published($settings, $ropia)));
}

/** Settings pointing at a Ropia on this machine, which is the one place plain HTTP is allowed. */
function settingsFor(
    Store $store,
    int $pollIntervalMs = 30_000,
    string $updates = 'poll',
    int $idleTimeoutMs = 45_000,
    bool $reportUsage = false,
    ?PooledCounts $counts = null,
): Settings {
    return new Settings(
        streamUrl: ROPIA . '/v1/sdk/stream',
        rulesetUrl: RULESET,
        deliveryUrl: DELIVERY,
        telemetryUrl: ROPIA . '/v1/sdk/telemetry',
        headers: ['Authorization' => 'Basic c2VjcmV0'],
        store: $store,
        counts: $counts ?? new PooledCounts(scratch(), 'counts'),
        updates: $updates,
        allowInsecureHttp: false,
        reportUsage: $reportUsage,
        recordExperimentAssignments: false,
        pollIntervalMs: $pollIntervalMs,
        requestTimeoutMs: 5_000,
        connectTimeoutMs: 5_000,
        idleTimeoutMs: $idleTimeoutMs,
        retryBaseMs: 1_000,
        retryMaxMs: 60_000,
    );
}

/** A directory of its own for each check that writes files. */
function scratch(): string
{
    $directory = sys_get_temp_dir() . '/ropia-tests-' . bin2hex(random_bytes(8));
    register_shutdown_function(static function () use ($directory): void {
        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    });

    return $directory;
}
