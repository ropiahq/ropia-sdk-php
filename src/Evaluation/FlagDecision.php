<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use Ropia\FlagResult;
use Ropia\Reason;

/**
 * The order a flag is decided in. Each step either answers, or hands on to the
 * next, and `conformance/v1` pins that order for every SDK.
 */
final class FlagDecision
{
    /**
     * @param array<string, array<string, mixed>> $flags Every flag in the document, by key.
     */
    public function __construct(
        private readonly array $flags,
        private readonly Audience $audience,
    ) {
    }

    /**
     * Decides one flag, absorbing anything its rules raise.
     *
     * @param bool $fallback Used only when the document holds no such flag.
     * @param array<string, true> $visiting Flags already being decided further
     * up a prerequisite chain, so a cycle is caught instead of followed.
     * @return FlagResult A flag whose rules cannot be read answers its own
     * configured fallback with reason `ERROR`. This never raises.
     */
    public function of(string $key, bool $fallback, Facts $facts, array $visiting = []): FlagResult
    {
        $flag = $this->flags[$key] ?? null;
        if ($flag === null) {
            return new FlagResult($fallback, Reason::NOT_FOUND);
        }
        $held = $facts->working->flagHeld($key);
        if ($held !== null) {
            return $held;
        }

        return $facts->working->rememberingFlag($key, function () use ($flag, $facts, $visiting): FlagResult {
            try {
                return $this->resolve($flag, $facts, $visiting);
            } catch (UnknownValue) {
                return new FlagResult(($flag['defaultFallback'] ?? '') === 'on', Reason::ERROR);
            }
        });
    }

    /**
     * @param array<string, mixed> $flag
     * @param array<string, true> $visiting
     * @throws UnknownValue If the ruleset uses something this SDK does not know.
     */
    private function resolve(array $flag, Facts $facts, array $visiting): FlagResult
    {
        if ($this->prerequisitesFailed($flag, $facts, $visiting)) {
            return new FlagResult(false, Reason::PREREQUISITE_FAILED);
        }
        $override = Override::boolFor($flag['overrides'] ?? [], $facts->targetId());
        if ($override !== null) {
            return new FlagResult($override, Reason::TARGET_OVERRIDE);
        }
        if (($flag['enabled'] ?? false) !== true) {
            return new FlagResult(false, Reason::ENVIRONMENT_OFF);
        }

        $ruleId = null;
        $targeting = $flag['targeting'] ?? null;
        if ($targeting !== null) {
            $ruleId = $this->audience->matched($targeting, $facts);
            if ($ruleId === null) {
                return $this->outsideAudience($targeting['noMatch'] ?? '');
            }
        }

        $experiment = $flag['experiment'] ?? null;
        if ($experiment !== null) {
            return $this->experimentGroup($flag, $experiment, $ruleId, $facts);
        }
        $rollout = $flag['rollout'] ?? null;
        if ($rollout !== null) {
            return $this->rolloutShare($flag, $rollout, $ruleId, $facts);
        }

        return new FlagResult(true, Reason::ELIGIBLE, $ruleId);
    }

    /**
     * Whether a flag this one depends on is off for this context, so this one
     * is too.
     *
     * @param array<string, mixed> $flag
     * @param array<string, true> $visiting
     */
    private function prerequisitesFailed(array $flag, Facts $facts, array $visiting): bool
    {
        $prerequisites = $flag['prerequisiteFlagKeys'] ?? [];
        if ($prerequisites === []) {
            return false;
        }
        $visiting[$flag['flagKey']] = true;
        foreach ($prerequisites as $prerequisite) {
            if (isset($visiting[$prerequisite])) {
                $facts->working->truncate();

                return true;
            }
            if (!$this->of($prerequisite, false, $facts, $visiting)->value) {
                return true;
            }
        }

        return false;
    }

    /** The flag's own choice for the users its targeting does not reach. */
    private function outsideAudience(string $noMatch): FlagResult
    {
        return match ($noMatch) {
            'on', 'environment' => new FlagResult(true, Reason::NO_MATCH),
            'off' => new FlagResult(false, Reason::NO_MATCH),
            default => throw new UnknownValue('no-match choice'),
        };
    }

    /**
     * Which of the two groups this context is in. Below the control's line is
     * the control group, which gets the flag off on purpose; above it is the
     * treatment. Nobody is left out: an experiment sorts, it does not narrow.
     *
     * @param array<string, mixed> $flag
     * @param array<string, mixed> $experiment
     */
    private function experimentGroup(array $flag, array $experiment, ?string $ruleId, Facts $facts): FlagResult
    {
        $unit = $this->splitBy($experiment['exposureUnit'] ?? '', $facts);
        if ($unit === null) {
            return new FlagResult(false, Reason::ASSIGNMENT_ID_MISSING, $ruleId);
        }
        $variants = $experiment['variants'] ?? [];
        if (count($variants) !== 2 || ($variants[0]['id'] ?? null) !== 'control') {
            throw new UnknownValue('experiment variants');
        }
        [$control, $treatment] = $variants;
        $point = Point::of('experiment', $flag['flagKey'], $flag['salt'] ?? '', $unit);

        return $point < Point::lineFor($control['trafficPercent'] ?? 0)
            ? new FlagResult(false, Reason::EXPERIMENT, $ruleId, $control['id'])
            : new FlagResult(true, Reason::EXPERIMENT, $ruleId, $treatment['id'] ?? null);
    }

    /**
     * Whether this context is inside the share the flag is rolled out to. The
     * point is fixed for a user, so the same user keeps the same answer, and
     * raising the percentage only ever moves the line past more of them.
     *
     * @param array<string, mixed> $flag
     * @param array<string, mixed> $rollout
     */
    private function rolloutShare(array $flag, array $rollout, ?string $ruleId, Facts $facts): FlagResult
    {
        // Nobody and everybody need no point, so they answer without an id.
        $percentage = $rollout['percentage'] ?? 0;
        if ($percentage <= 0) {
            return new FlagResult(false, Reason::ROLLOUT, $ruleId);
        }
        if ($percentage >= 100) {
            return new FlagResult(true, Reason::ROLLOUT, $ruleId);
        }
        $unit = $facts->assignmentId('userId');
        if ($unit === null) {
            return new FlagResult(false, Reason::ASSIGNMENT_ID_MISSING, $ruleId);
        }
        $inside = Point::of('rollout', $flag['flagKey'], $flag['salt'] ?? '', $unit) < Point::lineFor($percentage);

        return new FlagResult($inside, Reason::ROLLOUT, $ruleId);
    }

    /**
     * The id an experiment splits by.
     *
     * @return string|null Null when the context carries no such id.
     * @throws UnknownValue If the exposure unit is one this SDK does not know.
     */
    public function splitBy(string $exposureUnit, Facts $facts): ?string
    {
        return match ($exposureUnit) {
            'user_id' => $facts->assignmentId('userId'),
            'session_id' => $facts->assignmentId('sessionId'),
            'tenant_id' => $facts->assignmentId('targetId'),
            default => throw new UnknownValue('exposure unit'),
        };
    }
}
