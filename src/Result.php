<?php

declare(strict_types=1);

namespace Ropia;

/** What an entitlement or a kill switch answered, and why. */
final class Result
{
    public function __construct(
        /** For an entitlement, whether this context may use it. For a kill switch, whether the guarded path is blocked. */
        public readonly bool $value,
        /** Which step decided it. */
        public readonly Reason $reason,
    ) {
    }
}
