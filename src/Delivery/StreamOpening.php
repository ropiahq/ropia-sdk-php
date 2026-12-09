<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;
use Ropia\Settings;

/**
 * Getting a stream Ropia has accepted, or a failure that says why not.
 *
 * Nothing is read from the stream here beyond what a refusal carries. What
 * this returns is a connection that answered 200 with the right content type,
 * which is the only thing worth reading events from.
 */
final class StreamOpening
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Http $http,
    ) {
    }

    /**
     * Opens the stream, carrying on from the version already held where Ropia
     * allows it.
     *
     * @param string|null $from The last event this process took, or null to
     * start from whatever Ropia sends first.
     * @throws RopiaError If Ropia refuses, or answers with something that is
     * not a stream.
     */
    public function accepted(?string $from): EventStream
    {
        $headers = $this->settings->headers + ['Accept' => 'text/event-stream'];
        if ($from !== null) {
            $headers['Last-Event-ID'] = $from;
        }
        $stream = $this->http->stream($this->settings->streamUrl, $headers, $this->settings->connectTimeoutMs);
        if ($stream->status() === 0) {
            // No answer at all, so no status to report: "Ropia answered 0"
            // would tell an operator nothing about what to do next.
            $stream->close();

            throw new RopiaError('NETWORK', 'Ropia could not be reached: it did not answer at ' . $this->settings->streamUrl . '.');
        }
        if ($stream->status() !== 200) {
            // With its headers, or the stream path ignores a wait every
            // other path honours.
            $retryAfter = $stream->header('retry-after');
            $failure = Rejection::of(new Reply(
                $stream->status(),
                (string) $stream->read(1.0),
                $retryAfter === null ? [] : ['retry-after' => $retryAfter],
            ));
            $stream->close();

            throw $failure;
        }
        if (!str_starts_with($stream->header('content-type') ?? '', 'text/event-stream')) {
            $stream->close();

            throw new RopiaError('PROTOCOL', 'Ropia did not answer with a stream.');
        }

        return $stream;
    }
}
