<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;

/**
 * When to check what this process holds against the ruleset Ropia published,
 * and what the answer means for the next check.
 *
 * The check costs two requests, so it is only ever taken out of a moment the
 * caller offered. A check that could not be taken leaves what is held
 * answering and stays owed.
 */
final class RulesetCheck
{
    public function __construct(
        private readonly ProofSchedule $schedule,
        private readonly PublishedCopy $copy,
    ) {
    }

    /** Counts a patch towards the next check. */
    /** Counts a patch towards the next check. */
    public function patchTaken(): void
    {
        $this->schedule->patchTaken();
    }

    /** Records that what is held is a whole ruleset this process verified. */
    public function proved(): void
    {
        $this->schedule->proved();
    }

    /** Notes that the stream has nothing else waiting. */
    public function quiet(): void
    {
        $this->schedule->quiet();
    }

    /**
     * Proves what is held, if one is owed and nothing is waiting.
     *
     * Called where the stream is known to be quiet: Ropia writes a heartbeat
     * every fifteen seconds, so just after one is the longest this process
     * can expect to go without a message. Nothing is ever lost by proving
     * here; at worst a message that arrives meanwhile waits for it.
     *
     * @throws RopiaError When what is held differed from what was published.
     */
    public function ifDue(float $seconds, SharedRuleset $shared, callable $install): void
    {
        if (!$this->schedule->mayProve($seconds)) {
            return;
        }
        $this->run($seconds, $shared, $install);
    }

    /**
     * Checks what this process holds against the published ruleset, and puts
     * it right if they differ.
     *
     * @throws RopiaError When they differed. The right ruleset is in place
     * before this raises: the stream reopens, and the difference is on the
     * record rather than nowhere.
     */
    private function run(float $seconds, SharedRuleset $shared, callable $install): void
    {
        if ($shared->current() === null) {
            $this->schedule->provedNothing();

            return;
        }
        $failure = null;
        $published = $this->copy->within($seconds, $failure);
        if ($published === null) {
            // Not proved this time. What is held still answers, and a delay
            // Ropia asked for is waited out rather than ignored.
            $this->schedule->provedNothing($failure);

            return;
        }
        try {
            $installed = $install($published);
        } catch (RopiaError $diverged) {
            // The published ruleset is in place before this is raised, so
            // what is held has been proved even though it had to be replaced.
            $this->schedule->proved();

            throw $diverged;
        }
        if ($installed) {
            $this->schedule->proved();
        } else {
            $this->schedule->provedNothing();
        }
    }
}
