<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\Patch;
use Ropia\Ruleset\RulesetError;
use Ropia\Settings;

/**
 * The ruleset a stream keeps current: what each message down the stream means,
 * and what it does to the copy every worker reads.
 */
final class StreamedRuleset
{
    private ?Snapshot $held = null;

    /**
     * Whether this credential has moved to another environment and has yet to
     * acquire a ruleset for it. Until it does, what the store holds belongs
     * to the environment it has left, and nothing of it may be used: that
     * snapshot's pointer names where the old environment publishes, and
     * asking there confirms the very ruleset this process is leaving behind.
     */
    private bool $moved = false;

    /**
     * Which environment this stream has actually served, once it has served
     * one. A ruleset for any other belongs to a binding this stream is not
     * part of, whatever its checksum says.
     */
    private ?string $binding = null;

    /** Which connection this is. Ropia authenticates each one. */
    private int $connection = 0;

    /**
     * The connection that last settled what this process is serving. A
     * connection Ropia has just accepted may settle it; once it has, its
     * later frames may not change it again, because a frame arriving late on
     * a connection says nothing about what the credential reads now.
     */
    private int $settledOn = -1;

    /** Heartbeats in a row that named a version newer than the one held. */
    private int $behind = 0;

    /**
     * How many changes may be taken as patches before this process proves
     * what it holds against the whole published document.
     *
     * A patch is believed rather than checked: the ruleset it makes was never
     * received as a whole, so there is nothing to take a checksum over.
     *
     * This is where proving is attempted, not a limit on how far wrong this
     * process can go. A wrong patch followed by no further changes is never
     * checked, because changes are what make it due, and nothing published or
     * a Ropia that cannot be reached leaves nothing to check against. What it
     * buys is that a difference becomes something said out loud.
     */
    private const PROVE_AFTER_PATCHES = 20;

    /** Patches taken since the last ruleset this process proved for itself. */
    private int $sinceProved = 0;

    /** Whether enough has changed that a proof is owed at the next quiet moment. */
    private bool $proofDue = false;

    /**
     * Whether a heartbeat has been seen since the proof came due. Ropia writes
     * one every fifteen seconds, and it is the stream saying it has nothing
     * else for this process right now.
     */
    private bool $proofReady = false;

    /** Proofs in a row that did not verify what is held. */
    private int $proofFailures = 0;

    /** No proof is attempted before this time, as seconds since the epoch. */
    private float $proveNotBefore = 0.0;

    public function __construct(
        private readonly Settings $settings,
        private readonly Published $published,
        private readonly Poll $poll,
    ) {
    }

