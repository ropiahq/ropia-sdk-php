<?php

declare(strict_types=1);

namespace Ropia\Evaluation;

use Ropia\FlagResult;

/**
 * What the application said about the caller, read the way every SDK reads it.
 *
 * A context is facts about the user: `userId`, `country`, `plan`. It never
 * describes how to decide. One of these holds the facts for a single
 * evaluation and remembers the work of reading them, since a flag with
 * prerequisites asks the same questions several times over.
 */
final class Facts
{
    /** @var array<string, mixed>|null Nested paths, built on first use. */
    private ?array $paths = null;

    private ?string $targetId = null;

    /**
     * What this evaluation has already worked out, so a flag or a segment
     * several others depend on is decided once rather than once per path to
     * it. Both belong to the evaluation because both depend on the context.
     *
     * @var array<string, FlagResult>
     */
    private array $flagMemo = [];

    /**
     * A segment's answer and how far below it the work actually reached, as a
     * height rather than an absolute depth. An answer worked out near the top
     * cannot simply be reused further down: the same subtree would cross the
     * depth limit there and answer differently.
     *
     * @var array<string, array{inIt: bool, height: int}>
     */
    private array $segmentMemo = [];

    /** The deepest level the subtree being worked out has reached. */
    private int $reached = 0;

    /**
     * True while a cycle or the depth limit ended a chain early. Such an
     * answer is true of how it was reached rather than of the context, so it
     * is returned but never remembered.
     */
    private bool $truncated = false;

    /** What was worked out for a flag already, or null. */
    public function flagHeld(string $key): ?FlagResult
    {
        return $this->flagMemo[$key] ?? null;
    }

    /**
     * What was worked out for a segment already and still fits where it is
     * being asked for again, or null.
     *
     * @param int $depth Where it is being asked for now.
     * @param int $limit The deepest a chain may go.
     */
    public function segmentHeld(string $id, int $depth, int $limit): ?bool
    {
        $held = $this->segmentMemo[$id] ?? null;
        if ($held === null || $depth + $held['height'] > $limit) {
            return null;
        }
        $this->reached = max($this->reached, $depth + $held['height']);

        return $held['inIt'];
    }

    /** Notes that a chain ended early, so nothing above it is remembered. */
    public function truncate(): void
    {
        $this->truncated = true;
    }

    /**
     * Works out a flag, remembering it unless something beneath it was cut
     * short by a cycle or the depth limit.
     *
     * @param callable(): FlagResult $decide
     */
    public function rememberingFlag(string $key, callable $decide): FlagResult
    {
        $truncatedAbove = $this->truncated;
        $this->truncated = false;
        $answer = $decide();
        $truncatedHere = $this->truncated;
        $this->truncated = $truncatedAbove || $truncatedHere;
        if (!$truncatedHere) {
            $this->flagMemo[$key] = $answer;
        }

        return $answer;
    }

    /**
     * Works out a segment, remembering it with how far below it the work
     * reached, so it is only reused where that still fits.
     *
     * @param callable(): bool $decide
     */
    public function rememberingSegment(string $key, int $depth, callable $decide): bool
    {
        $truncatedAbove = $this->truncated;
        $reachedAbove = $this->reached;
        $this->truncated = false;
        $this->reached = $depth;
        $answer = $decide();
        $height = $this->reached - $depth;
        $truncatedHere = $this->truncated;
        $this->truncated = $truncatedAbove || $truncatedHere;
        $this->reached = max($reachedAbove, $this->reached);
        if (!$truncatedHere) {
            $this->segmentMemo[$key] = ['inIt' => $answer, 'height' => $height];
        }

        return $answer;
    }

    /** @param array<string, mixed> $context Facts about the user. */
    public function __construct(private readonly array $context)
    {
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
     */
    private static function isNested(mixed $value): bool
    {
        return is_array($value) && !array_is_list($value);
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
                self::walk($value, $path . '.', $paths);
            } elseif ($prefix !== '' && !array_key_exists($path, $paths)) {
                $paths[$path] = $value;
            }
        }
    }
}
