<?php

declare(strict_types=1);

namespace Ropia;

/** Whether a flag is on for a context, and what decided it. */
final class FlagResult
{
    public function __construct(
        /** Whether the flag is on. */
        public readonly bool $value,
        /** Which step decided it. */
        public readonly Reason $reason,
        /** The rule or segment that let this context into the audience, where one did. */
        public readonly ?string $ruleId = null,
        /** The variant an experiment assigned, where one did. This is what an experiment exists to produce. */
        public readonly ?string $variantId = null,
    ) {
    }
}
