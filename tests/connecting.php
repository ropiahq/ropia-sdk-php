<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\MemoryStore;

/** Covers opening a stream, and giving up on one that is not working. */
function connecting(Suite $suite): void
{
    $suite->group('connecting');
    aStreamRopiaRefusesIsReported($suite);
    somethingThatIsNotAStreamIsRefused($suite);
    aSilentStreamIsGivenUpOn($suite);
}

/** A credential Ropia will not accept is said plainly, in Ropia's own words. */
function aStreamRopiaRefusesIsReported(Suite $suite): void
{
    $refused = new FakeStream(401, '{"error":{"code":"INVALID_CREDENTIAL","message":"This Client Secret is not right."}}', 'application/json');
    $stream = streamOf(new MemoryStore(), $refused);

    $failure = failureFrom(static fn () => $stream->open());
    $suite->same('INVALID_CREDENTIAL', $failure?->code(), 'the refusal keeps Ropia\'s own code');
    $suite->same('This Client Secret is not right.', $failure?->getMessage(), 'and its own words');
    $suite->check($failure?->fatal === true, 'and a credential Ropia refuses is not worth retrying');
}
/** Something answering on that address that is not Ropia must not be read as a ruleset. */
function somethingThatIsNotAStreamIsRefused(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), new FakeStream(200, 'hello', 'text/html'));

    $suite->same('PROTOCOL', failureFrom(static fn () => $stream->open())?->code(), 'an answer that is not a stream is refused');
}
/** A connection that is still open but says nothing is not a stream any more. */
function aSilentStreamIsGivenUpOn(Suite $suite): void
{
    $stream = streamOf(new MemoryStore(), new FakeStream(), idleTimeoutMs: 1);
    $stream->open();
    usleep(3000);

    $suite->same('STREAM_IDLE', failureFrom(static fn () => $stream->pump(0.0))?->code(), 'a stream that goes quiet is given up on');
}
