<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\FileStore;

/** Covers the file every worker in a pool shares. */
function store(Suite $suite): void
{
    $suite->group('store');
    oneProcessRefreshesAtATime($suite);
    aFailedRefreshQuietensTheFleet($suite);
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
