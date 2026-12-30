<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\EventStream;
use Ropia\Delivery\Http;
use Ropia\Delivery\Reply;
use Ropia\RopiaError;

/** A Ropia that answers from a script, so the delivery path can be driven without a server. */
final class FakeRopia implements Http
{
    /** @var list<string> Every address asked for, in order. */
    public array $asked = [];

    /** @var array<string, list<Reply>> Replies waiting for each address, oldest first. */
    private array $waiting = [];

    /** @var array<string, array<string, string>> The headers the last request to each address carried. */
    public array $sent = [];

    /** @var array<string, string> The body of the last thing sent to each address, read back out of its gzip. */
    public array $posted = [];

    /** @var array<string, list<string>> Every body sent to each address, in order, for a test that expects several. */
    public array $postedEach = [];

    public int $tookMs = 0;

    /** Queues what an address answers. The last reply queued answers every later request to it. */
    public function willAnswer(string $url, Reply $reply): void
    {
        $this->waiting[$url][] = $reply;
    }

    public function get(string $url, array $headers, int $timeoutMs): Reply
    {
        $this->asked[] = $url;
        $this->sent[$url] = $headers;
        $waiting = $this->waiting[$url] ?? [];
        if ($waiting === []) {
            throw new RopiaError('NETWORK', "Ropia could not be reached: nothing is listening at $url.");
        }
        usleep($this->tookMs * 1000);

        return count($waiting) === 1 ? $waiting[0] : array_shift($this->waiting[$url]);
    }

    public function post(string $url, array $headers, string $body, int $timeoutMs): Reply
    {
        $this->asked[] = $url;
        $this->sent[$url] = $headers;
        $this->posted[$url] = str_starts_with($headers['Content-Encoding'] ?? '', 'gzip')
            ? (string) gzdecode($body)
            : $body;
        $this->postedEach[$url][] = $this->posted[$url];

        return $this->waiting[$url][0] ?? new Reply(202, '');
    }

    /** The stream this Ropia hands out, if a test set one up. */
    public ?EventStream $stream = null;

    public function stream(string $url, array $headers, int $connectTimeoutMs): EventStream
    {
        $this->asked[] = 'STREAM ' . $url;
        $this->sent[$url] = $headers;
        usleep($this->tookMs * 1000);

        return $this->stream ?? new FakeStream(503, '', 'text/plain');
    }

    /** How many times an address was asked for. */
    public function timesAsked(string $url): int
    {
        return count(array_filter($this->asked, static fn (string $at): bool => $at === $url));
    }
}
