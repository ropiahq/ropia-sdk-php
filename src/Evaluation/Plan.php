<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/** The plans Ropia knows. An entitlement grants access by plan, so a plan it does not know grants nothing. */
final class Plan
{
    private const PLANS = ['Free', 'Pro', 'Enterprise'];

    /**
     * Matches what the context or the customer record named against the plans
     * Ropia knows, ignoring case.
     *
     * @param string|null $named The plan as the application wrote it.
     * @return string|null The plan as Ropia spells it, or null when it is not
     * one of them.
     */
    public static function known(?string $named): ?string
    {
        if ($named === null) {
            return null;
        }
        $folded = Value::foldAscii($named);
        foreach (self::PLANS as $plan) {
            if (Value::foldAscii($plan) === $folded) {
                return $plan;
            }
        }

        return null;
    }
}
