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
    /**
     * Reads the identity this pool settled on, writing the proposal only if no
     * worker has settled one yet. The read and the write happen under a lock,
     * so two workers starting together cannot settle on two.
     */
    public static function settledIn(string $path, string $proposedHostId): self
    {
        $file = @fopen($path, 'c+');
        if ($file === false) {
            return new self($proposedHostId, microtime(true));
        }
        try {
            flock($file, LOCK_EX);
            $settled = @unserialize((string) stream_get_contents($file), ['allowed_classes' => false]);
            if (is_array($settled) && is_string($settled['hostId'] ?? null)) {
                return new self($settled['hostId'], (float) $settled['startedAt']);
            }
            $pool = new self($proposedHostId, microtime(true));
            rewind($file);
            fwrite($file, (string) serialize(['hostId' => $pool->hostId, 'startedAt' => $pool->startedAt]));
            fflush($file);

            return $pool;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    public function __construct(
        /** The one host id every worker here reports. */
        public readonly string $hostId,
        /** When the first worker of this pool started, as seconds since the epoch. */
        public readonly float $startedAt,
    ) {
    }
}
