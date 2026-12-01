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

    /**
     * @param array<string, mixed> $batch
     * @return bool False when Ropia refused the credential, which means
     * sending anything else is pointless until it changes.
     */
    public function send(array $batch): bool
    {
        $body = (string) json_encode($batch);
        $headers = $this->settings->headers + ['Content-Type' => 'application/json'];
        if (strlen($body) >= self::GZIP_FROM_BYTES) {
            $compressed = @gzencode($body);
            if (is_string($compressed)) {
                $body = $compressed;
                $headers['Content-Encoding'] = 'gzip';
            }
        }
        try {
            $reply = $this->http->post($this->settings->telemetryUrl, $headers, $body, $this->settings->requestTimeoutMs);
        } catch (RopiaError) {
            return true;
        }

        return $reply->status !== 401 && $reply->status !== 403;
    }
}
