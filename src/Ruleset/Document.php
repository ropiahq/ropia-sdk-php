<?php

declare(strict_types=1);

namespace Ropia\Ruleset;

/**
 * A ruleset document as Ropia sends it: read, checked, and proved to be the
 * content its checksum was taken over.
 */
final class Document
{
    public const SCHEMA_VERSION = 1;

    private const CHECKSUM_HEAD = '{"checksum":"';
    /** `sha256:` and sixty-four hexadecimal characters. */
    private const CHECKSUM_LENGTH = 71;
    private const VERSION_KEY = ',"version":';
    private const PUBLISHED_KEY = ',"publishedAt":"';

    /**
     * Reads a document and verifies it.
     *
     * @param string $text The document exactly as the server sent it.
     * @return array<string, mixed> The document, ready for an evaluator.
     * @throws RulesetError If it cannot be read, is written for another
     * schema, is missing a collection, or its checksum does not match.
     */
    public static function parse(string $text): array
    {
        $document = json_decode($text, true);
        if (!is_array($document)) {
            throw new RulesetError('The ruleset is not valid JSON.');
        }
        $schema = $document['schemaVersion'] ?? null;
        if ($schema !== self::SCHEMA_VERSION) {
            throw new RulesetError(
                'This SDK reads ruleset schema ' . self::SCHEMA_VERSION . '; the server sent '
                . (is_scalar($schema) ? var_export($schema, true) : 'none') . '.',
            );
        }
        if (!self::complete($document)) {
            throw new RulesetError('The ruleset is incomplete.');
        }
        $content = self::contentOf($text);
        if ($content === null || 'sha256:' . hash('sha256', $content) !== $document['checksum']) {
            throw new RulesetError(
                'The checksum of ruleset version ' . var_export($document['version'], true)
                . ' does not match its content.',
            );
        }

        return $document;
    }

    /**
     * Whether every part an evaluator reads is present and of the right kind.
     *
     * @param array<string, mixed> $document
     */
    private static function complete(array $document): bool
    {
        if (!is_int($document['version'] ?? null) || $document['version'] < 1 || !is_string($document['checksum'] ?? null)) {
            return false;
        }
        foreach (['configs', 'entitlements', 'flags', 'killSwitches', 'segments', 'targets'] as $collection) {
            if (!is_array($document[$collection] ?? null)) {
                return false;
            }
        }

        return is_array($document['maintenanceMode'] ?? null) && is_string($document['publishedAt'] ?? null);
    }

    /**
     * Recovers the bytes the checksum was taken over: the canonical document
     * without its three header fields.
     *
     * The server sends canonical JSON with keys in ascending order, so the
     * headers sit at known places: checksum first, version last but one before
     * workspaceId, publishedAt just before schemaVersion. Nothing after
     * publishedAt can hold arbitrary JSON, so searching from the end cannot
     * land inside a config value.
     *
     * @return string|null Null when the text is not shaped like a document
     * this SDK can verify.
     */
    private static function contentOf(string $text): ?string
    {
        $afterChecksum = strlen(self::CHECKSUM_HEAD) + self::CHECKSUM_LENGTH + 2;
        if (!str_starts_with($text, self::CHECKSUM_HEAD)
            || ($text[$afterChecksum - 2] ?? '') !== '"'
            || ($text[$afterChecksum - 1] ?? '') !== ',') {
            return null;
        }
        $version = strrpos($text, self::VERSION_KEY);
        if ($version === false) {
            return null;
        }
        $versionEnd = strpos($text, ',', $version + strlen(self::VERSION_KEY));
        $published = strrpos($text, self::PUBLISHED_KEY, $version - strlen($text));
        if ($versionEnd === false || $published === false || $published < $afterChecksum) {
            return null;
        }
        $publishedEnd = strpos($text, '"', $published + strlen(self::PUBLISHED_KEY));
        if ($publishedEnd === false || $publishedEnd >= $version) {
            return null;
        }

        return '{' . substr($text, $afterChecksum, $published - $afterChecksum)
            . substr($text, $publishedEnd + 1, $version - $publishedEnd - 1)
            . substr($text, $versionEnd);
    }
}
