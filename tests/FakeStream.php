<?php

declare(strict_types=1);

namespace Ropia\Tests;

use Ropia\Delivery\EventStream;

/** A stream that hands out what a test wrote for it, a chunk at a time. */
final class FakeStream implements EventStream
{
    /** @var list<string|null> What each read returns, in order. A null ends the stream. */
    private array $chunks = [];

    public function __construct(
        private readonly int $status = 200,
        private readonly string $body = '',
        private readonly string $contentType = 'text/event-stream',
        /** @var array<string, string> */
        private readonly array $headers = [],
    ) {
    }

    /** Queues bytes for a later read. A null ends the stream when it is reached. */
    public function willSend(string|null ...$chunks): self
    {
        foreach ($chunks as $chunk) {
            $this->chunks[] = $chunk;
        }

        return $this;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function header(string $name): ?string
    {
        return strtolower($name) === 'content-type' ? $this->contentType : $this->headers[strtolower($name)] ?? null;
    }

    public function read(float $seconds): ?string
    {
        if ($this->chunks === []) {
            return $this->body === '' ? '' : $this->body;
        }

        return $this->chunks[0] === null ? null : array_shift($this->chunks);
    }

    public function close(): void
    {
        $this->chunks = [];
    }
}
