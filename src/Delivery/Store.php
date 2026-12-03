<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * Where the ruleset lives between requests.
 *
 * Under PHP-FPM every request is a fresh process, so without a store each one
 * would download the whole ruleset before it could answer anything. A store
 * also decides who refreshes, which is what keeps one refresh from becoming
 * twenty, and what stops a Ropia that is down making every request wait for a
 * timeout.
 */
interface Store
{
    /** The ruleset held, or null when nothing has been stored yet. */
    public function read(): ?Snapshot;

    /**
     * Replaces what is held. A reader must never see half a document.
     *
     * A store that can also refuse a write worked out from a revision it has
     * since moved past implements {@see Revised} as well. This SDK uses that
     * where it is there; a store without it is written to as before.
     */
    public function write(Snapshot $snapshot): void;

    /**
     * Records that Ropia has confirmed the ruleset held is still the newest.
     *
     * A process holding a stream calls this on every heartbeat, which is what
     * stops the workers beside it polling for a ruleset that is already
     * current. If that process dies, nothing confirms, and the workers go back
     * to polling within one interval.
     */
    public function confirm(): void;

    /**
     * Asks to be the one process that refreshes now.
     *
     * @param int $quietSeconds How long every other process waits if this
     * refresh fails, or if this process dies holding the claim. Without it a
     * Ropia that is unreachable would be tried again by every request, and
     * each one would wait for the timeout.
     * @return bool False when another process is already refreshing, or when
     * the last attempt failed and the wait is not over. The caller keeps
     * answering from the ruleset it holds.
     */
    public function claimRefresh(int $quietSeconds): bool;

    /** Gives the claim back after a refresh that worked, so the next one may start as soon as it is due. */
    public function refreshSucceeded(): void;

    /** Gives the claim back after a refresh that failed, leaving the wait in place. */
    public function refreshFailed(): void;

    /**
     * What this pool of workers reports as itself.
     *
     * @param string $proposedHostId Kept, with the time now, if this is the
     * first worker to ask. Every later worker is given what the first settled
     * on, so one pool counts as one runtime however many workers answer
     * requests.
     */
    public function pool(string $proposedHostId): Pool;
}
