<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\Reply;
use Ropia\FlagResult;
use Ropia\Reason;
use Ropia\Telemetry\Batch;
use Ropia\Telemetry\Counts;
use Ropia\Telemetry\PooledCounts;
use Ropia\Telemetry\Ulid;
use Ropia\Telemetry\Window;
use Ropia\Telemetry\Exposures;
use Ropia\Ruleset\Document;
use Ropia\Telemetry\Reporter;
use Ropia\Telemetry\Sender;

/**
 * Covers the pool file itself: a reader never sees it half written, and the
 * file an older SDK keeps flushing is left to it.
 */
function poolfile(Suite $suite): void
{
    $suite->group('telemetry');
    aReaderNeverSeesAHalfWrittenPool($suite);
    anOlderSdksPoolIsLeftToIt($suite);
}

/** A worker stopped mid-write must not leave the pool empty for everyone else. */
function aReaderNeverSeesAHalfWrittenPool(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $counts = new Counts(microtime(true) * 1000, version: 3);
    $counts->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $pool->add($counts);

    // Rewritten many times while another process reads it throughout.
    $reader = new PooledCounts($directory, 'production');
    $empty = 0;
    for ($i = 0; $i < 50; $i++) {
        $more = new Counts(microtime(true) * 1000, version: 3);
        $more->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
        $pool->add($more);
        if ($reader->since() === null) {
            $empty++;
        }
    }

    $suite->same(0, $empty, 'the pool is replaced, never emptied and filled again');
}

/**
 * A pool written by an SDK from before this one belongs to that SDK. Draining
 * it would mean both generations offering the same evaluations under
 * different ids while a rolling deploy has them running side by side, and
 * Ropia counts an id once, not an evaluation once.
 */
function anOlderSdksPoolIsLeftToIt(Suite $suite): void
{
    $directory = scratch();
    $pool = new PooledCounts($directory, 'production');
    $older = new Counts(1000.0);
    $older->record('harbour-map', new FlagResult(true, Reason::ELIGIBLE), 1.0, []);
    $held = $older->held();
    unset($held['version']);
    file_put_contents($directory . '/production.counts', serialize($held));

    $suite->same(null, $pool->since(), 'the older pool is not a reason for this SDK to report');

    $now = microtime(true) * 1000;
    $pool->readyForSending($now, static fn (Counts $c): array => Batch::of($c, $now, $c->version));
    $suite->same([], $pool->outstandingDue($now), 'and nothing of it is taken');
    $suite->check(filesize($directory . '/production.counts') > 0, 'its file is left exactly as its own SDK will find it');
}
