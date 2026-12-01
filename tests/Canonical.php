<?php

declare(strict_types=1);

namespace Ropia\Tests;

/**
 * Builds a ruleset document the way the server writes one: canonical JSON,
 * keys in ascending order, with the checksum taken over the document without
 * its three header fields.
 */
final class Canonical
{
    private const WRITE = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @param array<string, mixed> $parts Collections to put in the document,
     * replacing the empty ones.
     * @return string The document as the server would send it.
     */
    public static function document(array $parts = [], int $version = 1, string $publishedAt = '2026-11-04T10:00:00.000Z'): string
    {
        $content = [
            'configs' => [],
            'entitlements' => [],
            'environment' => 'Production',
            'environmentKey' => 'production',
            'flags' => [],
            'killSwitches' => [],
            'maintenanceMode' => [
                'autoDisableAt' => null,
                'config' => [
                    'httpResponse' => '503 Service Unavailable',
                    'maintenanceMessage' => '',
                    'retryAfterSeconds' => 300,
                ],
                'status' => 'inactive',
            ],
            'schemaVersion' => 1,
            'segments' => [],
            'targets' => [],
            'workspaceId' => 'ws_01jbq7c3m9x2v8k4t6h0d5e1fz',
        ];
        foreach ($parts as $key => $value) {
            $content[$key] = $value;
        }
        $checksum = 'sha256:' . hash('sha256', (string) json_encode($content, self::WRITE));

        $document = ['checksum' => $checksum];
        foreach ($content as $key => $value) {
            if ($key === 'schemaVersion') {
                $document['publishedAt'] = $publishedAt;
            }
            if ($key === 'workspaceId') {
                $document['version'] = $version;
            }
            $document[$key] = $value;
        }

        return (string) json_encode($document, self::WRITE);
    }

    /**
     * One flag, with only the parts a test cares about set.
     *
     * @param array<string, mixed> $parts
     * @return array<string, mixed>
     */
    public static function flag(string $key, array $parts = []): array
    {
        return $parts + [
            'clientSideEvaluation' => false,
            'defaultFallback' => 'off',
            'enabled' => true,
            'evaluationLogging' => false,
            'experiment' => null,
            'flagKey' => $key,
            'overrides' => [],
            'prerequisiteFlagKeys' => [],
            'rollout' => null,
            'salt' => '',
            'targeting' => null,
        ];
    }
}
