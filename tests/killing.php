<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\App;
use Ropia\Delivery\Checked;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Reply;
use Ropia\Delivery\Snapshot;
use Ropia\Delivery\Store;
use Ropia\KillSwitchResult;
use Ropia\Options;
use Ropia\Reason;
use Ropia\Ropia;
use Ropia\Ruleset\Document;

const MINUTE = 60_000;

function killing(Suite $suite): void
{
    $suite->group('kill switches');
    aSwitchNobodyKnowsIsToldApart($suite);
    carefulWorkWaitsForRecentRules($suite);
    aRestartWhileCutOffDoesNotRunCarefulWork($suite);
}

function switches(int $version = 3): string
{
    return Canonical::document(['killSwitches' => [
        ['killSwitchKey' => 'ks_payouts', 'state' => 'inactive'],
        ['killSwitchKey' => 'ks_emails', 'state' => 'triggered'],
    ]], version: $version);
}

function clientOf(Store $store, ?FakeRopia $ropia = null): Ropia
{
    return new Ropia(new Options(
        clientId: 'id',
        clientSecret: 'secret',
        app: new App(name: 'harbour-api'),
        baseUrl: ROPIA,
        store: $store,
        reportUsage: false,
    ), $ropia ?? new FakeRopia());
}

function word(int $version, int $afterMs = 0, string $environmentKey = 'production'): string
{
    return "$environmentKey $version $afterMs";
}

function beat(int $version, ?string $checked = null): string
{
    return "event: heartbeat\ndata: " . json_encode(['version' => $version, 'checked' => $checked]) . "\n\n";
}

function storeAged(int $ms): MemoryStore
{
    $store = new MemoryStore();
    $store->write(new Snapshot(Document::parse(switches()), microtime(true), checked: microtime(true) - $ms / 1000));

    return $store;
}

function aSwitchNobodyKnowsIsToldApart(Suite $suite): void
{
    $client = clientOf(storeAged(1_000));
    $before = $client->isKilledDetail('ks_payouts');
    $suite->same([false, Reason::NOT_FOUND, null], told($before), 'before any rules arrive the switch is unknown, not off');
    $suite->same(null, $client->status()->checkedAt, 'and nothing has been checked');
    $client->connect();
    $known = $client->isKilledDetail('ks_payouts');
    $suite->same([false, Reason::KILL_SWITCH], [$known->value, $known->reason], 'a switch that is not triggered says so');
    $suite->check($known->rulesAgeMs >= 1_000 && $known->rulesAgeMs < MINUTE, 'with how old the rules are', (string) $known->rulesAgeMs);
    $suite->same(Reason::NOT_FOUND, $client->isKilledDetail('ks_typo')->reason, 'a key that is not there says so too');
    $suite->same(false, $client->isKilled('ks_typo'), 'and still lets the path run, as before');
    $suite->check($client->status()->checkedAt !== null, 'and the status says when the rules were checked');
    $suite->same(
        $client->status()->checkedAt,
        $client->answersForDevice()['rulesCheckedAt'],
        'a page is told how old the rules behind its answers are',
    );
}

function carefulWorkWaitsForRecentRules(Suite $suite): void
{
    $client = clientOf(storeAged(1_000));
    $suite->check($client->isKilled('ks_payouts', blockUnlessCheckedWithinMs: MINUTE), 'careful work is blocked before any rules arrive');
    $client->connect();
    $suite->check(!$client->isKilled('ks_payouts', blockUnlessCheckedWithinMs: MINUTE), 'and runs once Ropia says the switch is off');
    $suite->check($client->isKilled('ks_typo', blockUnlessCheckedWithinMs: MINUTE), 'a key that is not there is not permission');
    $suite->check($client->isKilled('ks_payouts', blockUnlessCheckedWithinMs: -1), 'a limit nothing can meet blocks');

    $later = clientOf(storeAged(MINUTE + 1_000));
    $later->connect();
    $suite->same(Reason::RULES_TOO_OLD, $later->isKilledDetail('ks_payouts', MINUTE)->reason, 'rules that are too old block it, and say why');
    $suite->check(!$later->isKilled('ks_payouts'), 'a caller who set no limit is answered as before');
    $suite->same(
        [true, Reason::KILL_SWITCH],
        array_slice(told($later->isKilledDetail('ks_emails', MINUTE)), 0, 2),
        'a triggered switch blocks at any age',
    );

    $ahead = clientOf(storeAged(-10 * MINUTE));
    $ahead->connect();
    $suite->same([true, Reason::RULES_TOO_OLD, null], told($ahead->isKilledDetail('ks_payouts', MINUTE)), 'a clock set back does not make old rules new');
}

function aRestartWhileCutOffDoesNotRunCarefulWork(Suite $suite): void
{
    $directory = scratch();
    $first = clientOf(new FileStore($directory, 'one'), polled(word(3)));
    $first->connect();
    $suite->check(!$first->isKilled('ks_payouts', blockUnlessCheckedWithinMs: MINUTE), 'rules just fetched into a file are fresh');

    file_put_contents($directory . '/one.checked', 'production 3 ' . (microtime(true) - 600));
    touch($directory . '/one.ruleset');
    clearstatcache();
    $restarted = clientOf(new FileStore($directory, 'one'));
    $suite->check($restarted->connect(), 'a restart while cut off still has the rules in the file');
    $suite->check($restarted->isKilled('ks_emails'), 'and still holds the switch that was triggered');
    $suite->same(Reason::RULES_TOO_OLD, $restarted->isKilledDetail('ks_payouts', MINUTE)->reason, 'and does not take them for new, however new the file is');
}

function polled(?string $said, int $times = 1): FakeRopia
{
    $ropia = new FakeRopia();
    for ($i = 0; $i < $times; $i++) {
        $ropia->willAnswer(DELIVERY, new Reply(404, ''));
        $ropia->willAnswer(RULESET, new Reply(200, switches(), $said === null ? [] : [Checked::HEADER => $said]));
    }

    return $ropia;
}

/** @return array{bool, Reason, ?int} */
function told(KillSwitchResult $result): array
{
    return [$result->value, $result->reason, $result->rulesAgeMs];
}
