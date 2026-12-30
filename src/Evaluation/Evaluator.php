<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use Ropia\ConfigResult;
use Ropia\FlagResult;
use Ropia\Reason;
use Ropia\Result;

/**
 * One ruleset document, indexed so that every evaluation is a lookup rather
 * than a scan. Nothing here touches the network or the clock, apart from the
 * time a caller hands {@see maintenance}.
 */
final class Evaluator
{
    /** @var array<string, string> The plan registered for each customer. */
    private array $targetPlans = [];

    /** @var array<string, array<string, mixed>> */
    private array $flags = [];

    /** @var array<string, array<string, mixed>> */
    private array $configs = [];

    /** @var array<string, array<string, mixed>> */
    private array $entitlements = [];

    /** @var array<string, string> */
    private array $killSwitches = [];

    private readonly FlagDecision $decision;

    /** Milliseconds since the epoch, or INF when maintenance has no timer. */
    private readonly float $autoDisableAt;

    /** @param array<string, mixed> $document A ruleset whose checksum has been verified. */
    public function __construct(public readonly array $document)
    {
        foreach ($document['flags'] ?? [] as $flag) {
            $this->flags[$flag['flagKey']] = $flag;
        }
        foreach ($document['configs'] ?? [] as $config) {
            $this->configs[$config['configKey']] = $config;
        }
        foreach ($document['entitlements'] ?? [] as $entitlement) {
            $this->entitlements[$entitlement['entitlementKey']] = $entitlement;
        }
        foreach ($document['killSwitches'] ?? [] as $killSwitch) {
            $this->killSwitches[$killSwitch['killSwitchKey']] = $killSwitch['state'];
        }
        foreach ($document['targets'] ?? [] as $target) {
            $this->targetPlans[$target['targetId']] = $target['plan'];
        }
        $segments = [];
        foreach ($document['segments'] ?? [] as $segment) {
            $segments[$segment['id']] = $segment;
        }
        $this->decision = new FlagDecision($this->flags, new Audience($segments));
        $this->autoDisableAt = Timestamp::milliseconds($document['maintenanceMode']['autoDisableAt'] ?? null);
    }

    /**
     * Whether a flag is on for this context.
     *
     * @param array<string, mixed> $context Facts about the user.
     * @param bool $whenUnknown Returned only when the flag is not in the document.
     */
    public function flag(string $key, array $context, bool $whenUnknown): FlagResult
    {
        return $this->flagAbout($key, $this->about($context), $whenUnknown);
    }

    /**
     * Answers any number of questions about one context, reading its facts
     * once and remembering the flags and segments already decided. Asking
     * this evaluator directly starts again for every question.
     *
     * @param array<string, mixed> $context Facts about the user.
     * @internal
     */
    public function about(array $context): Facts
    {
        return new Facts($context);
    }

    /**
     * Whether a flag is on, for a context already read.
     *
     * @internal
     */
    public function flagAbout(string $key, Facts $facts, bool $whenUnknown): FlagResult
    {
        return $this->decision->of($key, $whenUnknown, $facts);
    }

    /**
     * Who an `EXPERIMENT` result was assigned to: the flag's exposure unit and
     * the context's id for it.
     *
     * @param array<string, mixed> $context
     * @return array{unit: string, subjectId: string}|null Null when the flag
     * has no experiment, or the context carries no id for it.
     */
    public function exposure(string $key, array $context): ?array
    {
        $unit = $this->flags[$key]['experiment']['exposureUnit'] ?? null;
        if (!is_string($unit)) {
            return null;
        }
        try {
            $subjectId = $this->decision->splitBy($unit, new Facts($context));
        } catch (UnknownValue) {
            return null;
        }
        if ($subjectId === null) {
            return null;
        }
        // Which run of the experiment this was. A report may wait a day to be
        // delivered, and another run can be live on this flag by then.
        $runId = $this->flags[$key]['experiment']['runId'] ?? '';

        return ['unit' => $unit, 'subjectId' => $subjectId, 'runId' => is_string($runId) ? $runId : ''];
    }

