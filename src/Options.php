<?php

declare(strict_types=1);

namespace Ropia;

use InvalidArgumentException;
use Ropia\Delivery\FileStore;
use Ropia\Delivery\Store;
use Ropia\Telemetry\PooledCounts;

/**
 * What you pass to `new Ropia(...)`. Only `clientId`, `clientSecret` and `app`
 * are needed; everything else has a working default.
 */
final class Options
{
    /** Ropia's own address. Rule 11 of the SDK standard: no SDK hardcodes any other. */
    public const ROPIA = 'https://api.ropia.co';

    /**
     * @param string $clientId The Client ID of an SDK credential from the Ropia console.
     * @param string $clientSecret Its Client Secret. The credential fixes which
     * environment this process reads.
     * @param App $app How this process names itself in the console.
     * @param string|null $baseUrl Where Ropia is. Defaults to
     * `https://api.ropia.co`. Pass it only to reach a relay running inside
     * your network, or a Ropia you host yourself.
     * @param string|null $environment The environment this process is meant to
     * run against. The credential decides it; this only catches a credential
     * configured in the wrong place.
     * @param string $updates `poll` (the default in PHP) or `stream`. PHP-FPM
     * ends the process when the request ends, so there is nothing for a stream
     * to be held by; `bin/ropia-sync` holds one beside your application
     * instead. Asking for `stream` where it cannot work is refused here rather
     * than quietly turned into polling.
     * @param string|null $storeDirectory Where the ruleset file is kept.
     * Defaults to a `ropia` directory in the system temporary directory. Set
     * it, to the same place in your application and in `bin/ropia-sync`, if
     * those two do not share a temporary directory: systemd gives a PHP-FPM
     * pool a private one by default, and then the two would never meet.
     * @param Store|null $store Where the ruleset lives between requests.
     * Defaults to a file in the system temporary directory, which lets the
     * next request and `bin/ropia-sync` share the same copy.
     * @param int $pollIntervalMs How old the ruleset held may be before a
     * request refreshes it. Default 30 s.
     * @param int $requestTimeoutMs How long any one request may take. Default 5 s.
     * @param int $connectTimeoutMs How long `connect()` waits for the first
     * ruleset. Default 5 s.
     * @param int $idleTimeoutMs A stream silent for this long is reopened.
     * Default 45 s: three missed heartbeats.
     * @param int $retryBaseMs The ceiling on the first wait before
     * reconnecting, which doubles after every failure. Default 1 s.
     * @param int $retryMaxMs The largest that ceiling can reach. Default 60 s.
     * @param bool $reportUsage Report how often each flag was checked. On by
     * default. Only counts, latency and the names of context attributes are
     * sent: never a context value, user id or target id.
     * @param bool $recordExperimentAssignments Also report which subject
     * received which variant. Off by default, because it sends the id the
     * experiment assigns by, which identifies your end users.
     * @param bool $allowInsecureHttp Send the credential over plain HTTP to a
     * host that is not this machine.
     * @param bool $reportAttributeNames Also report the names and types of the
     * attributes your contexts carry, so the console can tell you a rule is
     * matching on something nothing sends. Off by default: a context key is a
     * name to the application that wrote it and an identifier to anything that
     * reads it, and `['members' => ['alice@example.com' => true]]` is an
     * ordinary shape. Turn it on once you know your own keys are not your
     * users.
     * @throws InvalidArgumentException If an option is missing or malformed.
     * Every refusal happens here, before anything reaches the network.
     */
    public function __construct(
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly App $app,
        public readonly ?string $baseUrl = null,
        public readonly ?string $environment = null,
        public readonly string $updates = 'poll',
        public readonly ?string $storeDirectory = null,
        public readonly ?Store $store = null,
        public readonly int $pollIntervalMs = 30_000,
        public readonly int $requestTimeoutMs = 5_000,
        public readonly int $connectTimeoutMs = 5_000,
        public readonly int $idleTimeoutMs = 45_000,
        public readonly int $retryBaseMs = 1_000,
        public readonly int $retryMaxMs = 60_000,
        public readonly bool $reportUsage = true,
        public readonly bool $recordExperimentAssignments = false,
        public readonly bool $allowInsecureHttp = false,
        public readonly bool $reportAttributeNames = false,
        public readonly ?string $deviceKey = null,
        // Stays last: an argument before it changes what a caller's positional argument means.
        public readonly ?string $deviceSigningSecret = null,
    ) {
        if ($clientId === '' || $clientSecret === '') {
            throw new InvalidArgumentException('clientId and clientSecret are required. Both come from an SDK credential in the Ropia console.');
        }
        if ($updates !== 'poll' && $updates !== 'stream') {
            throw new InvalidArgumentException('updates must be "poll" or "stream".');
        }
        if ($updates === 'stream' && !Runtime::canHoldAStream()) {
            throw new InvalidArgumentException(Runtime::whyNoStream());
        }
        foreach (
            [
            'pollIntervalMs' => $pollIntervalMs,
            'requestTimeoutMs' => $requestTimeoutMs,
            'connectTimeoutMs' => $connectTimeoutMs,
            'idleTimeoutMs' => $idleTimeoutMs,
            'retryBaseMs' => $retryBaseMs,
            'retryMaxMs' => $retryMaxMs,
            ] as $name => $milliseconds
        ) {
            if ($milliseconds < 1) {
                throw new InvalidArgumentException("$name must be a whole number of milliseconds, and at least 1.");
            }
        }
        if ($retryBaseMs > $retryMaxMs) {
            throw new InvalidArgumentException('retryBaseMs is longer than retryMaxMs, so the wait could never grow.');
        }
        if ($environment !== null && preg_match('/^[\x20-\x7e]+$/', $environment) !== 1) {
            throw new InvalidArgumentException('environment must be plain characters.');
        }
        if (($deviceKey === null) !== ($deviceSigningSecret === null)) {
            throw new InvalidArgumentException(
                'Give both deviceKey and deviceSigningSecret, or neither. '
                . 'Both are on the device key in the Ropia console.',
            );
        }
        if ($deviceKey === '' || $deviceSigningSecret === '') {
            throw new InvalidArgumentException(
                'deviceKey and deviceSigningSecret cannot be empty. '
                . 'Both are on the device key in the Ropia console.',
            );
        }
    }

