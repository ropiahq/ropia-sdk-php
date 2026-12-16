<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;

/**
 * A store that remembers why the last refresh failed.
 *
 * One worker sharing a directory goes and asks; the rest wait behind the
 * moment it wrote, and never reach Ropia themselves. Under PHP-FPM every
 * request is a process of its own, so those waiting are almost everybody, and
 * without this they are told a refresh did not happen but never what went
 * wrong.
 *
 * This is kept apart from {@see Store} so that an application's own store
 * keeps working without it. A store that does not implement this answers as
 * before: the worker that asked is told why, and the rest are told nothing.
 */
interface Explained extends Store
{
    /**
     * Keeps the reason a refresh failed, for the workers that will be turned
     * away while the quiet period it left behind runs out.
     *
     * @param RopiaError $failure What went wrong.
     */
    public function refreshFailedBecause(RopiaError $failure): void;

    /**
     * Why the refresh this store last turned a worker away from had failed.
     *
     * @return RopiaError|null The reason, or null when the store is quiet for
     * some other reason — nothing has failed, or the last contact succeeded.
     */
    public function whyRefreshFailed(): ?RopiaError;
}
