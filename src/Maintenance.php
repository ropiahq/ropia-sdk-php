<?php

declare(strict_types=1);

namespace Ropia;

/** Whether to stop serving requests, and what to tell callers while you are. */
final class Maintenance
{
    public function __construct(
        /** True when your application should refuse requests. */
        public readonly bool $refuseRequests,
        /** What to tell callers, as written in the console. */
        public readonly string $message = '',
        /** The status line to answer with, such as `503 Service Unavailable`. */
        public readonly string $httpResponse = '',
        /** How long to ask callers to wait, for a `Retry-After` header. */
        public readonly int $retryAfterSeconds = 0,
    ) {
    }
}
