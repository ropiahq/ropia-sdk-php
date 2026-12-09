<?php

declare(strict_types=1);

namespace Ropia\Ruleset;

/**
 * Puts config values back the way the server wrote them.
 *
 * A document is read into associative arrays, which is what an evaluator
 * walks. That reading cannot tell `{}` from `[]`, nor an object whose keys
 * happen to be "0" and "1" from a list of two. A config value is the one part
 * of a document this SDK hands on without reading it, so it is the one part
 * where that difference reaches a page, and a page given a list on one
 * refresh and an object on the next has no way to cope.
 */
final class ConfigValues
{
    /**
     * @param array<string, mixed> $document A document already read.
     * @param string $text The same document, as the server sent it.
     * @return array<string, mixed>
     */
    public static function inDocument(array $document, string $text): array
    {
        $written = json_decode($text, false);
        if (!is_object($written) || !is_array($written->configs ?? null) || !is_array($document['configs'] ?? null)) {
            return $document;
        }
        $document['configs'] = self::alongside($document['configs'], $written->configs);

        return $document;
    }

    /**
     * @param array<string, mixed> $patch A patch already read.
     * @param string $text The same patch, as the server sent it.
     * @return array<string, mixed>
     */
    public static function inPatch(array $patch, string $text): array
    {
        $written = json_decode($text, false);
        $set = is_object($written) ? ($written->configs->set ?? null) : null;
        if (!is_array($set) || !is_array($patch['configs']['set'] ?? null)) {
            return $patch;
        }
        $patch['configs']['set'] = self::alongside($patch['configs']['set'], $set);

        return $patch;
    }

    /**
     * Walks the two readings of the same configs together, by position, and
     * takes each value from the reading that kept its type.
     *
     * @param array<array-key, mixed> $read
     * @param list<mixed> $written
     * @return array<array-key, mixed>
     */
    private static function alongside(array $read, array $written): array
    {
        foreach (array_keys($read) as $at) {
            $entry = $read[$at];
            $beside = $written[$at] ?? null;
            if (!is_array($entry) || !is_object($beside)) {
                continue;
            }
            if (property_exists($beside, 'value')) {
                $entry['value'] = $beside->value;
            }
            if (is_array($entry['overrides'] ?? null) && is_array($beside->overrides ?? null)) {
                $entry['overrides'] = self::alongside($entry['overrides'], $beside->overrides);
            }
            $read[$at] = $entry;
        }

        return $read;
    }
}
