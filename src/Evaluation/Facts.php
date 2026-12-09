<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use stdClass;

/**
 * What the application said about the caller, read the way every SDK reads it.
 *
 * A context is facts about the user: `userId`, `country`, `plan`. It never
 * describes how to decide. One of these holds the facts for a single
 * evaluation. What that evaluation works out along the way is remembered
 * next door, in `Working`, which this carries because both belong to the
 * same context.
 */
final class Facts
{
    /** @var array<string, mixed>|null Nested paths, built on first use. */
    private ?array $paths = null;

    private ?string $targetId = null;

    /** What this evaluation has worked out already. */
    public readonly Working $working;

    /** @param array<string, mixed> $context Facts about the user. */
    public function __construct(private readonly array $context)
    {
        $this->working = new Working();
    }

    /**
     * Reads one attribute a rule asked for.
     *
     * @param string $name The attribute's name, which may be a dotted path
     * into a nested object.
     * @return mixed Its value, or null when the context does not carry it. A
     * literal top-level key wins over a nested path of the same name.
     */
    public function attribute(string $name): mixed
    {
        if (array_key_exists($name, $this->context)) {
            $value = $this->context[$name];
            if (!self::isNested($value)) {
                return $value;
            }
        }
        if ($this->paths === null) {
            $this->paths = [];
            self::walk($this->context, '', $this->paths);
        }

        return $this->paths[$name] ?? null;
    }

    /**
     * Reads one of the ids an experiment or a rollout can split by. These are
     * read from the top level only.
     *
     * @param string $key `userId`, `sessionId` or `targetId`.
     * @return string|null It as text, or null when the context does not carry
     * it. An empty id counts as missing: hashing it would drop every anonymous
     * caller into the same bucket.
     */
    public function assignmentId(string $key): ?string
    {
        $id = Value::text($this->context[$key] ?? null);

        return ($id === null || $id === '') ? null : $id;
    }

    /**
     * The customer this context names, folded once and remembered.
     *
     * @return string The trimmed, lowercased `targetId`, or an empty string
     * when the context named none.
     */
    public function targetId(): string
    {
        return $this->targetId ??= Value::lowerAscii(Value::trimSpace(Value::text($this->context['targetId'] ?? null) ?? ''));
    }

    /**
     * The plan named in the context, before it is matched against the plans
     * Ropia knows.
     *
     * @return string|null Null when the context names none, in which case the
     * plan registered for the customer is used instead.
     */
    public function plan(): ?string
    {
        return Value::text($this->context['plan'] ?? null);
    }

    /**
     * Whether a value is an object whose keys become dotted paths. A list is
     * not: rules cannot match inside one.
     *
     * An `stdClass` counts. A context written for signing says what is an
     * object by using one, and the same context is matched on here.
     */
    private static function isNested(mixed $value): bool
    {
        return $value instanceof stdClass || (is_array($value) && !array_is_list($value));
    }

    /**
     * The keys and values of a nested object, however it was written.
     *
     * @return array<string, mixed>
     */
    private static function fieldsOf(mixed $value): array
    {
        return $value instanceof stdClass ? get_object_vars($value) : (array) $value;
    }

    /**
     * Flattens nested objects into dotted paths, so a rule can match
     * `user.country`.
     *
     * Where two paths collide, the first in ascending key order wins, which is
     * what the reference implementation does.
     *
     * @param array<string, mixed> $object
     * @param string $prefix The path to this object, empty at the top level.
     * @param array<string, mixed> $paths Collected so far, added to in place.
     */
    private static function walk(array $object, string $prefix, array &$paths): void
    {
        $keys = array_map(strval(...), array_keys($object));
        // SORT_STRING, because PHP's default would order "10" before "9".
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            $path = $prefix . $key;
            $value = $object[$key];
            if (self::isNested($value)) {
                self::walk(self::fieldsOf($value), $path . '.', $paths);
            } elseif ($prefix !== '' && !array_key_exists($path, $paths)) {
                $paths[$path] = $value;
            }
        }
    }
}
