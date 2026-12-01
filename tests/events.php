<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\EventParser;
use Ropia\RopiaError;

/** Covers turning the bytes of a stream into messages, however they arrive. */
function events(Suite $suite): void
{
    $suite->group('events');

    $parser = new EventParser();
    $events = $parser->push("event: heartbeat\ndata: {\"version\":7}\n\n");
    $suite->same(1, count($events), 'a whole message in one chunk is read');
    $suite->same('heartbeat', $events[0]->event ?? null, 'and carries its kind');
    $suite->same(7, $events[0]->payload()['version'] ?? null, 'and its body as JSON');

    $parser = new EventParser();
    $suite->same(0, count($parser->push("event: rule")), 'half a message is held back');
    $suite->same(0, count($parser->push("set\ndata: {}\n")), 'and so is one without its blank line');
    $arrived = $parser->push("\n");
    $suite->same(1, count($arrived), 'until the blank line arrives in a chunk of its own');
    $suite->same('ruleset', $arrived[0]->event ?? null, 'and the kind is whole across the join');

    $parser = new EventParser();
    $both = $parser->push("event: a\ndata: 1\n\nevent: b\ndata: 2\n\n");
    $suite->same(2, count($both), 'two messages in one chunk are both read');
    $suite->same('b', $both[1]->event ?? null, 'in arrival order');

    $parser = new EventParser();
    $suite->same(0, count($parser->push(": keep alive\n\n")), 'a keep-alive carrying no data wakes nobody');

    $parser = new EventParser();
    $lines = $parser->push("data: one\ndata: two\n\n");
    $suite->same("one\ntwo", $lines[0]->data ?? null, 'a body written over two lines is joined');

    $parser = new EventParser();
    $noSpace = $parser->push("event:ruleset\ndata:{}\nid:9\n\n");
    $suite->same('ruleset', $noSpace[0]->event ?? null, 'a field written without a space after the colon is read');
    $suite->same('9', $noSpace[0]->id ?? null, 'and so is the version it carries');

    $parser = new EventParser();
    $empty = $parser->push("event: ruleset-current\ndata:\n\n");
    $suite->same('', $empty[0]->data ?? null, 'a body with nothing after the colon is read as empty');

    $suite->check(
        tooLarge(static fn () => (new EventParser())->push("data: " . str_repeat('x', 17 << 20))),
        'a message larger than 16 MiB ends the stream rather than filling memory',
    );
}

/** Whether the parser refused a message for its size. */
function tooLarge(callable $call): bool
{
    try {
        $call();

        return false;
    } catch (RopiaError $refusal) {
        return $refusal->code() === 'PROTOCOL';
    }
}