    /**
     * Checks the address and turns everything into settled configuration.
     *
     * @throws InvalidArgumentException If the address carries a credential, a
     * query or a fragment, or would send the credential unencrypted.
     */
    public function settle(): Settings
    {
        $root = $this->root();
        $directory = $this->storeDirectory ?? sys_get_temp_dir() . '/ropia';
        // From the credential, so an application and the sync command beside
        // it find the same files without being told their names.
        $name = substr(hash('sha256', $this->clientId), 0, 32);
        $store = $this->store ?? new FileStore($directory, $name);

        return new Settings(
            streamUrl: $root . '/v1/sdk/stream',
            rulesetUrl: $root . '/v1/sdk/ruleset',
            deliveryUrl: $root . '/v1/sdk/delivery',
            telemetryUrl: $root . '/v1/sdk/telemetry',
            headers: Identity::headers(
                $this->clientId,
                $this->clientSecret,
                $this->app,
                $store->pool($this->app->proposedHostId()),
                $this->environment,
            ),
            store: $store,
            counts: new PooledCounts($directory, $name),
            updates: $this->updates,
            allowInsecureHttp: $this->allowInsecureHttp,
            reportUsage: $this->reportUsage,
            recordExperimentAssignments: $this->recordExperimentAssignments,
            reportAttributeNames: $this->reportAttributeNames,
            pollIntervalMs: $this->pollIntervalMs,
            requestTimeoutMs: $this->requestTimeoutMs,
            connectTimeoutMs: $this->connectTimeoutMs,
            idleTimeoutMs: $this->idleTimeoutMs,
            retryBaseMs: $this->retryBaseMs,
            retryMaxMs: $this->retryMaxMs,
        );
    }

    /** Where Ropia is, with any trailing slash removed so the paths below join cleanly. */
    private function root(): string
    {
        $address = $this->baseUrl ?? self::ROPIA;
        $parts = parse_url($address);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('baseUrl must be a full address, such as https://api.ropia.co.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('baseUrl must not carry a user name, a password, a query or a fragment.');
        }
        if (!Address::allowed($address, $this->allowInsecureHttp)) {
            throw new InvalidArgumentException('baseUrl must use https. Plain http is accepted for this machine, or with allowInsecureHttp.');
        }

        return rtrim($address, '/');
    }
}
