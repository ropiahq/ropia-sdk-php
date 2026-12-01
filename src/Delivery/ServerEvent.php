<?php

declare(strict_types=1);

namespace Ropia\Delivery;

/** One message from a Ropia stream. */
final class ServerEvent
{
    public function __construct(
        /** What kind of message it is: `ruleset`, `heartbeat`, and the rest. */
        public readonly string $event,
        /** Its body, which is JSON for every kind that carries one. */
        public readonly string $data,
        /** The version this message carries, or an empty string when it carries none. */
        public readonly string $id = '',
    ) {
    }

    /**
     * The body read as JSON.
     *
     * @return array<string, mixed> Its fields, or nothing when the body is not
     * a JSON object. A message that cannot be read carries nothing rather than
     * ending the stream, since every field one can hold is optional anyway.
     */
    public function payload(): array
    {
        $decoded = json_decode($this->data, true);

        return is_array($decoded) ? $decoded : [];
    }
}
