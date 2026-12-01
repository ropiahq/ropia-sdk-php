<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/**
 * What a pool of PHP workers reports as itself.
 *
 * Ropia counts a runtime by its environment, service and host id, so a host id
 * made fresh in each worker would turn one pool of fifty into fifty runtimes
 * and spend a customer's whole plan allowance on one application. Every worker
 * sharing a store reports the identity the first of them settled on.
 */
final class Pool
{
    public function __construct(
        /** The one host id every worker here reports. */
        public readonly string $hostId,
        /** When the first worker of this pool started, as seconds since the epoch. */
        public readonly float $startedAt,
    ) {
    }
}
