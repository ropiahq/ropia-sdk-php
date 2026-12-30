<?php

declare(strict_types=1);

namespace Ropia\Telemetry;

/**
 * Who reached the goal of an experiment. A subject is held once for each run,
 * with the latest time. Like {@see Exposures}, it carries your users' ids.
 */
final class Goals
{
    private const MOST = 10_000;
    private const MAX_SUBJECT_LENGTH = 200;

    /** @param array<string, array<string, string>> $reached */
    public function __construct(private array $reached = [])
    {
    }

    public function isEmpty(): bool
    {
        return $this->reached === [];
    }

    /** @param float $now Milliseconds since the epoch. */
    public function add(string $goal, string $runId, string $subjectId, float $now): void
    {
        if (strlen($subjectId) > self::MAX_SUBJECT_LENGTH) {
            return;
        }
        $this->keep($runId . "\n" . $subjectId, [
            'goal' => $goal,
            'reachedAt' => Window::at($now),
            'runId' => $runId,
            'subjectId' => $subjectId,
        ]);
    }

    public function absorb(self $other): void
    {
        foreach ($other->reached as $id => $reached) {
            $this->keep((string) $id, $reached);
        }
    }

    /** @param array<string, string> $reached */
    private function keep(string $id, array $reached): void
    {
        $held = $this->reached[$id] ?? null;
        if ($held === null ? count($this->reached) < self::MOST : $held['reachedAt'] < $reached['reachedAt']) {
            $this->reached[$id] = $reached;
        }
    }

    /** @return list<array<string, string>> */
    public function reported(): array
    {
        return array_values($this->reached);
    }

    /** @return array<string, array<string, string>> */
    public function held(): array
    {
        return $this->reached;
    }
}
