<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * When a proof is owed, and when there is a quiet moment to take it in.
 *
 * This decides the timing and nothing else: what is held, and what checking it
 * involves, belong to `StreamedRuleset`. A proof reaches the network twice, so
 * the point of keeping the timing apart is that every rule about when to spend
 * that is in one place and readable on its own.
 */
final class ProofSchedule
{
    /** A patched ruleset cannot be checksummed, so the whole one is checked this often. */
    private const AFTER_PATCHES = 20;

    /** Patches taken since the last ruleset this process proved for itself. */
    private int $sinceProved = 0;

    /** Whether enough has changed that a proof is owed at the next quiet moment. */
    private bool $due = false;

    private bool $ready = false;

    /** Proofs in a row that did not verify what is held. */
    private int $failures = 0;

    /** An hrtime reading, not microtime: the wall clock can be corrected. */
    private float $notBefore = 0.0;

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * Counts a patch towards the next proof.
     *
     * Marked, not acted on. Proving reaches the network twice, and patches
     * arrive on the thread reading the stream: proving here would hold up the
     * next patch, and a kill switch among them, for as long as those requests
     * take.
     */
    public function patchTaken(): void
    {
        $this->sinceProved++;
        if ($this->sinceProved >= self::AFTER_PATCHES) {
            $this->due = true;
        }
        $this->ready = false;
    }

    /**
     * Notes that the stream has nothing else waiting.
     *
     * Only while a proof is owed. A heartbeat seen before any patches is not a
     * quiet moment for a proof that did not exist yet, and keeping it would
     * let the twentieth patch spend two requests on the strength of something
     * that happened long before it.
     */
    public function quiet(): void
    {
        $this->ready = $this->due;
    }

    /**
     * Whether it is time to check the rules this process holds: one check is
     * owed, the stream is quiet, and any wait after a failure is over.
     *
     * @param float $seconds What the caller is willing to spend. A caller
     * between pieces of its own work gives nothing, and the proof stays owed
     * for the next call that has time.
     */
    public function mayProve(float $seconds): bool
    {
        return $seconds > 0 && $this->due && $this->ready && hrtime(true) >= $this->notBefore;
    }

    /** Records that what is held is a whole ruleset this process verified. */
    public function proved(): void
    {
        $this->sinceProved = 0;
        $this->due = false;
        $this->ready = false;
        $this->failures = 0;
        $this->notBefore = 0.0;
    }

    /**
     * Records that a proof did not verify what is held, and waits longer
     * before the next, so a deployment with nothing published does not ask
     * again on every change.
     */
    public function provedNothing(?RopiaError $failure = null): void
    {
        $ceiling = min($this->settings->retryMaxMs, $this->settings->retryBaseMs * 2 ** min($this->failures, 20));
        $this->failures++;
        $wait = random_int(0, (int) $ceiling);
        if ($failure?->retryAfterMs !== null) {
            $wait = max($failure->retryAfterMs, $wait);
        }
        $this->notBefore = hrtime(true) + $wait * 1e6;
    }
}
