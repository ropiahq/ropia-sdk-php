<?php

declare(strict_types=1);

namespace Ropia;

/** What an entitlement answered, and how far to trust it. */
final class AllowedResult extends Result
{
    public function __construct(
        bool $value,
        Reason $reason,
        /** Null where the age is not known. */
        public readonly ?int $rulesAgeMs,
    ) {
        parent::__construct($value, $reason);
    }

    /**
     * @internal
     * @param int|null $within How recent "allowed" must be. Null allows any age.
     */
    public static function decide(Result $known, ?int $rulesAgeMs, ?int $within): self
    {
        $recent = $within === null || ($rulesAgeMs !== null && $rulesAgeMs <= $within);

        return $known->value && !$recent
            ? new self(false, Reason::RULES_TOO_OLD, $rulesAgeMs)
            : new self($known->value, $known->reason, $rulesAgeMs);
    }
}
