<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\Patch;
use Ropia\Ruleset\RulesetError;
use Ropia\Settings;

/**
 * The ruleset a stream keeps current: what each message down the stream means,
 * and what it does to the copy every worker reads.
 */
final class StreamedRuleset
{
    private readonly StreamBinding $binding;

    private readonly SharedRuleset $shared;

    /** Heartbeats in a row that named a version newer than the one held. */
    private int $behind = 0;

    private readonly RulesetUpdates $updates;

    public function __construct(
        Settings $settings,
        Published $published,
        Poll $poll,
    ) {
        $this->binding = new StreamBinding();
        $this->shared = new SharedRuleset($settings, $this->binding);
        $this->updates = new RulesetUpdates(
            $this->shared,
            new RulesetCheck(new ProofSchedule($settings), new PublishedCopy($poll, $published)),
            $this->binding,
            $published,
            $poll,
        );
    }

    /** What is answering evaluations, from this stream or from the store before it opened. */
    public function held(): ?Snapshot
    {
        return $this->shared->current();
    }

    /**
     * What to tell Ropia this process already holds, so it can send only what
     * has changed since.
     *
     * @return string|null Null when the stream must start from a whole
     * document. Asking resets that, because the request is being made now.
     */
    public function lastEventId(): ?string
    {
        $this->behind = 0;

        // Never: a resume's answer is a version, and a version does not say
        // which environment it is for. Only a whole ruleset establishes that.
        return null;
    }

    /**
     * Acts on one message.
     *
     * @return int|null How long to wait before opening the stream again, when
     * this message means it should be. Null while it may stay open.
     * @throws RopiaError If the ruleset cannot be read, or the credential is
     * no longer valid.
     */
    public function apply(ServerEvent $event): ?int
    {
        switch ($event->event) {
            case 'ruleset':
                $this->updates->adopt(Incoming::document($event->data));

                return null;
            case 'ruleset-available':
                $url = $event->payload()['url'] ?? null;
                $this->updates->publishedAt(is_string($url) ? $url : null);

                return null;
            case 'ruleset-current':
                $this->shared->confirm();

                return null;
            case 'ruleset-patch':
                return $this->patch($event->data);
            case 'heartbeat':
                return $this->heartbeat($event->payload()['version'] ?? 0);
            case 'credential-revoked':
                return $this->updates->revoked((string) ($event->payload()['reason'] ?? 'revoked'));
            case 'reconnect':
                $after = $event->payload()['afterMs'] ?? 0;

                return is_int($after) && $after >= 0 && $after <= 60_000 ? $after : 0;
        }

        return null;
    }

    /**
     * Notices that Ropia keeps naming a version this process has not been
     * sent.
     *
     * @return int|null Zero to open a fresh stream, once it has happened twice
     * in a row, which rules out a ruleset that is merely on its way.
     * @throws RopiaError When a proof taken here found what was held was not
     * what Ropia published.
     */
    private function heartbeat(mixed $named): ?int
    {
        if (!is_int($named) || $named <= ($this->shared->current()?->version() ?? 0)) {
            $this->behind = 0;
            // Ropia naming the version this process holds is proof it is still
            // the newest, which is what keeps the workers beside it from polling.
            $this->shared->confirm();
            // A heartbeat can share a read with the ruleset behind it, so this
            // is when a proof becomes sensible, not when to spend two requests.
            $this->updates->quiet();

            return null;
        }
        $this->behind++;
        if ($this->behind < 2) {
            return null;
        }

        return 0;
    }

    /**
     * Applies a patch, or asks for a whole document when it cannot be.
     *
     * @return int|null Zero to reopen the stream when the patch is onto a
     * version this process does not hold.
     */
    private function patch(string $data): ?int
    {
        try {
            $patch = Patch::parse($data);
        } catch (RulesetError) {
            return 0;
        }
        $held = $this->shared->current();
        if ($held !== null && $patch['version'] <= $held->version()) {
            return null;
        }
        if ($held === null || $patch['base'] !== $held->version()) {
            return 0;
        }
        try {
            $patched = Patch::applyTo($held->document, $patch);
        } catch (RulesetError) {
            // Not a reason to stop: what is held still answers and the stream
            // reopens. Left to escape, this ends the sync process.

            return 0;
        }
        $this->shared->take($patched, whole: false);
        $this->updates->patchTaken();

        return null;
    }

    /**
     * Opens the record of a new connection. Ropia authenticates each one, so
     * what it sends down a connection it has just accepted is this
     * credential's environment now, whatever this process served before.
     */
    /**
     * Checks what is held against the published ruleset, if one is owed and
     * the caller has time to spend on it.
     *
     * @throws RopiaError When what is held differed from what was published.
     */
    public function proveIfDue(float $seconds): void
    {
        $this->updates->proveIfDue($seconds);
    }

    public function opened(): void
    {
        $this->binding->opened();
    }
}
