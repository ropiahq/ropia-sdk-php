<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;

/** Reads Ropia's reply to a request it refused, so the application is told why in Ropia's own words. */
final class Rejection
{
    /**
     * @return RopiaError A 400, 401 or 403 is fatal: no amount of retrying
     * fixes a credential or a malformed request. The error carries how long
     * Ropia asked this process to wait, where it said.
     */
    public static function of(Reply $reply): RopiaError
    {
        $code = 'HTTP_' . $reply->status;
        $message = 'Ropia answered ' . $reply->status . '.';
        $body = $reply->json();
        if (is_string($body['error']['code'] ?? null)) {
            $code = $body['error']['code'];
        }
        if (is_string($body['error']['message'] ?? null)) {
            $message = $body['error']['message'];
        }
        $wait = (int) $reply->header('retry-after');

        return new RopiaError(
            $code,
            $message,
            status: $reply->status,
            fatal: $reply->status === 400 || $reply->status === 401 || $reply->status === 403,
            retryAfterMs: $wait > 0 ? min($wait, 300) * 1000 : null,
        );
    }
}
