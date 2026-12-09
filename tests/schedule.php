<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\MemoryStore;
use Ropia\Delivery\ProofSchedule;

/**
 * When this process spends two requests proving what it holds against the
 * whole published ruleset. The cost is paid out of a moment nobody is waiting
 * on, so the rule is about which moments those are.
 */
function proofsWaitForAQuietMoment(Suite $suite): void
{
    $suite->group('proving');
    $patches = static function (ProofSchedule $schedule, int $count): void {
        for ($taken = 0; $taken < $count; $taken++) {
            $schedule->patchTaken();
        }
    };

    $schedule = new ProofSchedule(settingsFor(new MemoryStore()));
    $patches($schedule, 20);
    $suite->check(!$schedule->mayProve(1.0), 'twenty patches alone are not a quiet moment');
    $schedule->quiet();
    $suite->check($schedule->mayProve(1.0), 'a heartbeat after them is');
    $suite->check(!$schedule->mayProve(0.0), 'and a caller with no time to spend still proves nothing');

    // The heartbeat said the stream had nothing else. A change arriving says
    // otherwise, and two requests about the rules would go in front of it.
    $schedule->patchTaken();
    $suite->check(!$schedule->mayProve(1.0), 'a change after the heartbeat makes the moment no longer quiet');
    $schedule->quiet();
    $suite->check($schedule->mayProve(1.0), 'and the next heartbeat makes it quiet again');

    $schedule->proved();
    $suite->check(!$schedule->mayProve(1.0), 'nothing is owed once a proof has been taken');

    $waiting = new ProofSchedule(settingsFor(new MemoryStore()));
    $patches($waiting, 20);
    $waiting->quiet();
    $waiting->provedNothing();
    $suite->check(!$waiting->mayProve(1.0), 'a proof that found nothing waits before the next');

    $early = new ProofSchedule(settingsFor(new MemoryStore()));
    $early->quiet();
    $patches($early, 20);
    $suite->check(!$early->mayProve(1.0), 'a heartbeat seen before any patches is not a quiet moment for them');
}
