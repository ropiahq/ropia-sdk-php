<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * One round of keeping the ruleset current without holding a connection.
 *
 * Every round asks Ropia where rulesets are published and then asks there,
 * coming back to Ropia itself when that stops answering or when nothing is
 * published. Asking again each round is the point: a process that kept the
 * answer would go on reading what the environment it has since left publishes.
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
     * Fetches the ruleset this credential reads now.
     *
     * Takes nothing. What this process holds is deliberately not part of the
     * question: a version belongs to an environment, so no validator and no
     * version number can stand in for reading the document.
     *
     * @return Snapshot The ruleset as it is now.
     * @throws RopiaError If nothing could be reached. The caller keeps
     * answering from the ruleset it already holds.
     */
    public function refresh(): Snapshot
    {
        // Discovered now, not taken from the store: a kept pointer names where
        // the environment that wrote it publishes, which may no longer be ours.
        try {
            $pointerUrl = $this->whereRulesetsArePublished();
        } catch (RopiaError $failure) {
            if ($failure->fatal) {
                throw $failure;
            }
            // Publishing is a convenience; Ropia always has the document. A
            // process holding nothing must start even when discovery is down.
            $pointerUrl = null;
        }
        if ($pointerUrl !== null) {
            try {
                return $this->fromPublished($pointerUrl);
            } catch (RopiaError $failure) {
                if ($failure->fatal) {
                    throw $failure;
                }
                // The published path may have been replaced. Ropia itself
                // always has the document, so ask it and resolve again next time.
                $pointerUrl = null;
            }
        }

        return $this->fromRopia($pointerUrl);
    }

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
    private function fromPublished(string $pointerUrl): Snapshot
    {
        $pointer = $this->published->pointer($pointerUrl);
        // No comparison: a version belongs to an environment, and the one a
        // credential has left answers to the same number. The document says.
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
    private function fromRopia(?string $pointerUrl): Snapshot
    {
        // No validator, ever. An ETag is a version and a 304 says "not
        // changed": neither says which environment, and only the document does.
        $headers = $this->settings->headers + ['Accept' => 'application/json'];
        $reply = $this->http->get($this->settings->rulesetUrl, $headers, $this->settings->requestTimeoutMs);
        if ($reply->status !== 200) {
            throw Rejection::of($reply);
        }

        return new Snapshot(Incoming::document($reply->body), microtime(true), $pointerUrl);
    }
}
