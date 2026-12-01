<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/**
 * What each condition operator compares, and how. An operator whose own value
 * is not of the kind it reads is an error like an unknown operator: the API
 * refuses to save one, so a ruleset carrying it cannot be trusted.
 */
final class Operator
{
    /** @return bool Whether the operator compares two decimal numbers. */
    public static function isNumber(string $operator): bool
    {
        return $operator === 'greater_than' || $operator === 'at_least'
            || $operator === 'less_than' || $operator === 'at_most';
    }

    /** @return bool Whether the operator compares two dotted versions. */
    public static function isVersion(string $operator): bool
    {
        return $operator === 'version_greater_than' || $operator === 'version_at_least'
            || $operator === 'version_less_than' || $operator === 'version_at_most';
    }

    /**
     * Compares the attribute with the rule's number.
     *
     * @param mixed $raw The attribute as the context holds it. A number is
     * used as it is, a string counts only in the one decimal form, and
     * anything else makes the condition false. Booleans are not numbers.
     * @throws UnknownValue If the rule's own value is not a number.
     */
    public static function compareNumbers(string $operator, mixed $raw, string $value): bool
    {
        $want = Value::number($value);
        if ($want === null) {
            throw new UnknownValue('number operator value');
        }
        if (is_int($raw)) {
            $have = (float) $raw;
        } elseif (is_float($raw)) {
            $have = is_finite($raw) ? $raw : null;
        } elseif (is_string($raw)) {
            $have = Value::number($raw);
        } else {
            $have = null;
        }
        if ($have === null) {
            return false;
        }

        return match ($operator) {
            'greater_than' => $have > $want,
            'at_least' => $have >= $want,
            'less_than' => $have < $want,
            default => $have <= $want,
        };
    }

    /**
     * Compares the attribute with the rule's version.
     *
     * @param string|null $got The attribute as text, or null when it has none.
     * @throws UnknownValue If the rule's own value is not a version.
     */
    public static function compareVersions(string $operator, ?string $got, string $value): bool
    {
        $want = Value::version($value);
        if ($want === null) {
            throw new UnknownValue('version operator value');
        }
        $have = $got === null ? null : Value::version($got);
        if ($have === null) {
            return false;
        }
        $order = Value::compareVersions($have, $want);

        return match ($operator) {
            'version_greater_than' => $order > 0,
            'version_at_least' => $order >= 0,
            'version_less_than' => $order < 0,
            default => $order <= 0,
        };
    }

    /**
     * Compares the attribute with the rule's text, or looks for it in the
     * rule's comma-separated list.
     *
     * `not_equals` and `not_in` are false for an attribute that is not there:
     * they say something about a value that is present.
     *
     * @param string|null $got The attribute as text, or null when it has none.
     * @param bool $ignoreCase Folds A–Z on both sides and nothing else.
     * @throws UnknownValue If the operator is one this SDK does not know.
     */
    public static function compareText(string $operator, ?string $got, string $value, bool $ignoreCase): bool
    {
        if ($ignoreCase) {
            $value = Value::lowerAscii($value);
            if ($got !== null) {
                $got = Value::lowerAscii($got);
            }
        }
        if ($got === null) {
            return match ($operator) {
                'equals', 'not_equals', 'contains', 'starts_with', 'ends_with', 'in', 'not_in' => false,
                default => throw new UnknownValue('operator'),
            };
        }

        return match ($operator) {
            'equals' => $got === $value,
            'not_equals' => $got !== $value,
            'contains' => str_contains($got, $value),
            'starts_with' => str_starts_with($got, $value),
            'ends_with' => str_ends_with($got, $value),
            'in' => Value::listed($value, $got),
            'not_in' => !Value::listed($value, $got),
            default => throw new UnknownValue('operator'),
        };
    }
}
