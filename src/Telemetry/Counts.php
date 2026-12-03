<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use Ropia\FlagResult;

/**
 * What was counted, and nothing more.
 *
 * It keeps how often each flag answered what, and how long that took. It never
 * keeps a context value, a user id or a target id. The one identifier it can
 * hold is the subject of an experiment exposure, and only when the application
 * has asked for exposures to be reported.
 */
final class Counts
{
    /** Upper bounds of the latency buckets, in microseconds. The fifteenth has none. */
    public const BOUNDS = [5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 25000, 50000, 100000];

    private const MAX_OUTCOMES = 10_000;
    /**
     * Evaluations whose context is looked at for attribute names in one
     * window.
     *
     * It counts evaluations, not callers and not distinct contexts: one
     * request checking fifty flags with one context counts fifty. Nothing may
     * read this as "how many different people carried this attribute", which
     * is why gathering names at all is something the application turns on.
     */
    private const MAX_CONTEXTS = 1_000;

    /** @var array<string, array<string, mixed>> */
    private array $outcomes = [];

    private Exposures $exposures;

    private Attributes $attributes;

    private int $contexts = 0;

    /**
     * @param float $since When counting began, in milliseconds since the epoch.
     * @param bool $names Whether to gather the names of the attributes contexts
     * carry. Off unless the application asked for it, because a context key can
     * itself be an end user; when it is off no name is ever held, not withheld.
     * @param int|null $version The ruleset version that produced these counts,
     * captured as they are counted rather than read when they are sent. Null
     * before any ruleset is held. Counts of two versions are never merged.
     */
    public function __construct(
        public readonly float $since,
        private readonly bool $names = false,
        public readonly ?int $version = null,
    ) {
        $this->attributes = new Attributes();
        $this->exposures = new Exposures();
    }

    /** True once as many distinct outcomes are held as one report may carry. */
    public function full(): bool
    {
        return count($this->outcomes) >= self::MAX_OUTCOMES;
    }

    public function isEmpty(): bool
    {
        return $this->outcomes === [];
    }

    /**
     * Counts one evaluation.
     *
     * @param float $micros How long it took, which decides its latency bucket.
     * @param array<string, mixed> $context Looked at for attribute names and
     * types only. No value from it is kept.
     */
    public function record(string $flagKey, FlagResult $result, float $micros, array $context): void
    {
        $id = $flagKey . "\n" . $result->reason->value . "\n" . ($result->ruleId ?? '')
            . "\n" . ($result->variantId ?? '') . "\n" . ($result->value ? '1' : '0');
        if (!isset($this->outcomes[$id])) {
            if ($this->full()) {
                return;
            }
            $this->outcomes[$id] = [
                'count' => 0,
                'flagKey' => $flagKey,
                'latencyMicros' => array_fill(0, count(self::BOUNDS) + 1, 0),
                'reason' => $result->reason->value,
                'ruleId' => $result->ruleId,
                'value' => $result->value,
                'variantId' => $result->variantId,
            ];
        }
        $this->outcomes[$id]['count']++;
        $this->outcomes[$id]['latencyMicros'][self::bucketFor($micros)]++;
        // Only while names are being gathered. This is the denominator the
        // console divides an attribute's sightings by, so counting contexts
        // nothing looked at would report an attribute as carried by half the
        // traffic when every context that was sampled carried it.
        if ($this->names && $this->contexts < self::MAX_CONTEXTS) {
            $this->contexts++;
            if ($this->names) {
                $this->attributes->look($context);
            }
        }
    }

    /** Notes that a subject received a variant of an experiment. */
    public function expose(string $flagKey, string $exposureUnit, string $subjectId, string $variantId, float $now, string $runId = ''): void
    {
        $this->exposures->add($flagKey, $exposureUnit, $subjectId, $variantId, $now, $runId);
    }


    /**
     * Takes in what another worker counted, so a pool reports once rather than
     * fifty times.
     *
     * The caller keeps counts of different ruleset versions apart: a report
     * says which rules produced it, and merging two versions would make that
     * untrue of half of what it carries.
     */
    public function absorb(self $other): void
    {
        foreach ($other->outcomes as $id => $outcome) {
            if (!isset($this->outcomes[$id])) {
                if ($this->full()) {
                    continue;
                }
                $this->outcomes[$id] = $outcome;
                continue;
            }
            $this->outcomes[$id]['count'] += $outcome['count'];
            foreach ($outcome['latencyMicros'] as $bucket => $count) {
                $this->outcomes[$id]['latencyMicros'][$bucket] += $count;
            }
        }
        $this->exposures->absorb($other->exposures);
        $this->attributes->absorb($other->attributes);
        $this->contexts = min($this->contexts + $other->contexts, self::MAX_CONTEXTS);
    }

    /**
     * Everything held, in the shape Ropia validates.
     *
     * @return array{evaluations: list<array<string, mixed>>, attributes: list<array<string, mixed>>, exposures: list<array<string, string>>, contextCount: int}
     */
    public function reported(): array
    {
        return [
            'evaluations' => array_values($this->outcomes),
            'attributes' => $this->attributes->reported($this->contexts),
            'exposures' => $this->exposures->reported(),
            'contextCount' => $this->contexts,
        ];
    }

    /**
     * Everything held, as plain values that can be written to a file and read
     * back by another worker.
     *
     * @return array<string, mixed>
     */
    public function held(): array
    {
        return [
            'since' => $this->since,
            'version' => $this->version,
            'outcomes' => $this->outcomes,
            'exposures' => $this->exposures->held(),
            'attributes' => $this->attributes->held(),
            'contexts' => $this->contexts,
        ];
    }


    /**
     * Reads back what {@see held} wrote.
     *
     * @param array<string, mixed> $held
     */
    public static function from(array $held): self
    {
        $version = $held['version'] ?? null;
        $counts = new self((float) ($held['since'] ?? 0.0), version: is_int($version) ? $version : null);
        $counts->outcomes = is_array($held['outcomes'] ?? null) ? $held['outcomes'] : [];
        $counts->exposures = new Exposures(is_array($held['exposures'] ?? null) ? $held['exposures'] : []);
        $counts->attributes = new Attributes(is_array($held['attributes'] ?? null) ? $held['attributes'] : []);
        $counts->contexts = (int) ($held['contexts'] ?? 0);

        return $counts;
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
