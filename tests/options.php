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

/** Covers the options an application builds Ropia with. */
function clientOptions(Suite $suite): void
{
    $suite->group('options');
    theDefaultAddressIsRopia($suite);
    streamingIsRefusedWhereItCannotWork($suite);
    badOptionsAreRefusedAtOnce($suite);
    aPoolReportsOneIdentity($suite);
    theLastPositionalOptionKeepsItsMeaning($suite);
}

/**
 * Ropia's own address is a default, never an argument. Every test passes a
 * baseUrl, so this is the one check that the default itself is right.
 */
function theDefaultAddressIsRopia(Suite $suite): void
{
    $suite->same('https://api.ropia.co', Options::ROPIA, 'the default address is Ropia');
    $settings = (new Options(
        clientId: 'id',
        clientSecret: 'secret',
        app: new App(name: 'harbour-api'),
        store: new MemoryStore(),
    ))->settle();

    $suite->same('https://api.ropia.co/v1/sdk/ruleset', $settings->rulesetUrl, 'and an application that names none reaches it');
}

/** Never quietly slower: a customer who asked for streaming must be told it cannot happen here. */
function streamingIsRefusedWhereItCannotWork(Suite $suite): void
{
    $suite->check(Runtime::canHoldAStream('cli'), 'a command can hold a stream');
    $suite->check(!Runtime::canHoldAStream('fpm-fcgi'), 'PHP-FPM cannot');
    $suite->check(!Runtime::canHoldAStream('apache2handler'), 'and neither can Apache');
    $suite->check(
        str_contains(Runtime::whyNoStream('fpm-fcgi'), 'bin/ropia-sync'),
        'and the refusal names the way to get the same freshness',
    );
}

/** A mistake in the options is refused where it was made, not later out of a refresh. */
function badOptionsAreRefusedAtOnce(Suite $suite): void
{
    $suite->check(refusedOption(static fn () => new Options(clientId: '', clientSecret: 's', app: new App(name: 'a'))), 'a missing clientId is refused');
    $suite->check(refusedOption(static fn () => new App(name: 'a name with spaces')), 'an app name the console cannot show is refused');
    $suite->check(refusedOption(static fn () => new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), updates: 'sometimes')), 'an updates value that is neither is refused');
    $suite->check(
        refusedOption(static fn () => (new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), baseUrl: 'http://ropia.example.com', store: new MemoryStore()))->settle()),
        'plain http to another machine is refused',
    );
    $suite->check(
        !refusedOption(static fn () => (new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), baseUrl: 'http://localhost:8081', store: new MemoryStore()))->settle()),
        'and allowed to this machine',
    );
    $suite->check(
        refusedOption(static fn () => new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), retryBaseMs: 90_000, retryMaxMs: 60_000)),
        'a first wait longer than the longest is refused',
    );
    // An empty string is a credential nobody set, and signing with it reaches
    // Ropia as a signature that will never match.
    $suite->check(
        refusedOption(static fn () => new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), deviceKey: '', deviceSigningSecret: 'rp_sign_x')),
        'an empty device key is refused, not treated as one that was given',
    );
    $suite->check(
        refusedOption(static fn () => new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), deviceKey: 'rp_device_x', deviceSigningSecret: '')),
        'and so is an empty signing secret',
    );
    $suite->check(
        refusedOption(static fn () => (new Options(clientId: 'i', clientSecret: 's', app: new App(name: 'a'), baseUrl: 'https://someone@api.ropia.co', store: new MemoryStore()))->settle()),
        'an address carrying a username is refused rather than sent',
    );
}

/** Fifty workers must look like one runtime, or one application eats a customer's whole allowance. */
function aPoolReportsOneIdentity(Suite $suite): void
{
    $directory = scratch();
    $first = (new FileStore($directory, 'production'))->pool('worker-one');
    $second = (new FileStore($directory, 'production'))->pool('worker-two');

    $suite->same($first->hostId, $second->hostId, 'every worker sharing a store reports one host id');
    $suite->same($first->startedAt, $second->startedAt, 'and one start time');
    $suite->same('worker-one', $first->hostId, 'the first worker to ask settles it');
}

/**
 * Anything added before an existing argument changes what a caller's
 * positional argument means. Here that would quietly turn on collecting the
 * names of context attributes while turning off plain HTTP.
 */
function theLastPositionalOptionKeepsItsMeaning(Suite $suite): void
{
    $options = new Options(
        'rp_client_test',
        'rp_secret_test',
        new App('checkout-api'),
        null,
        null,
        'poll',
        null,
        null,
        30_000,
        5_000,
        5_000,
        45_000,
        1_000,
        60_000,
        true,
        false,
        true,
    );

    $suite->same(true, $options->allowInsecureHttp, 'the last argument is still allowInsecureHttp');
    $suite->same(false, $options->reportAttributeNames, 'and attribute names stay off unless asked for by name');
}

/** Whether building or settling the options was refused. */
function refusedOption(callable $call): bool
{
    try {
        $call();

        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
}
