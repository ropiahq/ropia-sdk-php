<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/** One round of keeping the ruleset current without holding a connection. */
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
        $asked = Moment::now();
        try {
            $reply = $this->newest();
        } catch (RopiaError $failure) {
            if ($failure->fatal) {
                throw $failure;
            }
            // Publishing is a convenience; Ropia always has the document. A
            // process holding nothing must start even when this is down.
            $reply = null;
        }
        $documentUrl = $reply?->json()['documentUrl'] ?? null;
        if (is_string($documentUrl)) {
            try {
                return $this->fetched($this->published->document($documentUrl), $reply, $asked);
            } catch (RopiaError $failure) {
                if ($failure->fatal) {
                    throw $failure;
                }
            }
        }

        return $this->fromRopia();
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
        $documentUrl = $this->newest($timeoutMs)?->json()['documentUrl'] ?? null;

        return is_string($documentUrl) ? $documentUrl : null;
    }

    /**
     * @return Reply|null Null from a relay or an older Ropia.
     * @throws RopiaError
     */
    private function newest(?int $timeoutMs = null): ?Reply
    {
        $reply = $this->http->get(
            $this->settings->deliveryUrl,
            $this->settings->headers + ['Accept' => 'application/json'],
            min($timeoutMs ?? $this->settings->requestTimeoutMs, $this->settings->requestTimeoutMs),
        );
        if ($reply->status !== 200 && $reply->status !== 404) {
            throw Rejection::of($reply);
        }

        return $reply->status === 404 ? null : $reply;
    }

    /** @param array<string, mixed> $document */
    private function fetched(array $document, Reply $reply, Moment $asked): Snapshot
    {
        $snapshot = new Snapshot($document, microtime(true));
        $word = Checked::said($reply->header(Checked::HEADER), $asked);

        return $word?->isAbout($snapshot) ? $snapshot->with(checked: $word->at) : $snapshot;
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
    private function fromRopia(): Snapshot
    {
        // No validator, ever. An ETag is a version and a 304 says "not
        // changed": neither says which environment, and only the document does.
        $headers = $this->settings->headers + ['Accept' => 'application/json'];
        $asked = Moment::now();
        $reply = $this->http->get($this->settings->rulesetUrl, $headers, $this->settings->requestTimeoutMs);
        if ($reply->status !== 200) {
            throw Rejection::of($reply);
        }

        return $this->fetched(Incoming::document($reply->body), $reply, $asked);
    }
}
