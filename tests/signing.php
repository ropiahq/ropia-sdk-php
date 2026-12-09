<?php

declare(strict_types=1);

namespace Ropia\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonSerializable;
use Ropia\Device\SignedContext;
use Ropia\Evaluation\Evaluator;
use Ropia\Reason;
use Ropia\Ruleset\Document;
use stdClass;

/** Why signing was refused, or null if it was not. */
function refusal(callable $call): ?string
{
    try {
        $call();

        return null;
    } catch (InvalidArgumentException $refused) {
        return $refused->getMessage();
    }
}

/** The facts inside a signed string, which anyone holding it can read. */
function factsIn(string $signed): mixed
{
    $body = explode('.', $signed)[0];

    return json_decode((string) base64_decode(strtr($body, '-_', '+/')), false, 512, JSON_THROW_ON_ERROR);
}

/** A user model that says what a page may see and keeps the rest to itself. */
function openUser(string $plan): JsonSerializable
{
    return new class ($plan) implements JsonSerializable {
        public function __construct(private string $plan)
        {
        }

        /** @return array<string, string> */
        public function jsonSerialize(): array
        {
            return ['plan' => $this->plan];
        }
    };
}

/** A model with nothing public and no say in what is read out of it. */
function quietUser(string $passwordHash): object
{
    return new class ($passwordHash) {
        public function __construct(private string $passwordHash)
        {
        }
    };
}

/** What a page is given to prove these facts came from the customer's server. */
function signing(Suite $suite): void
{
    $secret = 'rp_sign_8Zb1nQ3kR7tVxLmPzWd4Yf6HjN0sCgAe2uKpTiOr5XQ';
    $key = 'rp_device_Qm9vdHN0cmFwRXhhbXBsZTEyMw';
    $at = new DateTimeImmutable('2026-12-01T09:00:00Z');
    $refused = static fn (callable $call): bool => raises($call, InvalidArgumentException::class);

    $suite->group('signing/what may be signed');
    // Reading an object's fields reads its private ones too, and a signed
    // string is readable by anyone holding it.
    $suite->check(
        $refused(static fn () => SignedContext::sign($secret, $key, ['user' => quietUser('PRIVATE')], 3600, $at)),
        'an ordinary object is refused rather than read for its private fields',
    );
    $signed = SignedContext::sign($secret, $key, ['user' => openUser('Pro')], 3600, $at);
    $suite->check(
        !str_contains((string) base64_decode(strtr(explode('.', $signed)[0], '-_', '+/')), 'PRIVATE'),
        'a class that says what a page may see is taken at its word',
    );
    $suite->same('{"plan":"Pro"}', json_encode(factsIn($signed)->context->user), 'and only what it said is signed');

    $suite->group('signing/objects stay objects');
    $nested = SignedContext::sign($secret, $key, ['nested' => (object) ['0' => 'x']], 3600, $at);
    $suite->same('{"0":"x"}', json_encode(factsIn($nested)->context->nested), 'an object whose keys are numbers is still an object');
    $outer = SignedContext::sign($secret, $key, ['0' => 'a', '1' => 'b'], 3600, $at);
    $suite->same('{"0":"a","1":"b"}', json_encode(factsIn($outer)->context), 'the outer facts are always an object, never a list');
    $list = SignedContext::sign($secret, $key, ['items' => ['a', 'b']], 3600, $at);
    $suite->same('["a","b"]', json_encode(factsIn($list)->context->items), 'and a list is still a list');
    $empty = SignedContext::sign($secret, $key, ['map' => new stdClass(), 'list' => []], 3600, $at);
    $suite->same('{}', json_encode(factsIn($empty)->context->map), 'an empty object is an object');
    $suite->same('[]', json_encode(factsIn($empty)->context->list), 'an empty list is a list');

    $suite->group('signing/refused before Ropia sees it');
    $suite->check(
        $refused(static fn () => SignedContext::sign($secret, $key, ["bad\xB1key" => 'x'], 3600, $at)),
        'a key that is not valid text is refused, rather than signed as broken JSON',
    );
    $suite->check(
        $refused(static fn () => SignedContext::sign($secret, $key, ['note' => "bad\xB1value"], 3600, $at)),
        'a value that is not valid text is refused by name, not by a type error',
    );
    foreach (['infinity' => INF, 'not a number' => NAN] as $what => $number) {
        $suite->same(
            'The number at context.n is infinity or not a number, which JSON cannot hold.',
            refusal(static fn () => SignedContext::sign($secret, $key, ['n' => $number], 3600, $at)),
            'a number that is ' . $what . ' is refused by what it is, not by a type error',
        );
    }
    $suite->check(
        $refused(static fn () => SignedContext::sign($secret, $key, ['s' => str_repeat('x', 6100)], 3600, $at)),
        'facts too long for Ropia to read are refused here, not there',
    );
    $suite->check(
        !$refused(static fn () => SignedContext::sign($secret, $key, ['s' => str_repeat('x', 1000)], 3600, $at)),
        'and facts that fit are signed',
    );
    $deep = [];
    for ($level = 0; $level < 40; $level++) {
        $deep = ['down' => $deep];
    }
    $suite->check(
        $refused(static fn () => SignedContext::sign($secret, $key, $deep, 3600, $at)),
        'facts nested deeper than this will follow are refused',
    );
    $ring = new stdClass();
    $ring->self = $ring;
    $suite->check(
        $refused(static fn () => SignedContext::sign($secret, $key, ['ring' => $ring], 3600, $at)),
        'facts that lead back to themselves are refused rather than run out of memory',
    );

    $suite->group('signing/how long it lasts');
    // '+86400 seconds' on a local clock is a calendar step, and a day that
    // gains an hour at a daylight saving change makes a 25 hour signature.
    foreach (['2026-11-01 00:30' => 'back', '2026-03-08 00:30' => 'forward'] as $local => $way) {
        $start = new DateTimeImmutable($local, new DateTimeZone('America/New_York'));
        $facts = factsIn(SignedContext::sign($secret, $key, [], SignedContext::MAX_SECONDS, $start));
        $suite->same(
            $start->getTimestamp() + SignedContext::MAX_SECONDS,
            (new DateTimeImmutable((string) $facts->expiresAt))->getTimestamp(),
            'a day lasts a day across a clock going ' . $way,
        );
    }
}

/**
 * The facts a server signs are the facts its rules match on. Writing an
 * object as an object, which signing needs, must not stop `user.country`
 * from finding what is in it.
 */
function signedFactsAreMatchedOn(Suite $suite): void
{
    $suite->group('signing/matched on');
    $evaluator = new Evaluator(Document::parse(Canonical::document(['flags' => [Canonical::flag('harbour-map', [
        'targeting' => [
            'mode' => 'rules',
            'noMatch' => 'off',
            'rules' => [[
                'id' => 'nigeria',
                'match' => 'all',
                'conditions' => [['attribute' => 'user.country', 'operator' => 'equals', 'value' => 'NG']],
            ]],
        ],
    ])]], version: 7)));

    foreach (['an array' => ['country' => 'NG'], 'an object' => (object) ['country' => 'NG']] as $how => $user) {
        $suite->same(
            Reason::ELIGIBLE,
            $evaluator->flag('harbour-map', ['user' => $user], false)->reason,
            'a rule on user.country matches facts written as ' . $how,
        );
    }
    $suite->same(
        Reason::NO_MATCH,
        $evaluator->flag('harbour-map', ['user' => (object) ['country' => 'GB']], false)->reason,
        'and still reads what is actually in them',
    );
}
