<?php

declare(strict_types=1);

namespace Ropia\Device;

use InvalidArgumentException;
use JsonSerializable;
use stdClass;

/**
 * Writes the facts that go inside a signed context, and refuses anything
 * Ropia could not read back.
 *
 * Facts are plain data: null, true or false, a number, text, a list, or a
 * map. A PHP array with keys 0, 1, 2 is written as a list; to send an object
 * whose keys are numbers, pass an `stdClass`, as `(object) [...]` makes. An
 * object of any other class is refused unless it has `jsonSerialize()`,
 * which says what a page may see.
 */
final class SignedFacts
{
    private const WRITE = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    /** How deep facts may nest. A ring of objects runs into this and stops. */
    private const MAX_DEPTH = 32;

    /**
     * Writes a map, keys in order, always as an object. A map whose keys all
     * happen to be numbers is still an object: a page given one once must not
     * be given a list of the same things the next time.
     *
     * @param array<array-key, mixed> $entries
     * @param string $path Where this sits, so an error names what to look at.
     * @throws InvalidArgumentException If Ropia cannot be given one of these.
     */
    public static function map(array $entries, string $path, int $depth = 1): string
    {
        if ($entries === []) {
            return '{}';
        }
        $keys = array_map(strval(...), array_keys($entries));
        sort($keys, SORT_STRING);
        $parts = [];
        foreach ($keys as $key) {
            $under = $path . '.' . $key;
            $parts[] = self::text($key, $under) . ':' . self::one($entries[$key], $under, $depth + 1);
        }

        return '{' . implode(',', $parts) . '}';
    }

    /**
     * Writes text, or refuses it where Ropia could not read it back.
     *
     * @throws InvalidArgumentException If it is not valid UTF-8.
     */
    public static function text(string $value, string $path): string
    {
        $written = json_encode($value, self::WRITE);
        if ($written === false) {
            throw new InvalidArgumentException(
                'The text at ' . $path . ' is not valid UTF-8, so Ropia cannot read it back. '
                . 'Check what your application put there.',
            );
        }

        return $written;
    }

    /**
     * Writes one fact, with every object's keys in order.
     *
     * Ropia checks the bytes it was handed before it reads them, so nothing
     * about the protocol depends on that order. It is here so that signing
     * the same facts twice writes the same string, which is what lets the
     * shared fixtures pin one signature instead of one per run.
     *
     * @throws InvalidArgumentException If Ropia cannot be given this.
     */
    private static function one(mixed $value, string $path, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException(
                'The facts at ' . $path . ' go more than ' . self::MAX_DEPTH
                . ' deep, or lead back to themselves. Sign a flatter set of facts.',
            );
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            return self::written($value, $path);
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidArgumentException(
                    'The number at ' . $path . ' is infinity or not a number, which JSON cannot hold.',
                );
            }

            return self::written($value, $path);
        }
        if (is_string($value)) {
            return self::text($value, $path);
        }
        if ($value instanceof JsonSerializable) {
            return self::one($value->jsonSerialize(), $path, $depth);
        }
        if ($value instanceof stdClass) {
            return self::map(get_object_vars($value), $path, $depth);
        }
        if (is_object($value)) {
            throw new InvalidArgumentException(
                'The facts at ' . $path . ' are a ' . $value::class . '. Ropia is given plain facts only, because '
                . 'reading an object would read its private fields too, and anyone holding the signed string can '
                . 'read what went into it. Pass an array, or give the class a jsonSerialize() saying what a page may see.',
            );
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = [];
                foreach ($value as $at => $inner) {
                    $parts[] = self::one($inner, $path . '[' . $at . ']', $depth + 1);
                }

                return '[' . implode(',', $parts) . ']';
            }

            return self::map($value, $path, $depth);
        }

        throw new InvalidArgumentException(
            'The facts at ' . $path . ' are a ' . gettype($value) . ', which Ropia cannot be given.',
        );
    }

    /**
     * Writes a value JSON always holds, and says so plainly if it cannot.
     *
     * @throws InvalidArgumentException If it cannot be written.
     */
    private static function written(mixed $value, string $path): string
    {
        $written = json_encode($value, self::WRITE);
        if ($written === false) {
            throw new InvalidArgumentException(
                'The fact at ' . $path . ' cannot be written as JSON: ' . json_last_error_msg() . '.',
            );
        }

        return $written;
    }
}
