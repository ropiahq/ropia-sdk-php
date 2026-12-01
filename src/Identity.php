<?php

declare(strict_types=1);

namespace Ropia;

use Ropia\Delivery\Pool;

/**
 * How this application identifies itself to Ropia: the credential it signs in
 * with, and what the console's SDK Health shows about it. The identity is the
 * pool's, not one worker's, so a pool of fifty counts as one runtime.
 */
final class Identity
{
    /** What this SDK can be sent, so Ropia need not hold back a newer kind of message. */
    private const CAPABILITIES = 'maintenance-mode, notices, patches';

    /**
     * @param Pool $pool What this pool of workers reports as itself.
     * @return array<string, string> The headers every request to Ropia
     * carries. They are never sent anywhere Ropia only pointed at.
     */
    public static function headers(string $clientId, string $clientSecret, App $app, Pool $pool, ?string $environment): array
    {
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
            'X-Ropia-Sdk' => 'php/' . Version::SDK,
            'X-Ropia-Runtime-Service' => $app->name,
            'X-Ropia-Runtime-Id' => $pool->hostId,
            'X-Ropia-Runtime-Started-At' => gmdate('Y-m-d\TH:i:s\Z', (int) $pool->startedAt),
            'X-Ropia-Capabilities' => self::CAPABILITIES,
        ];
        if ($app->region !== null) {
            $headers['X-Ropia-Runtime-Region'] = $app->region;
        }
        if ($app->instanceName !== null) {
            $headers['X-Ropia-Runtime-Name'] = $app->instanceName;
        }
        if ($environment !== null) {
            $headers['X-Ropia-Environment'] = $environment;
        }

        return $headers;
    }
}
