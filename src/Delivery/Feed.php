<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * Keeping one ruleset current without holding a connection.
 *
 * Everything that reaches the network happens here, and only when a refresh is
 * due and this process is the one that took the claim. Evaluation never calls
 * in: it reads the ruleset this has already put in memory.
 */
final class Feed
{
    private ?RopiaError $lastError = null;

    public function __construct(
        private readonly Settings $settings,
        private readonly Poll $poll,
    ) {
    }

    /**
     * The ruleset to answer from.
     *
     * @return Snapshot|null Null only when nothing is held and nothing could
     * be fetched, in which case every evaluation answers what the caller said
     * to answer while unknown.
     */
    public function current(): ?Snapshot
    {
        $store = $this->settings->store;
        $held = $store->read();
        if (!$this->due($held) || !$store->claimRefresh($this->quietSeconds())) {
            // This process never asked, so the only reason it can give is the
            // one left behind by the worker that did.
            if ($store instanceof Explained) {
                $this->lastError = $store->whyRefreshFailed() ?? $this->lastError;
            }

            return $held;
        }
        try {
            $fresh = $this->poll->refresh();
            // Against the revision this process read, so a write worked out
            // from a ruleset another process has moved past is refused.
            if ($store instanceof Revised) {
                $stored = $store->replace($fresh, $held?->revision);
                if ($stored === null) {
                    // Something else wrote first. This connection answers
                    // from what won, not from one it alone believes.
                    $fresh = $store->read() ?? $fresh;
                }
            } else {
                $store->write($fresh);
            }
            $store->refreshSucceeded();
            $this->lastError = null;

            return $fresh;
        } catch (RopiaError $failure) {
            if ($store instanceof Explained) {
                $store->refreshFailedBecause($failure);
            } else {
                $store->refreshFailed();
            }
            $this->lastError = $failure;

            return $held;
        }
    }

    /** The last failure, or null when the last contact with Ropia succeeded. */
    public function lastError(): ?RopiaError
    {
        return $this->lastError;
    }

    /** Whether the ruleset held is old enough to ask for a newer one. */
    private function due(?Snapshot $held): bool
    {
        return $held === null
            || (microtime(true) - $held->confirmedAt) * 1000 >= $this->settings->pollIntervalMs;
    }

    /**
     * How long the rest of the fleet waits after a refresh that failed: the
     * poll interval, but never less than the time one attempt may take, so a
     * Ropia that is timing out is not asked again by the next request.
     */
    private function quietSeconds(): int
    {
        return (int) ceil(max($this->settings->pollIntervalMs, $this->settings->requestTimeoutMs) / 1000);
    }
}
