<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use Ropia\Delivery\Http;
use Ropia\RopiaError;
use Ropia\Settings;

/**
 * Putting one report on the wire.
 *
 * It never raises. Telemetry must never become the reason an application
 * fails, so a report that cannot be sent is simply not sent.
 */
final class Sender
{
    private const GZIP_FROM_BYTES = 4096;

    public function __construct(
        private readonly Settings $settings,
        private readonly Http $http,
    ) {
    }

    /** Ropia took the report. */
    public const ACCEPTED = 'accepted';

    /** Ropia may yet take it: it was throttled, or could not be reached. */
    public const LATER = 'later';

    /** Ropia refused the credential, so sending anything else is pointless. */
    public const REFUSED = 'refused';

    /**
     * @param array<string, mixed> $batch
     * @return self::ACCEPTED|self::LATER|self::REFUSED What became of it. A
     * batch that may yet be taken is the caller's to keep: Ropia limits how
     * many reports one runtime may send a minute, and a report dropped
     * because of that is counting nobody will ever see.
     */
    /** How long Ropia asked this runtime to wait, from the last send. */
    private ?int $retryAfterMs = null;

    /** The delay Ropia asked for on the last send, if it asked for one. */
    public function lastRetryAfterMs(): ?int
    {
        return $this->retryAfterMs;
    }

    public function send(array $batch): string
    {
        $this->retryAfterMs = null;
        $body = (string) json_encode($batch);
        $headers = $this->settings->headers + ['Content-Type' => 'application/json'];
        // Only where the installation has it. composer.json does not require
        // ext-zlib, so calling it unconditionally turns a large report into a
        // fatal error on a PHP this package says it supports.
        if (strlen($body) >= self::GZIP_FROM_BYTES && function_exists('gzencode')) {
            $compressed = @gzencode($body);
            if (is_string($compressed)) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }
        }
        try {
            $reply = $this->http->post($this->settings->telemetryUrl, $headers, $body, $this->settings->requestTimeoutMs);
        } catch (RopiaError) {
            return self::LATER;
        }
        if ($reply->status === 401 || $reply->status === 403) {
            return self::REFUSED;
        }
        $wait = (int) $reply->header('retry-after');
        if ($wait > 0) {
            $this->retryAfterMs = min($wait, 300) * 1000;
        }

        return $reply->status === 429 || $reply->status >= 500 ? self::LATER : self::ACCEPTED;
    }
}
