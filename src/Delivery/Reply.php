<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** What came back from one request. */
final class Reply
{
    /** @param array<string, string> $headers Header names lowercased, so a lookup does not depend on the server's spelling. */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        private readonly array $headers = [],
    ) {
    }

    /** One header, or null when the reply carried none of that name. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * The body read as JSON.
     *
     * @return array<string, mixed>|null Null when the body is not a JSON object.
     */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }
}
