<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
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

    private Moment $asked;

    private ?Checked $greeting = null;

    private bool $delivered = false;

    public function __construct(
        Settings $settings,
        Published $published,
        Poll $poll,
    ) {
        $this->asked = Moment::now();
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
                $this->arrived();

                return null;
            case 'ruleset-available':
                $url = $event->payload()['url'] ?? null;
                $this->updates->publishedAt(is_string($url) ? $url : null);
                $this->arrived();

                return null;
            case 'ruleset-current':
                $this->shared->confirm();
                $this->arrived();

                return null;
            case 'ruleset-patch':
                return $this->updates->patch($event->data);
            case 'heartbeat':
                return $this->heartbeat($event->payload());
            case 'credential-revoked':
                return $this->updates->revoked((string) ($event->payload()['reason'] ?? 'revoked'));
            case 'reconnect':
                $after = $event->payload()['afterMs'] ?? 0;

                return is_int($after) && $after >= 0 && $after <= 60_000 ? $after : 0;
        }

        return null;
    }

    public function delivered(): bool
    {
        return $this->delivered;
    }

    private function arrived(): void
    {
        $this->delivered = true;
        $this->shared->checked($this->greeting);
    }

    /**
     * @param array<string, mixed> $says
     * @return int|null Zero to reopen the stream.
     * @throws RopiaError
     */
    private function heartbeat(array $says): ?int
    {
        if ($this->asked->clocksParted()) {
            // When this was sent can no longer be told, so ask afresh.
            return 0;
        }
        $this->shared->checked(Checked::said($says['checked'] ?? null, $this->asked));
        $named = $says['version'] ?? 0;
        if (!is_int($named) || $named <= ($this->shared->current()?->version() ?? 0)) {
            $this->behind = 0;
            if ($named === $this->shared->current()?->version()) {
                $this->shared->confirm();
            }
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

    /** @throws RopiaError */
    public function proveIfDue(float $seconds): void
    {
        $this->updates->proveIfDue($seconds);
    }

    /**
     * Opens the record of a new connection. Ropia authenticates each one, so
     * what it sends down a connection it has just accepted is this
     * credential's environment now, whatever this process served before.
     */
    public function opened(?Moment $asked = null, ?string $said = null): void
    {
        $this->asked = $asked ?? Moment::now();
        $this->greeting = Checked::said($said, $this->asked);
        $this->delivered = false;
        $this->binding->opened();
    }
}
