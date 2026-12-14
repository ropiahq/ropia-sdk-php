<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\Store;
use Ropia\RopiaError;
use Ropia\Settings;
use Ropia\Telemetry\PooledCounts;

const ROPIA = 'http://localhost:8081';
const DELIVERY = ROPIA . '/v1/sdk/delivery';
const RULESET = ROPIA . '/v1/sdk/ruleset';
const TELEMETRY = ROPIA . '/v1/sdk/telemetry';
const POINTER = 'https://cdn.example.test/ws/production/current.json';
const DOCUMENT_URL = 'https://cdn.example.test/ws/production/7.json';

/** Settings pointing at a Ropia on this machine, which is the one place plain HTTP is allowed. */
function settingsFor(
    Store $store,
    int $pollIntervalMs = 30_000,
    string $updates = 'poll',
    int $idleTimeoutMs = 45_000,
    bool $reportUsage = false,
    bool $recordExperimentAssignments = false,
    ?PooledCounts $counts = null,
    bool $reportAttributeNames = false,
    int $connectTimeoutMs = 5_000,
): Settings {
    return new Settings(
        streamUrl: ROPIA . '/v1/sdk/stream',
        rulesetUrl: RULESET,
        deliveryUrl: DELIVERY,
        telemetryUrl: TELEMETRY,
        headers: ['Authorization' => 'Basic c2VjcmV0'],
        store: $store,
        counts: $counts ?? new PooledCounts(scratch(), 'counts'),
        updates: $updates,
        allowInsecureHttp: false,
        reportUsage: $reportUsage,
        recordExperimentAssignments: $recordExperimentAssignments,
        reportAttributeNames: $reportAttributeNames,
        pollIntervalMs: $pollIntervalMs,
        requestTimeoutMs: 5_000,
        connectTimeoutMs: $connectTimeoutMs,
        idleTimeoutMs: $idleTimeoutMs,
        retryBaseMs: 1_000,
        retryMaxMs: 60_000,
    );
}

/** A directory of its own for each check that writes files, removed when the run ends. */
function scratch(): string
{
    $directory = sys_get_temp_dir() . '/ropia-tests-' . bin2hex(random_bytes(8));
    register_shutdown_function(static function () use ($directory): void {
        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    });

    return $directory;
}

/** The failure a call reported, or null when it did not fail. */
function failureFrom(callable $call): ?RopiaError
{
    try {
        $call();

        return null;
    } catch (RopiaError $failure) {
        return $failure;
    }
}
