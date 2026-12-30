<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Checked;
use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Moment;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Reply;
use Ropia\Delivery\ServerEvent;
use Ropia\Delivery\StreamedRuleset;
use Ropia\Reason;
use Ropia\Ropia;

function freshness(Suite $suite): void
{
    $suite->group('freshness');
    onlyRopiasWordIsTaken($suite);
    ageIsCountedFromWhenItWasAsked($suite);
    aHeartbeatIsDatedWhenItWasSent($suite);
    rulesAreAsOldAsRopiasLastWord($suite);
    rulesRopiaNoLongerHasAreNotFresh($suite);
    aMachineThatSleptAsksAfresh($suite);
    anEnvironmentLeftBehindLendsNothing($suite);
}

function onlyRopiasWordIsTaken(Suite $suite): void
{
    $moment = Moment::now();
    foreach ([null, '', 'soon', 'production 3', 'production three 0', 'production 3 0 0', " production 3 0", "production 3 0\n", 12] as $said) {
        $suite->same(null, Checked::said($said, $moment), 'not taken for word from Ropia: ' . json_encode($said));
    }
    $suite->check((Checked::said(word(3, 60_000), $moment)?->at ?? INF) <= microtime(true), 'nothing was checked in the future');

    $client = clientOf(new MemoryStore(), polled(null));
    $client->connect();
    $suite->same([true, Reason::RULES_TOO_OLD, null], told($client->isKilledDetail('ks_payouts', MINUTE)), 'rules that came with no word are not known to be new');
}

function ageIsCountedFromWhenItWasAsked(Suite $suite): void
{
    $slow = polled(word(3));
    $slow->tookMs = 60;
    $published = new FakeRopia();
    $published->willAnswer(DELIVERY, new Reply(200, (string) json_encode(['version' => 3, 'documentUrl' => DOCUMENT_URL]), [Checked::HEADER => word(3)]));
    $published->willAnswer(DOCUMENT_URL, new Reply(200, switches()));
    $published->tookMs = 60;
    foreach (['Ropia itself' => $slow, 'where it is published' => $published] as $from => $ropia) {
        $suite->check(feedFor($ropia, new MemoryStore())->current()?->ageMs() >= 60, "rules from $from are as old as the request for them");
    }

    $store = new MemoryStore();
    $ropia = new FakeRopia();
    $ropia->tookMs = 60;
    $stream = streamServedBy($store, (new FakeStream(headers: [Checked::HEADER => word(3)]))->willSend(
        "event: ruleset\ndata: " . switches() . "\n\n",
        beat(3, word(3, 10)),
    ), $ropia);
    $stream->open();
    $stream->pump(0.0);
    $suite->check($store->read()?->ageMs() >= 60, 'and so are rules from a stream');
    usleep(60_000);
    $stream->pump(0.0);
    $suite->check($store->read()?->ageMs() >= 100, 'and a heartbeat read long after it was sent');
}

function aHeartbeatIsDatedWhenItWasSent(Suite $suite): void
{
    $store = storeAged(5 * MINUTE);
    $stream = streamOf($store, (new FakeStream())->willSend(beat(3, word(3, -2 * MINUTE)), beat(3, word(3)), beat(3, word(3, -4 * MINUTE))));
    $stream->open();
    $stream->pump(0.0);
    $suite->check($stream->held()?->ageMs() >= 2 * MINUTE && $stream->held()->ageMs() < 3 * MINUTE, 'a heartbeat is as old as it says');
    $stream->pump(0.0);
    $suite->check($stream->held()?->ageMs() < MINUTE, 'a newer one makes the rules fresh to this process');
    $suite->check($store->read()?->ageMs() < MINUTE, 'and to every worker beside it');
    $stream->pump(0.0);
    $suite->check($store->read()?->ageMs() < MINUTE, 'and an older one does not take that back');
}

function rulesAreAsOldAsRopiasLastWord(Suite $suite): void
{
    foreach ([word(3, -10 * MINUTE), null] as $said) {
        $store = new MemoryStore();
        $stream = streamOf($store, (new FakeStream(headers: $said === null ? [] : [Checked::HEADER => $said]))->willSend(
            'event: ruleset' . "\ndata: " . switches() . "\n\n",
            beat(3, $said),
        ));
        $stream->open();
        foreach (['on opening', 'with a heartbeat'] as $when) {
            $stream->pump(0.0);
            $age = $store->read()?->ageMs();
            $suite->same(3, $store->read()?->version(), 'the rules are used');
            $suite->check($said === null ? $age === null : $age >= 10 * MINUTE, "and are no newer than Ropia last said $when", var_export($age, true));
        }
    }
}

function aMachineThatSleptAsksAfresh(Suite $suite): void
{
    $now = [microtime(true), hrtime(true) / 1e9];
    $suite->check(!(new Moment(...$now))->clocksParted(), 'two clocks that agree are trusted');
    foreach (['slept' => -600, 'was set back' => 600] as $what => $moved) {
        $asked = new Moment($now[0] + $moved, $now[1]);
        $suite->check($asked->clocksParted(), "a machine that $what is noticed");
        $settings = settingsFor(storeAged(5 * MINUTE));
        $published = new Published($settings, new FakeRopia());
        $ruleset = new StreamedRuleset($settings, $published, new Poll($settings, new FakeRopia(), $published));
        $ruleset->opened($asked, word(2));
        $event = new ServerEvent('heartbeat', (string) json_encode(['version' => 3, 'checked' => word(3)]));
        $suite->same(0, $ruleset->apply($event), 'and its stream is opened again');
        $suite->check($ruleset->held()?->ageMs() > MINUTE, 'without taking the heartbeat for new');
    }
}

function anEnvironmentLeftBehindLendsNothing(Suite $suite): void
{
    $store = storeAged(1_000);
    $stream = streamOf($store, (new FakeStream())->willSend(
        "event: ruleset\ndata: " . Canonical::document(['environmentKey' => 'staging'], version: 2) . "\n\n",
    ));
    $stream->open();
    $stream->pump(0.0);
    $suite->same([2, null], [$store->read()?->version(), $store->read()?->ageMs()], 'rules from another environment do not inherit how fresh the last ones were');
}

function rulesRopiaNoLongerHasAreNotFresh(Suite $suite): void
{
    $store = storeAged(5 * MINUTE);
    $stream = streamOf($store, (new FakeStream(headers: [Checked::HEADER => word(2)]))->willSend(
        "event: ruleset\ndata: " . switches(2) . "\n\n",
        beat(2, word(2)),
    ));
    $stream->open();
    $stream->pump(0.0);
    $stream->pump(0.0);
    $suite->check($store->read()?->ageMs() > MINUTE, 'word about an older version says nothing of the rules held');

    $other = new FakeRopia();
    $other->willAnswer(DELIVERY, new Reply(404, ''));
    $other->willAnswer(RULESET, new Reply(200, switches(), [Checked::HEADER => word(3, 0, 'staging')]));
    $suite->same(null, feedFor($other, new MemoryStore())->current()?->ageMs(), 'nor does word about another environment, when polling');
}
