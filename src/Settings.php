<?php

declare(strict_types=1);

namespace Ropia;

use Ropia\Delivery\Store;
use Ropia\Telemetry\PooledCounts;

/**
 * Everything the client needs, with every option checked and defaulted. One of
 * these is built when the client is constructed, so a mistake in the options
 * is reported there rather than later out of a background refresh.
 */
final class Settings
{
    /** @param array<string, string> $headers Sent with every request to Ropia, including the credential. */
    public function __construct(
        public readonly string $streamUrl,
        public readonly string $rulesetUrl,
        public readonly string $deliveryUrl,
        public readonly string $telemetryUrl,
        public readonly array $headers,
        public readonly Store $store,
        /** Where a pool of workers puts what it counted. */
        public readonly PooledCounts $counts,
        /** `poll` or `stream`, as the application asked and the runtime allows. */
        public readonly string $updates,
        public readonly bool $allowInsecureHttp,
        public readonly bool $reportUsage,
        public readonly bool $recordExperimentAssignments,
        public readonly bool $reportAttributeNames,
        public readonly int $pollIntervalMs,
        public readonly int $requestTimeoutMs,
        public readonly int $connectTimeoutMs,
        public readonly int $idleTimeoutMs,
        public readonly int $retryBaseMs,
        public readonly int $retryMaxMs,
    ) {
    }
}
