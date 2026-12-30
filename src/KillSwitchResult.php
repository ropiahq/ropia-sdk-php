<?php

declare(strict_types=1);

namespace Ropia;

/** What a kill switch answered, and how far to trust it. */
final class KillSwitchResult
{
    public function __construct(
        /** True when the path should not run. */
        public readonly bool $value,
        /** `KILL_SWITCH`, `NOT_FOUND`, or `RULES_TOO_OLD` when the last word was "not triggered" but is older than you allow. */
        public readonly Reason $reason,
        /** Null where the age is not known. */
        public readonly ?int $rulesAgeMs,
    ) {
    }

    /**
     * A triggered switch blocks however old the rules are.
     *
     * @internal
     * @param int|null $within How recent "not triggered" must be. Null allows any age.
     */
    public static function decide(Result $known, ?int $rulesAgeMs, ?int $within): self
    {
        if ($known->value || $within === null) {
            return new self($known->value, $known->reason, $rulesAgeMs);
        }
        if ($known->reason === Reason::NOT_FOUND) {
            return new self(true, $known->reason, $rulesAgeMs);
        }
        if ($rulesAgeMs !== null && $rulesAgeMs <= $within) {
            return new self(false, $known->reason, $rulesAgeMs);
        }

        return new self(true, Reason::RULES_TOO_OLD, $rulesAgeMs);
    }
}
