<?php

declare(strict_types=1);

namespace Ropia\Delivery;

use Ropia\RopiaError;

/**
 * Turns the bytes of a Ropia stream into messages. Ropia ends lines with a
 * line feed only, so carriage returns are not handled.
 */
final class EventParser
{
    /** A ruleset document is at most 8 MiB; nothing legitimate is larger than this. */
    private const MAX_EVENT_BYTES = 16 << 20;

    private string $buffer = '';

    /**
     * Takes one chunk of the stream and returns every message it completes.
     *
     * A chunk may carry several messages, part of one, or only the second half
     * of the blank line that ended the last.
     *
     * @return list<ServerEvent> In arrival order; empty while a message is
     * still only part way here.
     * @throws RopiaError With code `PROTOCOL` if one message grows past 16 MiB,
     * which is not something Ropia sends.
     */
    public function push(string $chunk): array
    {
        $this->buffer .= $chunk;
        if (strlen($this->buffer) > self::MAX_EVENT_BYTES) {
            $this->buffer = '';

            throw new RopiaError('PROTOCOL', 'The stream sent a message larger than 16 MiB.');
        }
        $events = [];
        while (($end = strpos($this->buffer, "\n\n")) !== false) {
            $block = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 2);
            $event = self::read($block);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * Reads one block of fields.
     *
     * @return ServerEvent|null Null for a block carrying no `data` field,
     * which is what the server-sent events specification asks for, and is how
     * a comment-only keep-alive passes through without waking the client.
     */
    private static function read(string $block): ?ServerEvent
    {
        $id = '';
        $event = 'message';
        $data = null;
        foreach (explode("\n", $block) as $line) {
            if ($line === '' || $line[0] === ':') {
                continue;
            }
            $at = strpos($line, ':');
            $field = $at === false ? $line : substr($line, 0, $at);
            $value = $at === false ? '' : substr($line, ($line[$at + 1] ?? '') === ' ' ? $at + 2 : $at + 1);
            if ($field === 'data') {
                $data = $data === null ? $value : $data . "\n" . $value;
            } elseif ($field === 'event') {
                $event = $value;
            } elseif ($field === 'id') {
                $id = $value;
            }
        }

        return $data === null ? null : new ServerEvent($event, $data, $id);
    }
}
