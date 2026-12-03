<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * One round of keeping the ruleset current without holding a connection.
 *
 * It asks Ropia once where rulesets are published and then asks there, coming
 * back to Ropia only when that stops answering or when nothing is published.
 * This is the path that works in every PHP deployment, because it needs
 * nothing of the process but the moment it is already running in.
 */
final class Poll
{

    public function __construct(
        private readonly Settings $settings,
        private readonly Http $http,
        private readonly Published $published,
    ) {
    }

    /**
     * Fetches whatever is newer than the ruleset held.
     *
     * @param Snapshot|null $held What this process holds, or null when it
     * holds nothing yet.
     * @return Snapshot The newest ruleset, or the one held with the time
     * Ropia last confirmed it updated.
     * @throws RopiaError If nothing could be reached. The caller keeps
     * answering from the ruleset it already holds.
     */
    public function refresh(?Snapshot $held): Snapshot
    {
        // Discovered now, not taken from the store. A pointer kept beside a
        // ruleset names where the environment that wrote it publishes, and a
        // credential that has since moved reads somewhere else entirely.
        // Discovery is authenticated, so what it answers is this credential's
        // environment.
        $pointerUrl = null;
        {
            try {
                $pointerUrl = $this->whereRulesetsArePublished();
            } catch (RopiaError $failure) {
                if ($failure->fatal) {
                    throw $failure;
                }
                // Where rulesets are published is a convenience. Ropia itself
                // always has the document, and a process with nothing held —
                // a fresh one, or one whose credential has just moved to
                // another environment — must still be able to get started
                // when discovery is the thing that is down.
                $pointerUrl = null;
            }
        }
        if ($pointerUrl !== null) {
            try {
                return $this->fromPublished($pointerUrl, $held);
            } catch (RopiaError $failure) {
                if ($failure->fatal) {
                    throw $failure;
                }
                // The published path may have been replaced. Ropia itself
                // always has the document, so ask it and resolve again next time.
                $pointerUrl = null;
            }
        }

        return $this->fromRopia($held, $pointerUrl);
    }

    /**
     * Asks Ropia where published rulesets are listed.
     *
     * @return string|null Null when Ropia publishes none, in which case the
     * document comes from Ropia itself.
     * @throws RopiaError If Ropia refused the request.
     */
    /**
     * Where the document for the newest version is published, for a process
     * proving what it holds.
     *
     * @return string|null Null where Ropia publishes nothing to download.
     * @throws RopiaError If Ropia refused the request. A refusal that asks
     * for a delay has to reach the caller: answering null here made every
     * throttled lookup look like "nothing is published", and the next change
     * asked again regardless of what Ropia said.
     */
    public function whereThisVersionIsPublished(?int $timeoutMs = null): ?string
    {
        $reply = $this->http->get(
            $this->settings->deliveryUrl,
            $this->settings->headers + ['Accept' => 'application/json'],
            min($timeoutMs ?? $this->settings->requestTimeoutMs, $this->settings->requestTimeoutMs),
        );
        // A Ropia from before published delivery existed.
        if ($reply->status === 404) {
            return null;
        }
        if ($reply->status !== 200) {
            throw Rejection::of($reply);
        }
        $documentUrl = $reply->json()['documentUrl'] ?? null;

        return is_string($documentUrl) ? $documentUrl : null;
    }

    private function whereRulesetsArePublished(): ?string
    {
        $reply = $this->http->get(
            $this->settings->deliveryUrl,
            $this->settings->headers + ['Accept' => 'application/json'],
            $this->settings->requestTimeoutMs,
        );
        // A Ropia from before published delivery existed.
        if ($reply->status === 404) {
            return null;
        }
        if ($reply->status !== 200) {
            throw Rejection::of($reply);
        }
        $pointerUrl = $reply->json()['pointerUrl'] ?? null;

        return is_string($pointerUrl) ? $pointerUrl : null;
    }

    /**
     * Takes the newest version from where Ropia publishes it.
     *
     * @throws RopiaError If the published path could not be read.
     */
    private function fromPublished(string $pointerUrl, ?Snapshot $held): Snapshot
    {
        $pointer = $this->published->pointer($pointerUrl);
        // No comparison. A pointer carries a version, and a version belongs to
        // an environment: "the same number as what I hold" is answered the
        // same way by the environment this credential has just left. The
        // document says which environment it is for, so the document is what
        // is read.
        return new Snapshot($this->published->document($pointer['url']), microtime(true), $pointerUrl);
    }

    /**
     * Asks Ropia itself for the whole ruleset.
     *
     * Nothing shorter will do. The cheap question — "is version 5 still
     * current?" — names a version, and a version belongs to an environment:
     * a credential that has moved to another one sitting at the same version
     * would be told yes about rules it should no longer be serving.
     *
     * @throws RopiaError If Ropia refused, or sent a ruleset that could not be read.
     */
    private function fromRopia(?Snapshot $held, ?string $pointerUrl): Snapshot
    {
        // No validator, ever. An ETag here is the ruleset's version, and the
        // answer to it is "not changed" — neither says which environment. A
        // credential that has moved to another environment sitting at the
        // same version answers 304 to the number this process is holding, and
        // the rules it has just been told are current belong to the
        // environment it has left. Nothing short of the document establishes
        // which environment this credential reads.
        $headers = $this->settings->headers + ['Accept' => 'application/json'];
        $reply = $this->http->get($this->settings->rulesetUrl, $headers, $this->settings->requestTimeoutMs);
        if ($reply->status !== 200) {
            throw Rejection::of($reply);
        }

        return new Snapshot(Incoming::document($reply->body), microtime(true), $pointerUrl);
    }
}
