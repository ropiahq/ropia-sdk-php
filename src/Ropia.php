<?php

declare(strict_types=1);

namespace Ropia;

use DateTimeImmutable;
use LogicException;
use Ropia\Delivery\CurlHttp;
use Ropia\Delivery\Http;
use Ropia\Device\Answers;
use Ropia\Device\SignedContext;

/**
 * The Ropia client. Keeping the ruleset current happens in `connect()` and
 * `listen()`; every evaluation after that reads memory, never waits and never
 * raises. Create one per process.
 */
final class Ropia
{
    private readonly Connection $connection;
    private readonly ?string $deviceKey;
    private readonly ?string $deviceSigningSecret;

    /**
     * Checks the options and prepares the connection without opening it. A bad
     * option is refused here, where the mistake is easy to place, rather than
     * later out of a refresh. Nothing reaches the network until `connect()`.
     *
     * @param Http|null $http How requests are made. Pass one only to send them
     * through something of your own.
     */
    public function __construct(Options $options, ?Http $http = null)
    {
        $this->connection = new Connection($options->settle(), $http ?? new CurlHttp());
        $this->deviceKey = $options->deviceKey;
        $this->deviceSigningSecret = $options->deviceSigningSecret;
    }

    /**
     * Brings the ruleset up to date and starts answering from it.
     *
     * Call it once while your application starts. In a process that lives —
     * a worker, a command — call it again whenever you want the newest
     * ruleset: it only reaches the network when the copy held is older than
     * `pollIntervalMs`, and only in the one process that takes the refresh.
     *
     * @return bool Whether a ruleset is now held. False means every evaluation
     * will answer what the caller said to answer while unknown, and
     * `status()->lastError` says why; it never raises, because an application
     * starts whether or not Ropia is reachable.
     */
    public function connect(): bool
    {
        return $this->connection->connect();
    }

    /**
     * Holds the stream for a while, taking anything that arrives into use.
     *
     * Only for `updates: 'stream'`. Call it in a loop in a process whose job is
     * to keep the ruleset current, which is what `bin/ropia-sync` does, or
     * between pieces of work in a process that lives. It comes back when the
     * time is up, and sooner only if the SDK has given up.
     *
     * @param float $seconds How long to give it.
     * @return bool Whether a ruleset is now held.
     * @throws LogicException If this client polls, because a polling client has
     * no stream to hold and quietly doing nothing would hide that.
     */
    public function listen(float $seconds): bool
    {
        return $this->connection->listen($seconds);
    }

    /**
     * Whether a flag is on for this context.
     *
     * @param array<string, mixed> $context Facts about the user that rules may
     * match on, such as `['userId' => $user->id, 'country' => 'GB']`.
     * @param bool $whenUnknown Used only while the flag is unknown: before the
     * first ruleset arrives, or when the key is not in it.
     */
    public function isOn(string $key, array $context = [], bool $whenUnknown = false): bool
    {
        return $this->isOnDetail($key, $context, $whenUnknown)->value;
    }

    /**
     * Whether a flag is on, with what decided it. Use this one for a flag
     * behind an experiment: the `variantId` is the thing an experiment exists
     * to produce, and without it there is nothing to join your own
     * measurements against.
     *
     * Takes the same arguments as {@see isOn}.
     *
     * @param array<string, mixed> $context
     */
    public function isOnDetail(string $key, array $context = [], bool $whenUnknown = false): FlagResult
    {
        $reporter = $this->connection->reporter();
        if ($reporter === null || !$reporter->counting()) {
            return $this->answer($key, $context, $whenUnknown);
        }
        $started = hrtime(true);
        $result = $this->answer($key, $context, $whenUnknown);
        $reporter->observe($key, $result, (hrtime(true) - $started) / 1000, $context);

        return $result;
    }

    /** What {@see isOn} and {@see isOnDetail} share, with nothing counted. */
    private function answer(string $key, array $context, bool $whenUnknown): FlagResult
    {
        return $this->connection->evaluator()?->flag($key, $context, $whenUnknown)
            ?? new FlagResult($whenUnknown, Reason::NOT_FOUND);
    }

    /**
     * A config's value for this context.
     *
     * @param mixed $whenUnknown Returned while the config is unknown. Its type
     * is the type you get back.
     * @param array<string, mixed> $context
     */
    public function config(string $key, mixed $whenUnknown, array $context = []): mixed
    {
        return $this->configDetail($key, $whenUnknown, $context)->value;
    }

    /**
     * Takes the same arguments as {@see config}, and also gives the reason.
     *
     * @param array<string, mixed> $context
     */
    public function configDetail(string $key, mixed $whenUnknown, array $context = []): ConfigResult
    {
        return $this->connection->evaluator()?->config($key, $context, $whenUnknown)
            ?? new ConfigResult($whenUnknown, Reason::NOT_FOUND);
    }

    /**
     * Whether this context may use an entitlement. Denied while unknown.
     *
     * @param array<string, mixed> $context
     * @param int|null $denyUnlessCheckedWithinMs Also deny unless Ropia said the rules are current
     * this recently, for work that must stop when access is taken away. At least twice `pollIntervalMs`.
     */
    public function isAllowed(string $key, array $context = [], ?int $denyUnlessCheckedWithinMs = null): bool
    {
        return $this->isAllowedDetail($key, $context, $denyUnlessCheckedWithinMs)->value;
    }

