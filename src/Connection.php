<?php

declare(strict_types=1);

namespace Ropia;

use LogicException;
use Ropia\Delivery\Feed;
use Ropia\Delivery\Http;
use Ropia\Delivery\Listener;
use Ropia\Delivery\Poll;
use Ropia\Delivery\Published;
use Ropia\Delivery\Snapshot;
use Ropia\Delivery\Stream;
use Ropia\Delivery\StreamedRuleset;
use Ropia\Evaluation\Evaluator;
use Ropia\Telemetry\Reporter;
use Ropia\Telemetry\Sender;

/**
 * How a client is kept supplied with a ruleset, whether it polls or holds a
 * stream open. Everything that reaches the network is here; the client itself
 * only reads what this has put in memory.
 */
final class Connection
{
    private readonly Feed $feed;

    /** Set only when this process holds the stream itself. */
    private readonly ?Listener $listener;

    private ?Evaluator $evaluator = null;

    private ?Snapshot $held = null;

    private Maintenance $refusing;

    private bool $connected = false;

    private bool $closed = false;

    private readonly ?Reporter $reporter;

    public function __construct(private readonly Settings $settings, Http $http)
    {
        $published = new Published($settings, $http);
        $poll = new Poll($settings, $http, $published);
        $this->feed = new Feed($settings, $poll);
        $this->listener = $settings->updates === 'stream'
            ? new Listener($settings, new Stream($settings, $http, new StreamedRuleset($settings, $published, $poll)))
            : null;
        $this->refusing = new Maintenance(false);
        $this->reporter = $settings->reportUsage
            ? new Reporter(
                $settings,
                new Sender($settings, $http),
                $settings->counts,
                fn (): ?int => $this->held?->version(),
                fn (string $key, array $context): ?array => $this->evaluator?->exposure($key, $context),
                fn (string $goal, array $context): array => $this->evaluator?->measuring($goal, $context) ?? [],
            )
            : null;
    }

    /** What counts evaluations, or null when the application turned reporting off. */
    public function reporter(): ?Reporter
    {
        return $this->reporter;
    }

    /** Sends what has been counted, without waiting for the next report to fall due. */
    public function flush(): void
    {
        $this->reporter?->report(whatever: true);
    }

    /** What answers evaluations, or null while no ruleset is held. */
    public function evaluator(): ?Evaluator
    {
        return $this->evaluator;
    }

    /** What to answer callers with while maintenance mode is on. */
    public function refusal(): Maintenance
    {
        return $this->refusing;
    }

    /**
     * Brings the ruleset up to date.
     *
     * @return bool Whether a ruleset is now held. A false leaves the reason
     * in `status()->lastError`. It never raises: an application starts
     * whether or not Ropia is reachable.
     */
    public function connect(): bool
    {
        if ($this->closed) {
            return $this->evaluator !== null;
        }
        if ($this->listener !== null) {
            if ($this->evaluator !== null) {
                return $this->listen(null);
            }
            $held = $this->listen(null);
            // A stream that opens and then says nothing still answers false,
            // and a false with no error leaves the caller nothing to read.
            if (!$held) {
                $this->listener->noAnswer();
                $this->connected = $this->listener->connected();
            }

            return $held;
        }
        $this->adopt($this->feed->current());
        $this->connected = $this->feed->lastError() === null;
        $this->reportIfNobodyIsWaiting();

        return $this->evaluator !== null;
    }

    /**
     * Holds the stream for a while, taking in what arrives.
     *
     * @param float|null $seconds Null waits until up to date, `connectTimeoutMs` at most.
     * @return bool Whether a ruleset is held.
     * @throws LogicException If this client polls.
     */
    public function listen(?float $seconds): bool
    {
        $listener = $this->listener;
        if ($listener === null) {
            throw new LogicException('listen() needs updates: "stream". This client polls, so call connect() instead.');
        }
        if (!$this->closed) {
            $most = $this->settings->connectTimeoutMs / 1000;
            match (true) {
                $seconds !== null => $listener->listen($seconds),
                $this->evaluator === null => $listener->listen($most, untilDelivered: true),
                default => $listener->catchUp($most),
            };
            $this->adopt($listener->held());
            $this->connected = $listener->connected();
            $this->reportIfNobodyIsWaiting();
        }

        return $this->evaluator !== null;
    }

    /** The connection and the ruleset answering evaluations. */
    public function status(): Status
    {
        $error = $this->listener?->lastError() ?? $this->feed->lastError();

        return new Status(
            connected: $this->connected,
            gaveUp: $this->listener?->gaveUp() ?? ($error !== null && $error->fatal),
            closed: $this->closed,
            updates: $this->settings->updates,
            version: $this->held?->version(),
            publishedAt: $this->held?->document['publishedAt'] ?? null,
            lastError: $error,
            checkedAt: $this->checkedAt(),
        );
    }

    /** How long ago Ropia said the rules in use are the newest, or null if not known. */
    public function rulesAgeMs(): ?int
    {
        return $this->held?->ageMs();
    }

    /** When Ropia last said the rules in use are the newest, or null if not known. */
    public function checkedAt(): ?string
    {
        return $this->held?->checkedAt();
    }

    /** Stops refreshing and ends any stream. The ruleset already held keeps answering. */
    public function close(): void
    {
        $this->closed = true;
        $this->connected = false;
        $this->listener?->close();
        $this->reporter?->report(whatever: true);
    }

    /**
     * Reports while a process works, but only where no one is waiting on a
     * reply.
     *
     * A process that lives counts for hours, and Ropia takes a window of at
     * most ten minutes, so it has to report as it goes or its counts would
     * all be attributed to the last ten. A web request must not: whoever
     * asked for that page would be the one waiting for the report.
     */
    private function reportIfNobodyIsWaiting(): void
    {
        if (Runtime::canHoldAStream()) {
            $this->reporter?->report();
        }
    }

    /** Takes a ruleset into use, and builds what maintenance mode would answer. */
    private function adopt(?Snapshot $snapshot): void
    {
        if ($snapshot === null || $snapshot === $this->held) {
            return;
        }
        $same = $this->held?->document === $snapshot->document;
        $this->held = $snapshot;
        if ($same) {
            return;
        }
        $this->evaluator = new Evaluator($snapshot->document);
        $config = $snapshot->document['maintenanceMode']['config'] ?? [];
        $this->refusing = new Maintenance(
            true,
            $config['maintenanceMessage'] ?? '',
            $config['httpResponse'] ?? '',
            $config['retryAfterSeconds'] ?? 0,
        );
    }
}
