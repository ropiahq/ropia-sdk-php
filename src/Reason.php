<?php

declare(strict_types=1);

namespace Ropia;

/**
 * Why an evaluation answered what it did. The console turns these into
 * sentences; the SDK reports the code. They are spelled identically in every
 * Ropia SDK, so an application can log one and compare it across languages.
 */
enum Reason: string
{
    /** No ruleset has arrived, or the key is not in it. */
    case NOT_FOUND = 'NOT_FOUND';
    /** A flag this one depends on is off for this context. */
    case PREREQUISITE_FAILED = 'PREREQUISITE_FAILED';
    /** A value set for this one customer, which wins over every rule. */
    case TARGET_OVERRIDE = 'TARGET_OVERRIDE';
    /** The flag is switched off for this environment. */
    case ENVIRONMENT_OFF = 'ENVIRONMENT_OFF';
    /** The context is outside the flag's audience. */
    case NO_MATCH = 'NO_MATCH';
    /** The context carries no id to split by, so no share could be decided. */
    case ASSIGNMENT_ID_MISSING = 'ASSIGNMENT_ID_MISSING';
    /** An experiment sorted this context into a variant. */
    case EXPERIMENT = 'EXPERIMENT';
    /** A rollout decided whether this context is inside the share. */
    case ROLLOUT = 'ROLLOUT';
    /** The context is in the audience, and nothing narrows it further. */
    case ELIGIBLE = 'ELIGIBLE';
    /** The ruleset uses something this SDK does not know, so the flag answered its own fallback. */
    case ERROR = 'ERROR';
    /** The config's value for this environment, with no override for this customer. */
    case ENVIRONMENT_DEFAULT = 'ENVIRONMENT_DEFAULT';
    /** The entitlement is switched off for this environment. */
    case INACTIVE = 'INACTIVE';
    /** The customer's plan decided it. */
    case PLAN_ACCESS = 'PLAN_ACCESS';
    /** Neither the context nor the registered customer names a plan. */
    case PLAN_MISSING = 'PLAN_MISSING';
    /** The plan named is not one of the workspace's plans. Check its spelling against the plan's key. */
    case PLAN_UNKNOWN = 'PLAN_UNKNOWN';
    /** The kill switch decided whether the guarded path is blocked. */
    case KILL_SWITCH = 'KILL_SWITCH';
    /** The kill switch was not triggered at last word, and that word is older than the caller allows. */
    case RULES_TOO_OLD = 'RULES_TOO_OLD';
    /** Maintenance mode decided whether requests are refused. */
    case MAINTENANCE = 'MAINTENANCE';
}
