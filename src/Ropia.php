<?php

declare(strict_types=1);

namespace Ropia;

use Ropia\Delivery\CurlHttp;
use Ropia\Delivery\Feed;
use Ropia\Delivery\Http;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Snapshot;
use Ropia\Evaluation\Evaluator;

/**
 * The Ropia client. Keeping the ruleset current happens in `connect()`; every
 * evaluation after that reads memory, never waits and never raises. Create one
 * per process.
 */
final class Ropia
{
    private readonly Settings $settings;

    private readonly Feed $feed;

    private ?Evaluator $evaluator = null;

    private ?Snapshot $held = null;

    /** What to answer while maintenance mode is on, built once when a ruleset arrives. */
    private Maintenance $refusing;

    private bool $connected = false;

    private bool $closed = false;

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
        $this->settings = $options->settle();
        $http ??= new CurlHttp();
        $this->feed = new Feed($this->settings, new Poll($this->settings, $http, new Published($this->settings, $http)));
        $this->refusing = new Maintenance(false);
    }

    /**
     * Brings the ruleset up to date and starts answering from it.
     *
     * Call it once while your application starts. In a process that lives —
     * a worker, a command — call it again whenever you want the newest
     * ruleset: it only reaches the network when the one held is older than
     * `pollIntervalMs`, and only in the one process that takes the refresh.
     *
     * @return bool Whether a ruleset is now held. False means every evaluation
     * will answer what the caller said to answer while unknown; it never
     * raises, because an application starts whether or not Ropia is reachable.
     */
    public function connect(): bool
    {
        if ($this->closed) {
            return $this->evaluator !== null;
        }
        $snapshot = $this->feed->current();
        if ($snapshot !== null && $snapshot !== $this->held) {
            $this->held = $snapshot;
            $this->evaluator = new Evaluator($snapshot->document);
            $this->refusing = self::refusalFrom($snapshot);
        }
        $this->connected = $this->feed->lastError() === null;

        return $this->evaluator !== null;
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
        return $this->evaluator?->flag($key, $context, $whenUnknown)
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
        return $this->evaluator?->config($key, $context, $whenUnknown)
            ?? new ConfigResult($whenUnknown, Reason::NOT_FOUND);
    }

    /**
     * Whether this context may use an entitlement. Denied while unknown.
     *
     * @param array<string, mixed> $context
     */
    public function isAllowed(string $key, array $context = []): bool
    {
        return $this->isAllowedDetail($key, $context)->value;
    }

    /**
     * Takes the same arguments as {@see isAllowed}, and also gives the reason.
     *
     * @param array<string, mixed> $context
     */
    public function isAllowedDetail(string $key, array $context = []): Result
    {
        return $this->evaluator?->entitlement($key, $context) ?? new Result(false, Reason::NOT_FOUND);
    }

    /** Whether the guarded path is blocked. A switch that is unknown lets the path run. */
    public function isKilled(string $key): bool
    {
        return $this->evaluator?->killSwitch($key)->value ?? false;
    }

    /** Whether requests should be refused now, and what to answer them with. */
    public function maintenance(): Maintenance
    {
        $refused = $this->evaluator?->maintenance(microtime(true) * 1000)->value ?? false;

        return $refused ? $this->refusing : new Maintenance(false);
    }

    /** The connection and the ruleset now answering evaluations. */
    public function status(): Status
    {
        $error = $this->feed->lastError();

        return new Status(
            connected: $this->connected,
            gaveUp: $error !== null && $error->fatal,
            closed: $this->closed,
            updates: $this->settings->updates,
            version: $this->held?->version(),
            publishedAt: $this->held?->document['publishedAt'] ?? null,
            lastError: $error,
        );
    }

    /** What the console says to tell callers while maintenance mode is on. */
    private static function refusalFrom(Snapshot $snapshot): Maintenance
    {
        $config = $snapshot->document['maintenanceMode']['config'];

        return new Maintenance(
            true,
            $config['maintenanceMessage'] ?? '',
            $config['httpResponse'] ?? '',
            $config['retryAfterSeconds'] ?? 0,
        );
    }

    /** Stops refreshing. The ruleset already held keeps answering evaluations. */
    public function close(): void
    {
        $this->closed = true;
        $this->connected = false;
    }
}
