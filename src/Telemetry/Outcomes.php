<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use Ropia\FlagResult;

/**
 * How often each flag answered what, and how long each answer took.
 *
 * One entry per distinct answer: the same flag answering true by one rule and
 * true by another is two. Nothing here names a person. Latency is kept as
 * counts per bucket rather than as measurements, because a measurement of one
 * call is a fact about one call.
 */
final class Outcomes
{
    /** Upper bounds of the latency buckets, in microseconds. The last has none. */
    public const BOUNDS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 25000, 50000, 100000];

    /**
     * The most distinct answers one window may hold.
     *
     * A window that fills stops taking new ones and keeps counting the ones
     * it has, so a runaway key loses its own counts rather than everyone's.
     */
    private const MAX = 10_000;

    /** @param array<string, array<string, mixed>> $counted */
    public function __construct(private array $counted = [])
    {
    }

    /** Whether no answer has been counted yet. */
    public function isEmpty(): bool
    {
        return $this->counted === [];
    }

    /** Whether this window has taken all the distinct answers it will. */
    public function full(): bool
    {
        return count($this->counted) >= self::MAX;
    }

    /** Counts one answer and how long it took, in microseconds. */
    public function add(string $flagKey, FlagResult $result, float $micros): void
    {
        $id = $flagKey . "\n" . $result->reason->value . "\n" . ($result->ruleId ?? '')
            . "\n" . ($result->variantId ?? '') . "\n" . ($result->value ? '1' : '0');
        if (!isset($this->counted[$id])) {
            if ($this->full()) {
                return;
            }
            $this->counted[$id] = [
                'count' => 0,
                'flagKey' => $flagKey,
                'latencyMicros' => array_fill(0, count(self::BOUNDS) + 1, 0),
                'reason' => $result->reason->value,
                'ruleId' => $result->ruleId,
                'value' => $result->value,
                'variantId' => $result->variantId,
            ];
        }
        $this->counted[$id]['count']++;
        $this->counted[$id]['latencyMicros'][self::bucketFor($micros)]++;
    }

    /** Takes in what another worker counted, so a pool reports once rather than fifty times. */
    public function absorb(self $other): void
    {
        foreach ($other->counted as $id => $outcome) {
            if (!isset($this->counted[$id])) {
                if ($this->full()) {
                    continue;
                }
                $this->counted[$id] = $outcome;
                continue;
            }
            $this->counted[$id]['count'] += $outcome['count'];
            foreach ($outcome['latencyMicros'] as $bucket => $count) {
                $this->counted[$id]['latencyMicros'][$bucket] += $count;
            }
        }
    }

    /** @return list<array<string, mixed>> In the shape Ropia validates. */
    public function reported(): array
    {
        return array_values($this->counted);
    }

    /** @return array<string, array<string, mixed>> As plain values another worker can read back. */
    public function held(): array
    {
        return $this->counted;
    }

    /** Which latency bucket a measurement falls in. */
    private static function bucketFor(float $micros): int
    {
        foreach (self::BOUNDS as $bucket => $bound) {
            if ($micros <= $bound) {
                return $bucket;
            }
        }

        return count(self::BOUNDS);
    }
}