    /** What is answering evaluations, from this stream or from the store before it opened. */
    public function held(): ?Snapshot
    {
        return $this->held ??= $this->settings->store->read();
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

        // Never. A resume offers a version, and the only answer it can get
        // back is a version: Ropia says "what you hold is current" without
        // saying which environment that is current for. A credential moved
        // while this process was away, or before it started, can read another
        // environment sitting at the same version, and the confirmation would
        // then confirm rules belonging to the environment it has left.
        //
        // Every connection therefore starts from a whole ruleset, which says
        // which environment it is for. That costs a ruleset where a
        // confirmation would have done, and it is the only thing today's API
        // offers that actually establishes the binding.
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
                $this->adopt(Incoming::document($event->data));

                return null;
            case 'ruleset-available':
                $url = $event->payload()['url'] ?? null;
                if (is_string($url)) {
                    $published = null;
                    try {
                        $published = $this->published->document($url);
                    } catch (RopiaError) {
                        // Published where Ropia said, but not readable from
                        // there. Ropia itself always has it.
                    }
                    if ($published !== null) {
                        // Outside the catch above. Taking it into use can say
                        // RULESET_DIVERGED, and catching that here would read
                        // a difference this process just found and corrected
                        // as a download that failed, then go and ask Ropia
                        // for what it already has.
                        $this->adopt($published);

                        return null;
                    }
                }
                // Ropia is asked for the whole ruleset. That is an
                // acquisition, not a verification: it says which environment
                // this credential reads, and nothing about whether the rules
                // the patches built were right. A proof that is due stays
                // due.
                $this->adopt($this->poll->refresh($this->moved ? null : $this->held())->document, verified: false);

                return null;
            case 'ruleset-current':
                $this->confirmHeld();

                return null;
            case 'ruleset-patch':
                return $this->patch($event->data);
            case 'heartbeat':
                return $this->heartbeat($event->payload()['version'] ?? 0);
            case 'credential-revoked':
                return $this->revoked((string) ($event->payload()['reason'] ?? 'revoked'));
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
        if (!is_int($named) || $named <= ($this->held()?->version() ?? 0)) {
            $this->behind = 0;
            // Ropia naming the version this process holds is proof it is still
            // the newest, which is what keeps the workers beside it from polling.
            $this->confirmHeld();
            // Noted, not acted on. A heartbeat can share one read with the
            // ruleset behind it, so this is the moment a proof becomes
            // sensible, not the moment to spend two HTTP requests: the stream
            // calls back once nothing is left waiting.
            //
            // Only while one is owed. A heartbeat seen before any patches is
            // not a quiet moment for a proof that did not exist yet, and
            // keeping it would let the twentieth patch spend two requests on
            // the strength of something that happened long before it.
            $this->proofReady = $this->proofDue;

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
        $held = $this->held();
        if ($held !== null && $patch['version'] <= $held->version()) {
            return null;
        }
        if ($held === null || $patch['base'] !== $held->version()) {

            return 0;
        }
        try {
            $patched = Patch::applyTo($held->document, $patch);
        } catch (RulesetError) {
            // A patch this process cannot apply is not a reason to stop. What
            // is held still answers; the stream reopens and asks for a whole
            // ruleset, exactly as it does for a patch onto a version it does
            // not have. Left to escape, this ends the sync process.

            return 0;
        }
        $this->take($patched, whole: false);
        $this->sinceProved++;
        // Marked, not done here. Proving reaches the network twice, and this
        // runs on the thread reading the stream: doing it now would hold up
        // the next patch, and a kill switch among them, for as long as those
        // requests take. It happens at the next quiet moment instead.
        if ($this->sinceProved >= self::PROVE_AFTER_PATCHES) {
            $this->proofDue = true;
        }

        return null;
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
    public function proveIfDue(float $seconds): void
    {
        // Proving reaches the network twice. A caller asking for whatever has
        // already arrived is between pieces of its own work and must not pay
        // for that; the proof stays owed, and the next call with time to
        // spend takes it.
        if ($seconds <= 0 || !$this->proofDue || !$this->proofReady || microtime(true) < $this->proveNotBefore) {
            return;
        }
        $this->prove($seconds);
    }

    /**
     * Checks what this process holds against the published ruleset, and puts
     * it right if they differ.
     *
     * @throws RopiaError When they differed. The right ruleset is in place
     * before this raises: the stream reopens, and the difference is on the
     * record rather than nowhere.
     */
    private function prove(float $seconds): void
    {
        if ($this->held() === null) {
            $this->provedNothing();

            return;
        }
        // One budget across both requests, so a proof cannot cost the caller
        // twice what it gave.
        $deadline = microtime(true) + $seconds;
        $remaining = static function () use ($deadline): float {
            return ($deadline - microtime(true)) * 1000;
        };
        try {
            // Half to finding where it is published, so the rest is still
            // there to fetch it with. Spending the whole allowance on the
            // first request leaves the second one a millisecond.
            $url = $this->poll->whereThisVersionIsPublished(max(1, (int) round($remaining() / 2)));
            $left = $remaining();
            if ($left <= 0) {
                // The budget is gone. Nothing is proved, and the next call
                // with time to spend picks it up.
                $this->provedNothing();

                return;
            }
            $published = $url === null ? null : $this->published->document($url, max(1, (int) round($left)));
        } catch (RopiaError $failure) {
            // Not proved this time. What is held still answers, and a delay
            // Ropia asked for is waited out rather than ignored.
            $this->provedNothing($failure);

            return;
        } catch (RulesetError) {
            $this->provedNothing();

            return;
        }
        if ($published === null) {
            $this->provedNothing();

            return;
        }
        try {
            $installed = $this->install($published);
        } catch (RopiaError $diverged) {
            // The published ruleset is in place before this is raised, so
            // what is held has been proved even though it had to be replaced.
            $this->proved();

            throw $diverged;
        }
        if ($installed) {
            $this->proved();
        } else {
            $this->provedNothing();
        }
    }

    /** Records that what is held is a whole ruleset this process verified. */
    private function proved(): void
    {
        $this->sinceProved = 0;
        $this->proofDue = false;
        $this->proofReady = false;
        $this->proofFailures = 0;
        $this->proveNotBefore = 0.0;
    }

    /**
     * Takes a whole ruleset and, when it became the rules in use, starts the
     * count towards the next proof again. One ignored for being older proves
     * nothing about the rules that are answering.
     *
     * @param array<string, mixed> $document
     * @throws RopiaError When what was held differed from what was published.
     */
    private function adopt(array $document, bool $verified = true): void
    {
        try {
            $installed = $this->install($document);
        } catch (RopiaError $diverged) {
            $this->proved();

            throw $diverged;
        }
        if ($installed && $verified) {
            $this->proved();
        }
    }

    /**
     * Records that a proof did not verify what is held, and waits longer
     * before the next, so a deployment with nothing published does not ask
     * again on every change.
     */
    private function provedNothing(?RopiaError $failure = null): void
    {
        $ceiling = min($this->settings->retryMaxMs, $this->settings->retryBaseMs * 2 ** min($this->proofFailures, 20));
        $this->proofFailures++;
        $wait = random_int(0, (int) $ceiling);
        if ($failure?->retryAfterMs !== null) {
            $wait = max($failure->retryAfterMs, $wait);
        }
        $this->proveNotBefore = microtime(true) + $wait / 1000;
    }

    /**
     * Takes a whole ruleset, which carries a checksum over its own text, and
     * says whether what is held now came from it.
     *
     * It reads what is held when it is called rather than being told, so a
     * ruleset fetched while patches kept arriving is judged against the rules
     * those patches left.
     *
     * @param array<string, mixed> $document
     * @return bool True when the rules in use are now this ruleset's; false
     * when it is older than what is held and so says nothing about them.
     * @throws RopiaError When what was held differed from what was published.
     */
    private function install(array $document): bool
    {
        $held = $this->held();
        if ($held === null || self::isAnotherEnvironment($document, $held) || $document['version'] > $held->version()) {
            $this->take($document);

            return true;
        }
        if ($document['version'] < $held->version()) {
            return false;
        }
        if (Document::sameRules($held->document, $document)) {
            // The rules agree, but the headers need not: a patched ruleset
            // carries the checksum the patch gave it, and the next patch will
            // name the published one as the document it was worked out from.
            // Keeping the patched header would make the very next legitimate
            // patch fail its base check.
            $this->replaceHeld($document);

            return true;
        }
        // The same version, holding different rules. Only a patch can produce
        // that, and this process has been answering from something nobody
        // else has. The published ruleset is the one everybody agrees on.
        if (!$this->replaceHeld($document)) {
            // A peer installed something newer, or another binding, while
            // this was being worked out. That supersedes the difference, and
            // saying a ruleset "has been replaced" when it was not would be
            // worse than saying nothing.
            return true;
        }

        throw new RopiaError(
            'RULESET_DIVERGED',
            'What this process held as ruleset version ' . $held->version()
            . ' is not what Ropia published. It has been replaced.',
        );
    }

    /**
     * @return int|null Zero to open a fresh stream when the credential now
     * reads another environment, whose versions start again from one.
     * @throws RopiaError When the credential is no longer valid at all.
     */
    private function revoked(string $reason): ?int
    {
        if ($reason !== 'environment-changed') {
            throw new RopiaError('CREDENTIAL_REVOKED', "This credential is no longer valid ($reason).", fatal: true);
        }
        $this->held = null;
        $this->moved = true;
        $this->binding = null;

        return 0;
    }

    /**
     * Takes a document into use and writes it where every worker reads.
     *
     * @param array<string, mixed> $document
     */
    private function take(array $document, bool $whole = true): void
    {
        // Twice at most: once against what this process believed, and once
        // against what the store turned out to hold. A write refused because
        // a peer moved the store on must not leave this process serving a
        // version the file does not have, with every worker reading it left
        // behind.
        //
        // Only a whole ruleset may be offered again. One a patch produced was
        // worked out from the ruleset this process had, and a peer that wrote
        // first may have corrected exactly that: reapplying it would undo the
        // correction while looking like an ordinary move forward.
        for ($attempt = 0; $attempt < ($whole ? 2 : 1); $attempt++) {
            $held = $this->held();
            // A checksum says what a ruleset contains. It says nothing about
            // which environment this credential reads now, so it cannot
            // authorise replacing one environment's rules with another's.
            // Two things can: this stream being told its credential moved, or
            // this stream never having served an environment yet.
            if (!$this->allowedToBind() && $this->binding !== null && !self::isFor($document, $this->binding)) {
                // Not this stream's binding at all.

                return;
            }
            if (!$this->allowedToBind() && $this->binding !== null && $held !== null && self::isAnotherEnvironment($document, $held)) {
                // The store has moved to a binding this stream is not part
                // of. A delayed ruleset from the environment it left would
                // otherwise roll every reader back onto it.

                return;
            }
            $moved = $held !== null && self::isAnotherEnvironment($document, $held);
            // Receiving a whole ruleset settles what this connection is
            // serving, whether or not it changes anything. One that matches
            // what is already held changes nothing and would otherwise leave
            // the connection unsettled, so a later frame on it could still
            // cross to another environment.
            $this->bindTo((string) ($document['environmentKey'] ?? ''));
            if ($held !== null && !$moved && $document['version'] <= $held->version()) {
                return;
            }
            // Another environment brings its own pointer as well as its own
            // versions: where the one before it published is nothing to do
            // with this one.
            $snapshot = new Snapshot($document, microtime(true), $moved ? null : $held?->pointerUrl);
            $stored = $this->put($snapshot, $held);
            if ($stored !== null) {
                $this->bindTo((string) ($document['environmentKey'] ?? ''));
                // What the store gave back, carrying the revision it was
                // given, so the next write can say which one it read.
                $this->held = $stored;
                // Something for the new environment is in use, so the move is
                // over.
                $this->moved = false;

                return;
            }
            // Someone else wrote first. Forget what this process believed and
            // look at the file again.
            $this->held = null;
        }
        if (!$whole) {
            // What this patch was worked out from is not what the store
            // holds. Nothing here can be salvaged by writing it anyway.
            $this->held = null;
        }
        // Still refused, so what this process has is not what everybody else
        // has. The next stream starts from a whole ruleset rather than
        // patching onto something nobody shares.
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
    private function replaceHeld(array $document): bool
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $held = $this->held();
            if ($held === null) {
                return false;
            }
            if (self::isAnotherEnvironment($document, $held) || $held->version() > $document['version']) {
                return false;
            }
            if ($attempt > 0 && Document::sameRules($held->document, $document)) {
                return true;
            }
            $stored = $this->put(new Snapshot($document, microtime(true), $held->pointerUrl), $held);
            if ($stored !== null) {
                $this->held = $stored;

                return true;
            }
            // A peer wrote first. Look at what actually won.
            $this->held = null;
        }

        return false;
    }

    /**
     * Opens the record of a new connection. Ropia authenticates each one, so
     * what it sends down a connection it has just accepted is this
     * credential's environment now, whatever this process served before.
     */
    public function opened(): void
    {
        $this->connection++;
        // Nothing settled yet on this one.
        $this->settledOn = -1;
    }

    /**
     * Whether this process may record a different environment than the one it
     * has been serving.
     *
     * Either it was told its credential moved, or this connection is newer
     * than the one that recorded the binding — Ropia accepted it knowing
     * which environment the credential reads. A delayed ruleset arriving on
     * the connection that recorded the binding is neither.
     */
    private function allowedToBind(): bool
    {
        return $this->moved || $this->binding === null || $this->settledOn !== $this->connection;
    }

    /** Records which environment this process is serving, and from where. */
    private function bindTo(string $environmentKey): void
    {
        $this->binding = $environmentKey !== '' ? $environmentKey : null;
        $this->settledOn = $this->connection;
    }

    /**
     * Says the ruleset this process holds is still the newest, which is what
     * keeps the workers beside it from polling for one they already have.
     * Only for the revision actually held: a stream still serving the
     * environment its credential has left must not keep another binding's
     * file looking current.
     */
    private function confirmHeld(): void
    {
        // A resumed connection told its rules are current is serving that
        // environment just as surely as one sent a whole ruleset, so this is
        // where it settles what it serves. Without it, a delayed document on
        // this same connection looks like the first thing it ever served and
        // is allowed to cross a binding.
        $held = $this->held();
        if ($held !== null) {
            $this->bindTo($held->environmentKey());
        }
        $store = $this->settings->store;
        if ($store instanceof Revised) {
            $store->confirmAt($held?->revision);

            return;
        }
        $store->confirm();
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

    /**
     * Whether a ruleset belongs to a different environment from the one held.
     *
     * A credential that is moved reads another environment, whose versions
     * start again from one. Comparing those numbers with the ones held would
     * discard the new environment's first ruleset as older and leave this
     * process serving the environment it no longer belongs to.
     *
     * @param array<string, mixed> $document
     */
    /**
     * Whether a ruleset belongs to the environment named.
     *
     * @param array<string, mixed> $document
     */
    private static function isFor(array $document, string $environmentKey): bool
    {
        $incoming = (string) ($document['environmentKey'] ?? '');

        return $incoming === '' || $incoming === $environmentKey;
    }

    private static function isAnotherEnvironment(array $document, Snapshot $held): bool
    {
        $incoming = (string) ($document['environmentKey'] ?? '');

        return $incoming !== '' && $incoming !== $held->environmentKey();
    }
}
