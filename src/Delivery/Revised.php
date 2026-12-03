<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * A store that can replace what it holds only if nothing else has changed it.
 *
 * Several processes write one ruleset: a sync command holding a stream, and
 * the workers beside it. A decision taken outside the store is already stale
 * by the time it arrives, so a writer says which revision it read and the
 * store refuses a write worked out from any other.
 *
 * This is kept apart from {@see Store} so that an application's own store
 * keeps working without it. A store that does not implement this is written
 * to as before, and gets the ordering a single writer gives.
 */
interface Revised extends Store
{
    /**
     * Replaces what is held, if the store is still at the revision the writer
     * read.
     *
     * @param Snapshot $snapshot The ruleset to hold.
     * @param int|null $fromRevision The revision this was worked out from, as
     * {@see Snapshot::$revision} gave it, or null when the writer had nothing.
     * @return Snapshot|null What the store now holds, carrying the revision
     * it was given, or null when something else has written since — in which
     * case nothing was changed and the caller should read again.
     */
    public function replace(Snapshot $snapshot, ?int $fromRevision): ?Snapshot;

    /**
     * Records that the ruleset held is still the newest, but only if the
     * store is at the revision given.
     *
     * Freshness is about one ruleset. A process still serving the
     * environment a credential has left would otherwise keep another
     * binding's file looking current, and the workers reading it would put
     * off asking for the rules they should have.
     *
     * @param int|null $revision The revision the caller believes is held.
     */
    public function confirmAt(?int $revision): void;
}