    /**
     * The running experiments that measure a goal, with the id each one splits this context by.
     *
     * @param array<string, mixed> $context
     * @return list<array{runId: string, subjectId: string}>
     */
    public function measuring(string $goal, array $context): array
    {
        $found = [];
        foreach ($this->flags as $key => $flag) {
            if ($goal === '' || ($flag['experiment']['goal'] ?? null) !== $goal) {
                continue;
            }
            $exposure = $this->exposure((string) $key, $context);
            if ($exposure !== null && $exposure['runId'] !== '') {
                $found[] = ['runId' => $exposure['runId'], 'subjectId' => $exposure['subjectId']];
            }
        }

        return $found;
    }

    /**
     * A config's value for this context's customer.
     *
     * @param array<string, mixed> $context
     * @param mixed $whenUnknown Returned only when the config is not in the document.
     */
    public function config(string $key, array $context, mixed $whenUnknown): ConfigResult
    {
        return $this->configAbout($key, $this->about($context), $whenUnknown);
    }

    /**
     * A config's value, for a context already read.
     *
     * @internal
     */
    public function configAbout(string $key, Facts $facts, mixed $whenUnknown): ConfigResult
    {
        $config = $this->configs[$key] ?? null;
        if ($config === null) {
            return new ConfigResult($whenUnknown, Reason::NOT_FOUND);
        }
        $overrides = $config['overrides'] ?? [];
        if ($overrides !== []) {
            $targetId = $facts->targetId();
            if ($targetId !== '') {
                foreach ($overrides as $override) {
                    if ($override['targetId'] === $targetId) {
                        return new ConfigResult($override['value'], Reason::TARGET_OVERRIDE);
                    }
                }
            }
        }

        return new ConfigResult($config['value'], Reason::ENVIRONMENT_DEFAULT);
    }

    /**
     * Whether a customer's plan allows a feature.
     *
     * @param array<string, mixed> $context The plan is read from `plan`, or
     * from the plan registered for `targetId` when the context omits it.
     * @return Result An unknown key is denied.
     */
    public function entitlement(string $key, array $context): Result
    {
        return $this->entitlementAbout($key, $this->about($context));
    }

    /**
     * Whether a plan allows a feature, for a context already read.
     *
     * @internal
     */
    public function entitlementAbout(string $key, Facts $facts): Result
    {
        $entitlement = $this->entitlements[$key] ?? null;
        if ($entitlement === null) {
            return new Result(false, Reason::NOT_FOUND);
        }
        $override = Override::boolFor($entitlement['overrides'] ?? [], $facts->targetId());
        if ($override !== null) {
            return new Result($override, Reason::TARGET_OVERRIDE);
        }
        if (($entitlement['active'] ?? false) !== true) {
            return new Result(false, Reason::INACTIVE);
        }
        $plan = $facts->plan() ?? ($this->targetPlans[$facts->targetId()] ?? null);
        if ($plan === null) {
            return new Result(false, Reason::PLAN_MISSING);
        }
        $included = Plan::includes($entitlement['planAccess'] ?? [], $plan);

        return $included === null
            ? new Result(false, Reason::PLAN_UNKNOWN)
            : new Result($included, Reason::PLAN_ACCESS);
    }

    /** Whether the guarded path is blocked. A switch that is not in the document never blocks it. */
    public function killSwitch(string $key): Result
    {
        $state = $this->killSwitches[$key] ?? null;
        if ($state === null) {
            return new Result(false, Reason::NOT_FOUND);
        }

        return new Result($state === 'triggered', Reason::KILL_SWITCH);
    }

    /**
     * Whether requests should be refused.
     *
     * @param float $nowMs The caller's own clock, in milliseconds since the
     * epoch. Once `autoDisableAt` has passed the answer is no, even on a
     * document that still says maintenance is active, so a process that has
     * lost its connection does not refuse requests for ever.
     */
    public function maintenance(float $nowMs): Result
    {
        $active = ($this->document['maintenanceMode']['status'] ?? '') === 'active' && $nowMs < $this->autoDisableAt;

        return new Result($active, Reason::MAINTENANCE);
    }
}
