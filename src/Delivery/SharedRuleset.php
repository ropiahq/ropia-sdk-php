<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\Settings;

/**
 * The copy of the ruleset every worker beside this one reads.
 *
 * Writing it is a decision, not a copy: peers write the same file, and one
 * worked out from a ruleset a peer has already moved past would take every
 * reader backwards. Each write says what it read, so a store that keeps
 * revisions can refuse one that no longer applies, and what the store gives
 * back is what this process goes on to answer from.
 */
final class SharedRuleset
{
    /** What this process is answering from, read from the store on first use. */
    private ?Snapshot $snapshot = null;

    public function __construct(
        private readonly Settings $settings,
        private readonly StreamBinding $binding,
    ) {
    }

    /** Forgets what this process believed, so the store is read again. */
    public function forget(): void
    {
        $this->snapshot = null;
    }

    /** What is answering evaluations, from this stream or from the store before it opened. */
    public function current(): ?Snapshot
    {
        return $this->snapshot ??= $this->settings->store->read();
    }

    /**
     * Takes a document into use and writes it where every worker reads.
     *
     * @param array<string, mixed> $document
     */
    public function take(array $document, bool $whole = true): void
    {
        // Twice at most, and only a whole ruleset may be offered again: one a
        // patch produced was worked out from what a peer may have corrected.
        for ($attempt = 0; $attempt < ($whole ? 2 : 1); $attempt++) {
            $held = $this->current();
            // A checksum says what a ruleset contains, never which environment
            // reads it, so it cannot authorise crossing from one to another.
            if ($this->binding->refuses($document)) {
                // Not this stream's binding at all.

                return;
            }
            if (
                !$this->binding->mayChange() && $held !== null
                && StreamBinding::isAnotherEnvironment($document, $held)
            ) {
                // The store has moved to a binding this stream is not part of,
                // and a delayed ruleset would roll every reader back onto it.

                return;
            }
            $moved = $held !== null && StreamBinding::isAnotherEnvironment($document, $held);
            // A whole ruleset settles what this connection serves even when it
            // changes nothing, or a later frame could still cross environments.
            $this->binding->settleOn((string) ($document['environmentKey'] ?? ''));
            if ($held !== null && !$moved && $document['version'] <= $held->version()) {
                return;
            }
            $snapshot = new Snapshot($document, microtime(true), checked: $moved ? null : $held?->checked());
            $stored = $this->put($snapshot, $held);
            if ($stored !== null) {
                $this->binding->settleOn((string) ($document['environmentKey'] ?? ''));
                // What the store gave back, carrying the revision it was
                // given, so the next write can say which one it read.
                $this->snapshot = $stored;
                // Something for the new environment is in use, so the move is
                // over.
                $this->binding->arrived();

                return;
            }
            // Someone else wrote first. Forget what this process believed and
            // look at the file again.
            $this->snapshot = null;
        }
        if (!$whole) {
            // What this patch was worked out from is not what the store
            // holds. Nothing here can be salvaged by writing it anyway.
            $this->snapshot = null;
        }
        // Still refused, so what this process holds is not shared: the next
        // stream starts from a whole ruleset rather than patching onto it.
    }

    /**
     * Puts a verified whole ruleset in place of the one held at its version,
     * and says whether every reader now sees it.
     *
     * A peer can write between reading and writing. Where that happens this
     * looks at what actually won: something newer or from another binding is
     * left alone, one that already says the same thing needs nothing, and
     * anything else is corrected against the winner.
     *
     * @param array<string, mixed> $document
     */
    public function replace(array $document): bool
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $held = $this->current();
            if ($held === null) {
                return false;
            }
            if (StreamBinding::isAnotherEnvironment($document, $held) || $held->version() > $document['version']) {
                return false;
            }
            if ($attempt > 0 && Document::sameRules($held->document, $document)) {
                return true;
            }
            $stored = $this->put(new Snapshot($document, microtime(true), checked: $held->checked()), $held);
            if ($stored !== null) {
                $this->snapshot = $stored;

                return true;
            }
            // A peer wrote first. Look at what actually won.
            $this->snapshot = null;
        }

        return false;
    }

    /** Only for the revision held, or another environment's file would look current. */
    public function confirm(): void
    {
        // A connection told its rules are current is serving that environment,
        // so this settles it: otherwise a delayed document may cross a binding.
        $held = $this->current();
        if ($held !== null) {
            $this->binding->settleOn($held->environmentKey());
            // This process reads its own copy, so that has to say so too.
            $this->snapshot = $held->with(confirmedAt: microtime(true));
        }
        $store = $this->settings->store;
        if ($store instanceof Revised) {
            $store->confirmAt($held?->revision);

            return;
        }
        $store->confirm();
    }

    public function checked(?Checked $word): void
    {
        $held = $this->current();
        if ($word === null || $held === null || !$word->isAbout($held) || !$word->isLaterThan($held->checked())) {
            return;
        }
        $this->snapshot = $held->with(checked: $word->at);
        if ($this->settings->store instanceof Dated) {
            $this->settings->store->checked($word);
        }
    }

    /**
     * Writes a ruleset where every worker reads it.
     *
     * @param Snapshot|null $from What this process read, so a store that
     * keeps revisions can refuse a write worked out from one it has moved
     * past. A store without that capability takes it as before.
     * @return Snapshot|null What the store now holds, or null where it
     * refused the write.
     */
    private function put(Snapshot $snapshot, ?Snapshot $from): ?Snapshot
    {
        $store = $this->settings->store;
        if ($store instanceof Revised) {
            return $store->replace($snapshot, $from?->revision);
        }
        $store->write($snapshot);

        return $snapshot;
    }
}
