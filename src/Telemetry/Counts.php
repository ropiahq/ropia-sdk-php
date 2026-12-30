<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

use Ropia\FlagResult;

/**
 * What was counted, and nothing more.
 *
 * It keeps how often each flag answered what, and how long that took. It never
 * keeps a context value, a user id or a target id. The one identifier it can
 * hold is the subject of an experiment, and only when the application has asked
 * for assignments to be reported.
 */
final class Counts
{
    /** Counts evaluations, not distinct callers or contexts. */
    private const MAX_CONTEXTS = 1_000;

    private Outcomes $outcomes;

    private Exposures $exposures;

    private Goals $goals;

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
        $this->outcomes = new Outcomes();
        $this->attributes = new Attributes();
        $this->exposures = new Exposures();
        $this->goals = new Goals();
    }

    /** True once as many distinct outcomes are held as one report may carry. */
    public function full(): bool
    {
        return $this->outcomes->full();
    }

    /** How many of your users' ids this holds. */
    public function people(): int
    {
        return count($this->exposures->held()) + count($this->goals->held());
    }

    public function isEmpty(): bool
    {
        return $this->outcomes->isEmpty() && $this->goals->isEmpty();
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
        $this->outcomes->add($flagKey, $result, $micros);
        // Only while names are being gathered: this is the denominator the
        // console divides sightings by, and unlooked-at contexts understate it.
        if ($this->names && $this->contexts < self::MAX_CONTEXTS) {
            $this->contexts++;
            $this->attributes->look($context);
        }
    }

    /** Notes that a subject received a variant of an experiment. */
    public function expose(string $flagKey, string $exposureUnit, string $subjectId, string $variantId, float $now, string $runId = ''): void
    {
        $this->exposures->add($flagKey, $exposureUnit, $subjectId, $variantId, $now, $runId);
    }

    public function reach(string $goal, string $runId, string $subjectId, float $now): void
    {
        $this->goals->add($goal, $runId, $subjectId, $now);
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
        $this->outcomes->absorb($other->outcomes);
        $this->exposures->absorb($other->exposures);
        $this->goals->absorb($other->goals);
        $this->attributes->absorb($other->attributes);
        $this->contexts = min($this->contexts + $other->contexts, self::MAX_CONTEXTS);
    }

    /**
     * Everything held, in the shape Ropia validates.
     *
     * @return array{evaluations: list<array<string, mixed>>, attributes: list<array<string, mixed>>,
     *     exposures: list<array<string, string>>, goals: list<array<string, string>>, contextCount: int}
     */
    public function reported(): array
    {
        return [
            'evaluations' => $this->outcomes->reported(),
            'attributes' => $this->attributes->reported($this->contexts),
            'exposures' => $this->exposures->reported(),
            'goals' => $this->goals->reported(),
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
            'outcomes' => $this->outcomes->held(),
            'exposures' => $this->exposures->held(),
            'goals' => $this->goals->held(),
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
        $counts->outcomes = new Outcomes(is_array($held['outcomes'] ?? null) ? $held['outcomes'] : []);
        $counts->exposures = new Exposures(is_array($held['exposures'] ?? null) ? $held['exposures'] : []);
        $counts->goals = new Goals(is_array($held['goals'] ?? null) ? $held['goals'] : []);
        $counts->attributes = new Attributes(is_array($held['attributes'] ?? null) ? $held['attributes'] : []);
        $counts->contexts = (int) ($held['contexts'] ?? 0);

        return $counts;
    }
}
