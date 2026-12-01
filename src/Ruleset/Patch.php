<?php

declare(strict_types=1);

namespace Ropia\Ruleset;

/**
 * The change from one ruleset version to the next, which the stream sends
 * instead of a whole document when only a little moved.
 */
final class Patch
{
    /** Each collection a patch may change, and what identifies an item in it. */
    private const COLLECTIONS = [
        'configs' => 'configKey',
        'entitlements' => 'entitlementKey',
        'flags' => 'flagKey',
        'killSwitches' => 'killSwitchKey',
        'segments' => 'id',
        'targets' => 'targetId',
    ];

    /**
     * Reads a patch as the server sent it.
     *
     * @return array<string, mixed> The patch, ready for {@see applyTo}.
     * @throws RulesetError If it cannot be read, or does not carry what a
     * patch needs: the version before it, the one it makes, and a checksum.
     */
    public static function parse(string $text): array
    {
        $patch = json_decode($text, true);
        if (!is_array($patch)) {
            throw new RulesetError('The ruleset patch is not valid JSON.');
        }
        $base = $patch['base'] ?? null;
        $version = $patch['version'] ?? null;
        if (!is_int($base) || $base < 1 || $version !== $base + 1
            || !is_string($patch['checksum'] ?? null) || !is_string($patch['publishedAt'] ?? null)) {
            throw new RulesetError('The ruleset patch is incomplete.');
        }
        foreach (self::COLLECTIONS as $collection => $key) {
            $changes = $patch[$collection] ?? null;
            if ($changes !== null && (!is_array($changes) || !is_array($changes['set'] ?? null) || !is_array($changes['remove'] ?? null))) {
                throw new RulesetError('The ruleset patch is incomplete.');
            }
        }
        if (isset($patch['maintenanceMode']) && !is_array($patch['maintenanceMode'])) {
            throw new RulesetError('The ruleset patch is incomplete.');
        }

        return $patch;
    }

    /**
     * Returns the document this patch makes of the one held.
     *
     * The caller checks that the patch's base is the version held. The
     * document passed in is not changed.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public static function applyTo(array $document, array $patch): array
    {
        foreach (self::COLLECTIONS as $collection => $key) {
            if (isset($patch[$collection])) {
                $document[$collection] = self::merge($document[$collection], $patch[$collection], $key);
            }
        }
        $document['checksum'] = $patch['checksum'];
        $document['publishedAt'] = $patch['publishedAt'];
        $document['version'] = $patch['version'];
        if (isset($patch['maintenanceMode'])) {
            $document['maintenanceMode'] = $patch['maintenanceMode'];
        }

        return $document;
    }

    /**
     * Applies one collection's changes.
     *
     * @param list<array<string, mixed>> $items The collection from the document in use.
     * @param array{remove: list<string>, set: list<array<string, mixed>>} $changes
     * @param string $key The field that identifies an item, so a changed item
     * replaces the one it supersedes rather than joining it.
     * @return list<array<string, mixed>>
     */
    private static function merge(array $items, array $changes, string $key): array
    {
        $byKey = [];
        foreach ($items as $item) {
            $byKey[$item[$key]] = $item;
        }
        foreach ($changes['remove'] as $gone) {
            unset($byKey[$gone]);
        }
        foreach ($changes['set'] as $item) {
            $byKey[$item[$key]] = $item;
        }

        return array_values($byKey);
    }
}
