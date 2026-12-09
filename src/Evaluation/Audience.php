<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

/**
 * Whether the facts about a caller match a condition, a rule, a segment or a
 * flag's targeting. It holds the document's segments, never one caller's
 * facts, so one of these serves every evaluation against a ruleset.
 */
final class Audience
{
    private const MAX_SEGMENT_DEPTH = 10;

    /** @param array<string, array<string, mixed>> $segments Every segment in the document, by id. */
    public function __construct(private readonly array $segments)
    {
    }

    /**
     * The id of the rule or segment that let this caller into a flag's
     * audience.
     *
     * @param array<string, mixed> $targeting The flag's targeting.
     * @return string|null Null when the caller is outside the audience.
     * @throws UnknownValue If the targeting mode is one this SDK does not know.
     */
    public function matched(array $targeting, Facts $facts): ?string
    {
        $mode = $targeting['mode'] ?? null;
        if ($mode === 'segment') {
            $segmentId = $targeting['segmentId'] ?? null;

            return is_string($segmentId) && $this->segment($segmentId, 1, $facts) ? $segmentId : null;
        }
        if ($mode === 'rules') {
            foreach ($targeting['rules'] ?? [] as $rule) {
                if ($this->rule($rule, $facts)) {
                    return $rule['id'] ?? null;
                }
            }

            return null;
        }

        throw new UnknownValue('targeting mode');
    }

    /**
     * Decides one rule: all of its conditions, or any of them.
     *
     * @param array<string, mixed> $rule
     * @return bool A rule with no conditions matches nobody.
     * @throws UnknownValue If `match` is neither `all` nor `any`.
     */
    public function rule(array $rule, Facts $facts): bool
    {
        $match = $rule['match'] ?? null;
        $all = $match === 'all';
        if (!$all && $match !== 'any') {
            throw new UnknownValue('match mode');
        }
        $conditions = $rule['conditions'] ?? [];
        if ($conditions === []) {
            return false;
        }
        foreach ($conditions as $condition) {
            if ($this->condition($condition, $facts) !== $all) {
                return !$all;
            }
        }

        return $all;
    }

    /**
     * Whether the caller is in a segment.
     *
     * A segment's own rules are ORed together; segments it references are
     * ANDed. One with no rules of its own matches only through its references.
     *
     * @param int $depth How many references deep this call already is.
     * @return bool An unknown id never matches, and neither does a chain
     * deeper than ten, which is also what ends a cycle.
     */
    private function segment(string $segmentId, int $depth, Facts $facts): bool
    {
        $segment = $this->segments[$segmentId] ?? null;
        if ($segment === null) {
            return false;
        }
        if ($depth > self::MAX_SEGMENT_DEPTH) {
            $facts->working->truncate();

            return false;
        }
        $held = $facts->working->segmentHeld($segmentId, $depth, self::MAX_SEGMENT_DEPTH);
        if ($held !== null) {
            return $held;
        }

        return $facts->working->rememberingSegment($segmentId, $depth, fn (): bool => $this->segmentBody($segment, $depth, $facts));
    }

    /**
     * The body of {@see segment}, with the remembering left to its caller.
     *
     * @param array<string, mixed> $segment
     */
    private function segmentBody(array $segment, int $depth, Facts $facts): bool
    {
        $rules = $segment['rules'] ?? [];
        $references = $segment['referencedSegmentIds'] ?? [];
        $local = $rules === [] && $references !== [];
        foreach ($rules as $rule) {
            if ($this->rule($rule, $facts)) {
                $local = true;
                break;
            }
        }
        if (!$local) {
            return false;
        }
        foreach ($references as $reference) {
            if (!$this->segment($reference, $depth + 1, $facts)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Decides one condition of a rule.
     *
     * An attribute that is missing, null, a list or an object has no value, so
     * only `not_exists` is true of it. A field the document leaves out is read
     * as its quiet value: Ropia has published documents without `ignoreCase`,
     * and an SDK that warned or stopped on one would be worse than useless.
     *
     * @param array<string, mixed> $condition An attribute, an operator and a value.
     * @throws UnknownValue If the operator is one this SDK does not know, or
     * its own value is not of the kind the operator reads.
     */
    private function condition(array $condition, Facts $facts): bool
    {
        $operator = $condition['operator'] ?? '';
        $raw = $facts->attribute($condition['attribute'] ?? '');
        $got = Value::text($raw);
        if ($operator === 'exists') {
            return $got !== null;
        }
        if ($operator === 'not_exists') {
            return $got === null;
        }
        $value = $condition['value'] ?? '';
        if (Operator::isNumber($operator)) {
            return Operator::compareNumbers($operator, $raw, $value);
        }
        if (Operator::isVersion($operator)) {
            return Operator::compareVersions($operator, $got, $value);
        }

        return Operator::compareText($operator, $got, $value, ($condition['ignoreCase'] ?? false) === true);
    }
}