    /**
     * Like {@see isAllowed}, with the reason and how old the rules are.
     *
     * @param array<string, mixed> $context
     */
    public function isAllowedDetail(
        string $key,
        array $context = [],
        ?int $denyUnlessCheckedWithinMs = null,
    ): AllowedResult {
        return AllowedResult::decide(
            $this->connection->evaluator()?->entitlement($key, $context) ?? new Result(false, Reason::NOT_FOUND),
            $this->connection->rulesAgeMs(),
            $denyUnlessCheckedWithinMs,
        );
    }

    /**
     * Whether the guarded path is blocked. Without a limit, an unknown switch lets it run.
     *
     * @param int|null $blockUnlessCheckedWithinMs Also block unless Ropia said "not triggered"
     * this recently, for risky work such as payments. At least twice `pollIntervalMs`.
     */
    public function isKilled(string $key, ?int $blockUnlessCheckedWithinMs = null): bool
    {
        return $this->isKilledDetail($key, $blockUnlessCheckedWithinMs)->value;
    }

    /** Like {@see isKilled}, with the reason and how old the rules are. */
    public function isKilledDetail(string $key, ?int $blockUnlessCheckedWithinMs = null): KillSwitchResult
    {
        return KillSwitchResult::decide(
            $this->connection->evaluator()?->killSwitch($key) ?? new Result(false, Reason::NOT_FOUND),
            $this->connection->rulesAgeMs(),
            $blockUnlessCheckedWithinMs,
        );
    }

    /**
     * Says this user reached a goal, so the console can show which variant of
     * an experiment did better. Sends nothing unless
     * `recordExperimentAssignments` is on and a running experiment measures
     * this goal.
     *
     * @param string $goal The goal's key, as the experiment shows it.
     * @param array<string, mixed> $context The same facts, with the same id,
     * as the flag was checked with.
     */
    public function track(string $goal, array $context): void
    {
        $this->connection->reporter()?->reached($goal, $context);
    }

    /** Whether requests should be refused now, and what to answer them with. */
    public function maintenance(): Maintenance
    {
        $refused = $this->connection->evaluator()?->maintenance(microtime(true) * 1000)->value ?? false;

        return $refused ? $this->connection->refusal() : new Maintenance(false);
    }

    /**
     * Sends what has been counted without waiting for the next report to fall
     * due: for a process about to stop, or an application that would rather
     * report at a moment of its own choosing. It never raises.
     */
    public function flush(): void
    {
        $this->connection->flush();
    }

    /**
     * Everything an app on a user's device may see, decided here from the
     * ruleset this process already holds. Makes no request to Ropia.
     *
     * Render it into the page and the device SDK is ready when the page first
     * appears, with no request and no flash of the wrong thing. A key whose
     * switch for apps on users' devices is off is left out, so it never
     * reaches the HTML.
     *
     * @param array<string, mixed> $context Facts about the user, as for any
     * other evaluation.
     * @param bool $entitlements Whether the page may be told what this user is
     * entitled to. Pass false where the page refreshes through a device key
     * that does not use signed contexts, so what the page first showed does
     * not vanish when Ropia answers with none.
     * @return array<string, mixed> The same shape `POST /v1/device/resolve`
     * answers with, and when Ropia last said the rules behind it are the
     * newest. Ready for `json_encode`.
     * @throws LogicException Before the first ruleset has arrived: call
     * `connect()` first.
     */
    public function answersForDevice(array $context = [], bool $entitlements = true, ?DateTimeImmutable $now = null): array
    {
        $evaluator = $this->connection->evaluator();
        if ($evaluator === null) {
            throw new LogicException(
                'Call connect() first. Ropia has no rules to use yet.',
            );
        }

        return Answers::build($evaluator, (int) ($evaluator->document['version'] ?? 0), $context, $entitlements, $now)
            + ['rulesAgeMs' => $this->connection->rulesAgeMs(), 'rulesCheckedAt' => $this->connection->checkedAt()];
    }

    /**
     * A signed string your page can send to Ropia, so Ropia will trust these
     * facts about the user. Needed for entitlements, and for any device key
     * set to require signed contexts.
     *
     * @param array<string, mixed> $context Facts about the user. Your server's
     * word, not the page's.
     * @param int $expiresInSeconds How long it lasts. One hour by default, a
     * day at most.
     * @throws LogicException If this client was given no device key and
     * signing secret.
     * @throws \InvalidArgumentException If it is asked to last longer than a day.
     */
    public function signedContextForDevice(
        array $context = [],
        int $expiresInSeconds = SignedContext::DEFAULT_SECONDS,
        ?DateTimeImmutable $now = null,
    ): string {
        if ($this->deviceKey === null || $this->deviceSigningSecret === null) {
            throw new LogicException(
                'This Ropia was given no device credentials, so it cannot sign a context. '
                . 'Pass deviceKey and deviceSigningSecret from the console when you create it.',
            );
        }

        return SignedContext::sign($this->deviceSigningSecret, $this->deviceKey, $context, $expiresInSeconds, $now);
    }

    /** The connection and the ruleset now answering evaluations. */
    public function status(): Status
    {
        return $this->connection->status();
    }

    /** Stops refreshing and ends any stream. The ruleset already held keeps answering evaluations. */
    public function close(): void
    {
        $this->connection->close();
    }
}
