<?php

declare(strict_types=1);

namespace Ropia;

/**
 * The state of the connection and the ruleset now answering evaluations. Read
 * it for a health check. Evaluation depends on none of it.
 */
final class Status
{
    public function __construct(
        /** Whether the last contact with Ropia succeeded. */
        public readonly bool $connected,
        /** True once the SDK has stopped trying: the credential or an option must change. */
        public readonly bool $gaveUp,
        /** True once `close()` has been called. */
        public readonly bool $closed,
        /** How this process is kept up to date: `poll` or `stream`. */
        public readonly string $updates,
        /** The ruleset version evaluations are answered from, or null before the first one. */
        public readonly ?int $version,
        /** When Ropia published that ruleset, or null before the first one. */
        public readonly ?string $publishedAt,
        /** The last failure, or null when nothing has failed since the last success. */
        public readonly ?RopiaError $lastError,
        /** ISO 8601 UTC, or null. Compare this with now, not `publishedAt`. */
        public readonly ?string $checkedAt = null,
    ) {
    }
}
