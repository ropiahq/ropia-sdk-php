<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/**
 * Which subject received which variant of an experiment.
 *
 * This is the one part of a report that carries an identifier for one of your
 * end users: the `userId`, `sessionId` or `targetId` the experiment assigns
 * by. Nothing collects it unless the application set
 * `recordExperimentAssignments`, and the console needs it only to join an
 * experiment's variants to the application's own measurements.
 */
final class Exposures
{
    private const MOST = 10_000;
    private const MAX_SUBJECT_LENGTH = 200;

    /** @param array<string, array<string, string>> $seen */
    public function __construct(private array $seen = [])
    {
    }

    /**
     * Notes one assignment. A subject is reported once per window, with the
     * first and last time it was seen.
     *
     * @param float $now Milliseconds since the epoch.
     */
    public function add(string $flagKey, string $exposureUnit, string $subjectId, string $variantId, float $now, string $runId = ''): void
    {
        // Told apart by run: the same person in a later run of the same
        // experiment is a new assignment, not the old one again.
        $id = $flagKey . "\n" . $runId . "\n" . $subjectId;
        $at = Window::at($now);
        if (isset($this->seen[$id])) {
            // The first variant a subject was given is the one that counts,
            // here and at Ropia, which refuses a second variant for a subject
            // within a run. The time it was last seen must describe that
            // variant, though: moving it on because a different one was
            // observed dated the record by an event it does not stand for.
            if (($this->seen[$id]['variantId'] ?? null) === $variantId) {
                $this->seen[$id]['lastExposedAt'] = $at;
            }

            return;
        }
        if (count($this->seen) >= self::MOST || strlen($subjectId) > self::MAX_SUBJECT_LENGTH) {
            return;
        }
        $exposure = [
            'exposureUnit' => $exposureUnit,
            'firstExposedAt' => $at,
            'flagKey' => $flagKey,
            'lastExposedAt' => $at,
            'subjectId' => $subjectId,
            'variantId' => $variantId,
        ];
        // Left out where Ropia names no run, which it does not have to.
        if ($runId !== '') {
            $exposure['runId'] = $runId;
        }
        $this->seen[$id] = $exposure;
    }

    /** Takes in what another worker saw, keeping the earliest and latest time for each subject. */
    public function absorb(self $other): void
    {
        foreach ($other->seen as $id => $exposure) {
            if (!isset($this->seen[$id])) {
                if (count($this->seen) < self::MOST) {
                    $this->seen[$id] = $exposure;
                }
                continue;
            }
            // As in add(): the times on the kept record describe the variant
            // it holds. Another worker that saw a different variant for this
            // subject does not get to date this one, or the record would say
            // a subject was last given a variant it was never given.
            if (($exposure['variantId'] ?? null) !== ($this->seen[$id]['variantId'] ?? null)) {
                continue;
            }
            $this->seen[$id]['firstExposedAt'] = min($this->seen[$id]['firstExposedAt'], $exposure['firstExposedAt']);
            $this->seen[$id]['lastExposedAt'] = max($this->seen[$id]['lastExposedAt'], $exposure['lastExposedAt']);
        }
    }


    /** @return list<array<string, string>> */
    public function reported(): array
    {
        return array_values($this->seen);
    }

    /** @return array<string, array<string, string>> */
    public function held(): array
    {
        return $this->seen;
    }
}
