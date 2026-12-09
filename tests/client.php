<?php

declare(strict_types=1);

namespace Ropia\Tests;

use InvalidArgumentException;
use Ropia\App;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Reply;
use Ropia\Options;
use Ropia\Evaluation\Evaluator;
use Ropia\Ruleset\Document;
use Ropia\Reason;
use Ropia\Ropia;
use Ropia\Runtime;

/** Covers the surface an application reads. */
function client(Suite $suite): void
{
    $suite->group('client');
    anApplicationAnswersFromTheRuleset($suite);
    anApplicationAnswersBeforeRopiaIsReached($suite);
    aFlagManyOthersDependOnIsDecidedOnce($suite);
    aPrerequisiteCycleStillEnds($suite);
}

/** The whole point: an application asks a question in English and gets the right answer. */
function anApplicationAnswersFromTheRuleset(Suite $suite): void
{
    $ropia = new FakeRopia();
    $ropia->willAnswer(DELIVERY, new Reply(404, ''));
    $ropia->willAnswer(RULESET, new Reply(200, Canonical::document([
        'configs' => [['configKey' => 'crew-size', 'type' => 'Number', 'value' => 12, 'overrides' => []]],
        'entitlements' => [[
            'active' => true,
            'entitlementKey' => 'tide-charts',
            'overrides' => [],
            'planAccess' => ['Free' => false, 'Pro' => true, 'Enterprise' => true],
        ]],
        'flags' => [Canonical::flag('harbour-map')],
        'killSwitches' => [['killSwitchKey' => 'ferry-booking', 'state' => 'triggered']],
    ], version: 9)));

    $client = new Ropia(options(), $ropia);
    $suite->check($client->connect(), 'the application connects and holds a ruleset');

    $suite->check($client->isOn('harbour-map'), 'a flag that is on answers true');
    $suite->check(!$client->isOn('no-such-flag'), 'a flag Ropia has never heard of answers what the caller said');
    $suite->check($client->isOn('no-such-flag', [], whenUnknown: true), 'including when that is true');
    $suite->same(12, $client->config('crew-size', 0), 'a config answers its value');
    $suite->same(0, $client->config('no-such-config', 0), 'and an unknown one answers the caller default');
    $suite->check($client->isAllowed('tide-charts', ['plan' => 'Pro']), 'a plan that allows a feature is allowed');
    $suite->check(!$client->isAllowed('tide-charts', ['plan' => 'Free']), 'and one that does not is denied');
    $suite->check($client->isKilled('ferry-booking'), 'a triggered kill switch blocks the path');
    $suite->check(!$client->isKilled('no-such-switch'), 'and an unknown one lets it run');
    $suite->check(!$client->maintenance()->refuseRequests, 'nothing refuses requests while maintenance is off');

    $suite->same(Reason::ELIGIBLE, $client->isOnDetail('harbour-map')->reason, 'the detail says what decided it');
    $suite->same(9, $client->status()->version, 'the status reports the version answering evaluations');
    $suite->same('poll', $client->status()->updates, 'and how this process is kept up to date');
    $suite->check($client->status()->connected, 'and that Ropia answered');
}

/** An application must start whether or not Ropia is reachable. */
function anApplicationAnswersBeforeRopiaIsReached(Suite $suite): void
{
    $client = new Ropia(options(), new FakeRopia());

    $suite->check(!$client->isOn('harbour-map'), 'a flag answers the caller default before connecting');
    $suite->check(!$client->connect(), 'connecting without a Ropia to reach says so');
    $suite->check(!$client->isOn('harbour-map'), 'and evaluation still answers rather than raising');
    $suite->same('NETWORK', $client->status()->lastError?->code(), 'the failure is there to be read');
    $suite->check(!$client->status()->gaveUp, 'and a Ropia that is merely unreachable is worth trying again');
}

/**
 * Each flag depends on the two before it, so every one is reachable by many
 * routes. Walking each route separately doubles the work per flag added, and
 * under PHP-FPM that cost lands inside somebody's request.
 */
function aFlagManyOthersDependOnIsDecidedOnce(Suite $suite): void
{
    $flags = [];
    for ($i = 0; $i < 30; $i++) {
        $flags[] = Canonical::flag("f$i", [
            'prerequisiteFlagKeys' => $i < 2 ? [] : ['f' . ($i - 1), 'f' . ($i - 2)],
        ]);
    }
    $evaluator = new Evaluator(Document::parse(Canonical::document(['flags' => $flags], version: 1)));

    $started = hrtime(true);
    $result = $evaluator->flag('f29', ['userId' => 'u_1'], false);
    $tookMs = (hrtime(true) - $started) / 1e6;

    $suite->same(true, $result->value, 'the chain still answers the same way');
    $suite->check($tookMs < 100, sprintf('a thirty-flag dependency graph took %.1fms', $tookMs));
}

/**
 * A cycle still ends, and the answer it gives is never remembered: it is true
 * of how the flag was reached, not of the context.
 */
function aPrerequisiteCycleStillEnds(Suite $suite): void
{
    $flags = [
        Canonical::flag('a', ['prerequisiteFlagKeys' => ['b']]),
        Canonical::flag('b', ['prerequisiteFlagKeys' => ['a']]),
    ];
    $evaluator = new Evaluator(Document::parse(Canonical::document(['flags' => $flags], version: 1)));
    $suite->same(Reason::PREREQUISITE_FAILED, $evaluator->flag('a', [], false)->reason, 'a cycle ends rather than running on');
    $suite->same(Reason::PREREQUISITE_FAILED, $evaluator->flag('b', [], false)->reason, 'from either end');
}

/** Options pointing at a Ropia on this machine, with the ruleset kept in this process. */
function options(): Options
{
    return new Options(
        clientId: 'id',
        clientSecret: 'secret',
        app: new App(name: 'harbour-api'),
        baseUrl: ROPIA,
        store: new MemoryStore(),
        reportUsage: false,
    );
}
