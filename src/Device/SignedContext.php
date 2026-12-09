<?php

declare(strict_types=1);

namespace Ropia\Device;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * The signed string your page sends to Ropia: the facts, base64url without
 * padding, a dot, then the hex HMAC-SHA256 over those same encoded bytes.
 *
 * A browser can claim to be anybody. Facts Ropia will act on, entitlements
 * above all, have to have been signed by a server that knows better.
 *
 * The string is signed, not hidden. Anyone holding it can read every fact
 * inside it, so sign only what your rules match on.
 */
final class SignedContext
{
    /** The longest a signature may be made to last. */
    public const MAX_SECONDS = 86_400;
    /** Signatures last one hour by default. */
    public const DEFAULT_SECONDS = 3_600;
    /** The most the encoded part may run to, which is what Ropia will read. */
    public const MAX_BYTES = 8_192;

    /**
     * Writes the string a page carries.
     *
     * {@see SignedFacts} says what a fact may be.
     *
     * @param string $signingSecret The Signing Secret issued with the device
     * key. It lives on your server and never in a page.
     * @param string $deviceKey The device key these facts are signed for.
     * @param array<array-key, mixed> $context Facts about the user, always
     * written as an object.
     * @param int $expiresInSeconds How long it lasts. One hour by default.
     * @throws InvalidArgumentException If it is asked to last longer than a
     * day or for no time at all, if the facts come to more than Ropia will
     * read, or if they hold something Ropia cannot be given.
     */
    public static function sign(
        string $signingSecret,
        string $deviceKey,
        array $context = [],
        int $expiresInSeconds = self::DEFAULT_SECONDS,
        ?DateTimeImmutable $now = null,
    ): string {
        if ($expiresInSeconds < 1 || $expiresInSeconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException(
                'A signed context may last up to ' . self::MAX_SECONDS . ' seconds, not ' . $expiresInSeconds . '.',
            );
        }
        $at = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        // Seconds from here, not a step on a calendar: '+86400 seconds' on a
        // local clock crosses a daylight saving change and gains an hour.
        $until = new DateTimeImmutable('@' . ($at->getTimestamp() + $expiresInSeconds));
        $payload = '{"clientId":' . SignedFacts::text($deviceKey, 'the device key')
            . ',"context":' . SignedFacts::map($context, 'context', 1)
            . ',"expiresAt":' . SignedFacts::text(Answers::rfc3339($until), 'the expiry') . '}';
        $body = self::base64url($payload);
        if (strlen($body) > self::MAX_BYTES) {
            throw new InvalidArgumentException(
                'Ropia reads up to ' . self::MAX_BYTES . ' bytes of signed facts about a user, and these come to '
                . strlen($body) . '. Sign only the facts your rules match on.',
            );
        }

        return $body . '.' . self::signature($signingSecret, $body);
    }

    /** The hex HMAC-SHA256 of the encoded facts under the signing secret. */
    public static function signature(string $signingSecret, string $body): string
    {
        return hash_hmac('sha256', $body, $signingSecret);
    }

    /** base64url without padding, which is what the page carries. */
    public static function base64url(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }
}
