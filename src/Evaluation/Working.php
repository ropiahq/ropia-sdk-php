<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use Ropia\FlagResult;

/**
 * What one evaluation has already worked out, so a flag or a segment several
 * others depend on is decided once rather than once per path to it.
 *
 * This belongs to the evaluation, not to the SDK: every answer in it depends
 * on the context, and a context is one call's facts about one user.
 */
final class Working
{
    /**
     * What this evaluation has already worked out, so a flag or a segment
     * several others depend on is decided once rather than once per path to
     * it. Both belong to the evaluation because both depend on the context.
     *
     * @var array<string, FlagResult>
     */
    private array $flagMemo = [];

    /**
     * A segment's answer and how far below it the work actually reached, as a
     * height rather than an absolute depth. An answer worked out near the top
     * cannot simply be reused further down: the same subtree would cross the
     * depth limit there and answer differently.
     *
     * @var array<string, array{inIt: bool, height: int}>
     */
    private array $segmentMemo = [];

    /** The deepest level the subtree being worked out has reached. */
    private int $reached = 0;

    /**
     * True while a cycle or the depth limit ended a chain early. Such an
     * answer is true of how it was reached rather than of the context, so it
     * is returned but never remembered.
     */
    private bool $truncated = false;

    /** What was worked out for a flag already, or null. */
    public function flagHeld(string $key): ?FlagResult
    {
        return $this->flagMemo[$key] ?? null;
    }

    /**
     * What was worked out for a segment already and still fits where it is
     * being asked for again, or null.
     *
     * @param int $depth Where it is being asked for now.
     * @param int $limit The deepest a chain may go.
     */
    public function segmentHeld(string $id, int $depth, int $limit): ?bool
    {
        $held = $this->segmentMemo[$id] ?? null;
        if ($held === null || $depth + $held['height'] > $limit) {
            return null;
        }
        $this->reached = max($this->reached, $depth + $held['height']);

        return $held['inIt'];
    }

    /** Notes that a chain ended early, so nothing above it is remembered. */
    public function truncate(): void
    {
        $this->truncated = true;
    }

    /**
     * Works out a flag, remembering it unless something beneath it was cut
     * short by a cycle or the depth limit.
     *
     * @param callable(): FlagResult $decide
     */
    public function rememberingFlag(string $key, callable $decide): FlagResult
    {
        $truncatedAbove = $this->truncated;
        $this->truncated = false;
        $answer = $decide();
        $truncatedHere = $this->truncated;
        $this->truncated = $truncatedAbove || $truncatedHere;
        if (!$truncatedHere) {
            $this->flagMemo[$key] = $answer;
        }

        return $answer;
    }

    /**
     * Works out a segment, remembering it with how far below it the work
     * reached, so it is only reused where that still fits.
     *
     * @param callable(): bool $decide
     */
    public function rememberingSegment(string $key, int $depth, callable $decide): bool
    {
        $truncatedAbove = $this->truncated;
        $reachedAbove = $this->reached;
        $this->truncated = false;
        $this->reached = $depth;
        $answer = $decide();
        $height = $this->reached - $depth;
        $truncatedHere = $this->truncated;
        $this->truncated = $truncatedAbove || $truncatedHere;
        $this->reached = max($reachedAbove, $this->reached);
        if (!$truncatedHere) {
            $this->segmentMemo[$key] = ['inIt' => $answer, 'height' => $height];
        }

        return $answer;
    }
}
