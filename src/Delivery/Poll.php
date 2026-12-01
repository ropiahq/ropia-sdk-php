<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Ruleset\Document;
use Ropia\Ruleset\RulesetError;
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
        $pointerUrl = $held === null ? $this->whereRulesetsArePublished() : $held->pointerUrl;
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
        if ($held !== null && $pointer['version'] <= $held->version()) {
            return new Snapshot($held->document, microtime(true), $pointerUrl);
        }

        return new Snapshot($this->published->document($pointer['url']), microtime(true), $pointerUrl);
    }

    /**
     * Asks Ropia itself, sending the version held so an unchanged ruleset
     * costs a short answer rather than a whole document.
     *
     * @throws RopiaError If Ropia refused, or sent a ruleset that could not be read.
     */
    private function fromRopia(?Snapshot $held, ?string $pointerUrl): Snapshot
    {
        $headers = $this->settings->headers + ['Accept' => 'application/json'];
        if ($held !== null) {
            $headers['If-None-Match'] = '"' . $held->version() . '"';
        }
        $reply = $this->http->get($this->settings->rulesetUrl, $headers, $this->settings->requestTimeoutMs);
        if ($reply->status === 304 && $held !== null) {
            return new Snapshot($held->document, microtime(true), $pointerUrl);
        }
        if ($reply->status !== 200) {
            throw Rejection::of($reply);
        }
        try {
            return new Snapshot(Document::parse($reply->body), microtime(true), $pointerUrl);
        } catch (RulesetError $refusal) {
            throw new RopiaError('RULESET_REJECTED', $refusal->getMessage(), cause: $refusal);
        }
    }
}
