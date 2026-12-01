<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/** The value set for one customer, which wins over every rule. */
final class Override
{
    /**
     * Finds a flag's or an entitlement's override for a customer.
     *
     * @param list<array<string, mixed>> $overrides
     * @param string $targetId The customer in the context, or an empty string
     * when the context named none.
     * @return bool|null Null when no value is set for them.
     */
    public static function boolFor(array $overrides, string $targetId): ?bool
    {
        if ($targetId === '') {
            return null;
        }
        foreach ($overrides as $override) {
            if (($override['targetId'] ?? null) === $targetId) {
                return ($override['value'] ?? false) === true;
            }
        }

        return null;
    }
}
