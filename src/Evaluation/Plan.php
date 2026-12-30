<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

final class Plan
{
    /**
     * Ignores case.
     *
     * @param array<array-key, mixed> $access PHP turns a key like "2027" into a number.
     * @return bool|null Null when there is no such plan.
     */
    public static function includes(array $access, string $named): ?bool
    {
        $folded = Value::foldAscii($named);
        foreach ($access as $plan => $included) {
            if (Value::foldAscii((string) $plan) === $folded) {
                return $included === true;
            }
        }

        return null;
    }
}
